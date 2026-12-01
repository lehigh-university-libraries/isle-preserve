<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\lehigh_islandora\JournalBrowser\JournalBrowserRepository;
use Drupal\node\NodeInterface;
use Drush\Commands\DrushCommands;

/**
 * Prepares shared browser metadata before readers visit the site.
 */
final class SourceBrowserCache extends DrushCommands {

  /**
   * Constructs the commands.
   */
  public function __construct(
    protected JournalBrowserRepository $repository,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Seed issue lists, item IDs and every letter of the subject index.
   *
   * @param int|null $source
   *   Source node ID. Omit to warm every enabled browser source.
   * @param array $options
   *   Command options.
   *
   * @command source-browser:cache-warm
   * @option rebuild Invalidate existing source and issue rows before warming.
   * @usage source-browser:cache-warm
   *   Seed all sources, reusing valid rows.
   * @usage source-browser:cache-warm 123 --rebuild
   *   Rebuild one source and its issue item lists.
   */
  public function warm(?int $source = NULL, array $options = ['rebuild' => FALSE]): int {
    $this->requireTable();
    $sources = $this->sources($source);
    foreach ($sources as $node) {
      if ($options['rebuild']) {
        $this->clearSource($node);
      }
      $report = $this->repository->warmCache($node);
      $this->io()->table(
        ['Source', 'Issues', 'Letters', 'Subjects', 'References', 'MiB', 'Seconds'],
        [[
          $node->id() . ': ' . $node->label(), $report['issues'],
          $report['letters'], $report['subjects'], $report['references'],
          round($report['bytes'] / 1048576, 2), $report['seconds'],
        ],
        ],
      );
      // Bound entity memory when seeding multiple large collections in one CLI.
      $this->entityTypeManager->getStorage('node')->resetCache();
    }
    if (!$sources) {
      $this->logger()->notice('No published browser sources are enabled.');
    }
    return 0;
  }

  /**
   * Invalidate browser data and cached responses for one or every source.
   *
   * @param int|null $source
   *   Source node ID. Omit to clear all browser caches.
   *
   * @command source-browser:cache-clear
   * @usage source-browser:cache-clear 123
   *   Clear one source and its issue item lists.
   */
  public function clear(?int $source = NULL): int {
    $this->requireTable();
    if ($source === NULL) {
      $this->repository->invalidate();
    }
    else {
      $this->clearSource($this->sources($source)[$source]);
    }
    $this->logger()->success('Browser cache cleared. Run source-browser:cache-warm to seed it.');
    return 0;
  }

  /**
   * Clears dependent issue rows as well as the source's own rows.
   */
  private function clearSource(NodeInterface $source): void {
    $issues = $this->repository->getIssueSummaries($source);
    $this->repository->invalidate([(int) $source->id(), ...array_keys($issues)]);
  }

  /**
   * Resolves enabled, published sources before doing any cache work.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Sources keyed by node ID.
   */
  private function sources(?int $id): array {
    if ($id === NULL) {
      return $this->repository->getSources();
    }
    $node = $this->entityTypeManager->getStorage('node')->load($id);
    if (!$node instanceof NodeInterface || !$this->repository->isBrowserSource($node)) {
      throw new \InvalidArgumentException('Source must be a published collection with the Journal Browser display hint.');
    }
    return [$id => $node];
  }

  /**
   * Fail clearly instead of pretending to seed a table that does not exist.
   */
  private function requireTable(): void {
    if (!$this->repository->hasCacheTable()) {
      throw new \RuntimeException('Run drush updb before using source-browser cache commands.');
    }
  }

}
