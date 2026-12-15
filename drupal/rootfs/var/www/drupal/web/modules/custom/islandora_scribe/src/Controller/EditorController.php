<?php

namespace Drupal\islandora_scribe\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Url;
use Drupal\islandora_scribe\Integration;
use Drupal\islandora_scribe\RuntimeSettings;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Opens a node's mapped transcription in Scribe.
 */
final class EditorController extends ControllerBase {

  /**
   * Constructs the controller.
   *
   * @param \Drupal\islandora_scribe\Integration $integration
   *   The Scribe integration.
   * @param \Drupal\islandora_scribe\RuntimeSettings $settings
   *   The Scribe settings.
   */
  public function __construct(private Integration $integration, private RuntimeSettings $settings) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static($container->get('islandora_scribe.integration'), $container->get('islandora_scribe.settings'));
  }

  /**
   * Restricts the tab to editors with a mapped Scribe image.
   */
  public function access(NodeInterface $node): AccessResult {
    try {
      $exists = (bool) $this->integration->editorForNode($node);
    }
    catch (\RuntimeException $e) {
      $exists = FALSE;
    }
    return AccessResult::allowedIf($exists)->andIf($node->access('update', NULL, TRUE))->setCacheMaxAge(0);
  }

  /**
   * Redirects to the Scribe editor.
   */
  public function open(NodeInterface $node): TrustedRedirectResponse {
    $mapping = $this->integration->editorForNode($node);
    if (!$mapping) {
      throw new NotFoundHttpException();
    }
    $settings = $this->settings->get();
    $url = Url::fromUri($settings['base_url'] . '/editor', [
      'query' => [
        'itemId' => $mapping['item_id'],
        'itemImageId' => $mapping['item_image_id'],
        'workspace_id' => $settings['workspace_id'],
      ],
    ])->toString();
    return new TrustedRedirectResponse($url);
  }

}
