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
   * Import the current canonical Scribe revision for a Drupal node.
   *
   * This explicitly imports the current revision, including unpublished edits.
   *
   * @param int $node_id
   *   Drupal node ID.
   *
   * @command islandora-scribe:pull
   *
   * @usage islandora-scribe:pull 453354
   *   Import the current Scribe revision for node 453354.
   */
  public function pull(int $node_id): void {
    $revision = $this->integration->pullNode($node_id);
    $this->logger()->success("Drupal node $node_id imported through revision $revision.");
  }

}
