<?php

namespace Drupal\islandora_scribe\Commands;

use Drupal\islandora_scribe\Integration;
use Drush\Commands\DrushCommands;

/**
 * Pulls Scribe transcription into its mapped Islandora derivative.
 */
final class ScribeCommands extends DrushCommands {

  public function __construct(private Integration $integration) {
    parent::__construct();
  }

  /**
   * Import the current canonical Scribe revision for a mapped image.
   *
   * This explicitly imports the current revision, including unpublished edits.
   *
   * @param int $item_image_id
   *   Scribe item image ID.
   *
   * @command islandora-scribe:pull
   *
   * @usage islandora-scribe:pull 5581
   *   Import the current Scribe revision for image 5581.
   */
  public function pull(int $item_image_id): void {
    $revision = $this->integration->pull($item_image_id);
    $this->logger()->success("Scribe image $item_image_id imported through revision $revision.");
  }

}
