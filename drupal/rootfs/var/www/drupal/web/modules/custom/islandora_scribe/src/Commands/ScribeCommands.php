<?php

namespace Drupal\islandora_scribe\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\islandora_scribe\Integration;
use Drush\Commands\DrushCommands;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Pulls Scribe transcription into its mapped Islandora derivative.
 */
final class ScribeCommands extends DrushCommands {

  /**
   * Constructs the command service.
   *
   * @param \Drupal\islandora_scribe\Integration $integration
   *   The Scribe integration.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entities
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountSwitcherInterface $accounts
   *   The account switcher.
   */
  public function __construct(private Integration $integration, private EntityTypeManagerInterface $entities, private AccountSwitcherInterface $accounts) {
    parent::__construct();
  }

  /**
   * Import Scribe revisions for nodes not yet pulled.
   *
   * Imports the current revision, including unpublished edits. Use --refresh
   * to check previously imported nodes for newer revisions.
   *
   * @param int $node_id
   *   Drupal node ID. Omit to discover and pull matching nodes.
   * @param array $options
   *   Command options.
   *
   * @command islandora-scribe:pull
   *
   * @option uid Drupal user ID with permission to create file media.
   * @option image Scribe item image ID when the matching item has multiple images.
   * @option refresh Also check previously imported nodes for newer revisions.
   *
   * @usage islandora-scribe:pull 453354 --uid=1
   *   Import the current Scribe revision as Drupal user 1.
   * @usage islandora-scribe:pull --uid=1
   *   Discover and import nodes not yet pulled.
   * @usage islandora-scribe:pull 453354 --uid=1 --refresh
   *   Check previously imported nodes for newer revisions.
   */
  public function pull(
    ?int $node_id = NULL,
    array $options = ['uid' => self::REQ, 'image' => self::REQ, 'refresh' => FALSE],
  ): void {
    $uid = $options['uid'];
    $image = $options['image'];
    $refresh = $options['refresh'] ?? FALSE;
    foreach (['uid' => $uid, 'image' => $image] as $name => $value) {
      if ($value !== NULL && (!is_scalar($value) || !preg_match('/^[1-9][0-9]*$/D', (string) $value) || (string) (int) $value !== (string) $value)) {
        throw new \InvalidArgumentException("--$name must be a positive integer.");
      }
    }
    if ($node_id === NULL && $image !== NULL) {
      throw new \InvalidArgumentException('--image requires a node ID.');
    }
    $switched = FALSE;
    if ($uid !== NULL) {
      $account = $this->entities->getStorage('user')->load((int) $uid);
      if (!$account || !$account->isActive()) {
        throw new \InvalidArgumentException('The specified Drupal user does not exist or is blocked.');
      }
      $this->accounts->switchTo($account);
      $switched = TRUE;
    }
    try {
      $plan = $node_id === NULL
        ? [
          'paged' => TRUE,
          'targets' => array_map(static fn($id) => ['node_id' => $id], $this->integration->pullCandidateNodeIds()),
        ]
        : $this->integration->pullTargets($node_id);
      if ($plan['paged'] && $image !== NULL) {
        throw new \InvalidArgumentException('--image cannot be used with a paged object.');
      }
      $targets = $plan['targets'];
      $errors = $plan['errors'] ?? [];
      $failures = count($errors);
      foreach ($errors as $error) {
        $this->logger()->error($error);
      }
      foreach ($targets as $target) {
        $id = $target['node_id'];
        try {
          $imageId = $image !== NULL ? (int) $image : ($target['image_id'] ?? NULL);
          if (!$refresh && $this->integration->hasPulledRevision((int) $id, $imageId)) {
            $this->logger()->notice("Drupal node $id already imported; skipping (use --refresh to check for updates).");
            continue;
          }
          $revision = $image === NULL ? $this->integration->pullTarget($target) : $this->integration->pullNode($id, (int) $image);
          $this->logger()->success("Drupal node $id imported through revision $revision.");
        }
        catch (\Throwable $e) {
          if (!$plan['paged']) {
            throw $e;
          }
          $failures++;
          $message = $e instanceof AccessDeniedHttpException ? 'Cannot create derivative media; use --uid for an authorized Drupal user.' : $e->getMessage();
          $this->logger()->error("Drupal node $id: " . $message);
        }
      }
      if ($failures) {
        throw new \RuntimeException("$failures of " . (count($targets) + count($errors)) . ' pages or nodes could not be imported.');
      }
      if (!$targets && !$failures) {
        $this->logger()->notice('No matching Scribe nodes were found.');
      }
    }
    catch (AccessDeniedHttpException $e) {
      throw new \RuntimeException('Cannot create derivative media. Run with --uid=USER_ID for an active user allowed to create file media.', 0, $e);
    }
    finally {
      if ($switched) {
        $this->accounts->switchBack();
      }
    }
  }

}
