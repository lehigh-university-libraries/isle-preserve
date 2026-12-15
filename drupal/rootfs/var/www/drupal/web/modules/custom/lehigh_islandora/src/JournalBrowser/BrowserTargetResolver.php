<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\JournalBrowser;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\views\ViewExecutableFactory;

/**
 * Locates browser items and current IIIF canvases from Drupal relationships.
 */
final class BrowserTargetResolver {

  /**
   * Constructs the resolver.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected ViewExecutableFactory $viewFactory,
    protected BrowserAccess $access,
  ) {}

  /**
   * Reads canvas order from the same View that produces the current manifest.
   */
  public function getCanvases(NodeInterface $issue): array {
    if (!$this->access->canReadFiles($issue)) {
      return [];
    }
    $definition = $this->entityTypeManager->getStorage('view')->load('iiif_manifest');
    if (!$definition) {
      return [];
    }
    $this->access->track($definition);
    $view = $this->viewFactory->get($definition);
    $view->setDisplay('rest_export_1');
    $view->setArguments([(int) $issue->id()]);
    $view->execute();
    $canvases = [];
    $position = 0;
    $canvas_base = substr(Url::fromUserInput('/node/' . $issue->id() . '/canvas/0', ['absolute' => TRUE])->toString(), 0, -1);
    foreach ($view->result as $row) {
      $media = $row->_entity ?? NULL;
      if (!$media instanceof MediaInterface || !$this->access->canView($media)) {
        continue;
      }
      // The manifest View may also return ServiceFile documents, but its
      // configured tile fields only produce canvases for file/image media.
      if ((!$media->hasField('field_media_image') || $media->get('field_media_image')->isEmpty())
        && (!$media->hasField('field_media_file') || $media->get('field_media_file')->isEmpty())) {
        continue;
      }
      $parents = $media->get('field_media_of')->referencedEntities();
      foreach ($parents as $page) {
        if (!$page instanceof NodeInterface || !$this->access->canReadFiles($page, [(int) $issue->id() => TRUE])) {
          continue;
        }
        ++$position;
        $canvases[(int) $page->id()] ??= [
          'canvas' => $canvas_base . $media->id(),
          'page_number' => $position,
        ];
        break;
      }
    }
    $view->destroy();
    return $canvases;
  }

  /**
   * Finds the nearest ancestor ID among the source's selectable issues.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node to place.
   * @param array<int, mixed> $issues
   *   Anything keyed by issue node ID.
   * @param array<int, bool> $seen
   *   Visited node IDs, guarding against cycles.
   */
  public function getIssueId(NodeInterface $node, array $issues, array $seen = []): ?int {
    $id = (int) $node->id();
    if (isset($seen[$id]) || !$this->access->canView($node)) {
      return NULL;
    }
    if (isset($issues[$id])) {
      return $id;
    }
    $seen[$id] = TRUE;
    if ($node->hasField('field_member_of')) {
      foreach ($node->get('field_member_of')->referencedEntities() as $parent) {
        if ($parent instanceof NodeInterface && ($issue = $this->getIssueId($parent, $issues, $seen))) {
          return $issue;
        }
      }
    }
    return NULL;
  }

}
