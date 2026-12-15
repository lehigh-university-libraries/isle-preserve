<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\JournalBrowser;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Component\Utility\Xss;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;

/**
 * Reads Islandora source-browser hierarchy data from Drupal entities.
 */
final class JournalBrowserRepository {

  /**
   * Durable table for precomputed data; drush cr does not clear it.
   */
  public const CACHE_TABLE = 'lehigh_source_browser_cache';

  /**
   * Media use term for curated transcriptions; OCR is not shown to readers.
   */
  public const TRANSCRIPTION_USE = 20;

  /**
   * Node fields whose changes invalidate the durable browser cache.
   */
  public const WATCHED_FIELDS = [
    'status', 'title', 'field_member_of', 'field_model', 'field_weight',
    'field_part_detail', 'field_edtf_date_issued', 'field_edtf_date_created',
    'field_edtf_date', 'field_display_hints', 'field_subject',
    'field_subject_general', 'field_subject_lcsh', 'field_subjects_name',
    'field_geographic_subject', 'field_temporal_subject',
  ];

  /**
   * Loaded descendants keyed by source node ID.
   *
   * @var array<int, array<int, \Drupal\node\NodeInterface>>
   */
  protected array $descendants = [];

  /**
   * Table availability is constant during one browser request.
   */
  protected ?bool $cacheTableExists = NULL;

  /**
   * Constructs the repository.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected Connection $database,
    protected BrowserAccess $access,
    protected DownloadResolver $downloadResolver,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Returns cached, user-independent issue summaries in browse order.
   *
   * Only published nodes are listed, and Islandora Access grants view of
   * published nodes to everyone with "access content", so one copy serves
   * every reader. File and viewer access is still checked per request.
   *
   * @return array<int, array<string, mixed>>
   *   Summaries keyed by issue node ID.
   */
  public function getIssueSummaries(NodeInterface $source): array {
    return $this->cached('issues:' . $source->id(), (int) $source->id(), function () use ($source): array {
      $summaries = [];
      foreach ($this->getIssues($source) as $id => $issue) {
        $date = $this->getDate($issue);
        $volume = $this->getPartDetail($issue, 'volume');
        $detail = $this->getPartDetail($issue, 'issue');
        $label = implode(', ', array_filter([
          $volume['number'] !== '' ? 'Vol. ' . $volume['number'] : '',
          $detail['number'] !== '' ? 'Issue ' . $detail['number'] : $detail['title'],
        ]));
        $summaries[(int) $id] = [
          'nid' => (int) $id,
          'title' => $issue->label(),
          'date' => $date,
          'label' => ($date !== '' ? $date . ' — ' : '') . ($label ?: $issue->label()),
          'heading' => $issue->label(),
          'volume_number' => $volume['number'],
          'issue_number' => $detail['number'],
        ];
      }
      return $summaries;
    });
  }

  /**
   * Returns the first letters that have subject index entries.
   *
   * @return string[]
   *   Letters in display order.
   */
  public function getSubjectIndexLetters(NodeInterface $source): array {
    $source_id = (int) $source->id();
    return $this->cached('index-letters:' . $source_id, $source_id, function (array $generation) use ($source, $source_id): array {
      $index = $this->buildSubjectIndex($source);
      foreach ($index as $letter => $entries) {
        $this->store('index:' . $source_id . ':' . $letter, $source_id, $entries, $generation);
      }
      return array_map('strval', array_keys($index));
    });
  }

  /**
   * Returns one letter of the book-style subject index.
   *
   * @return array<int, array<string, mixed>>
   *   Entries with title, tids and per-issue groups of page references.
   */
  public function getSubjectIndexEntries(NodeInterface $source, string $letter): array {
    if (!in_array($letter, $this->getSubjectIndexLetters($source), TRUE)) {
      return [];
    }
    return $this->cached('index:' . $source->id() . ':' . $letter, (int) $source->id(),
      fn(): array => $this->buildSubjectIndex($source)[$letter] ?? []);
  }

  /**
   * Builds the subject index with direct queries instead of entity loads.
   *
   * Subjects with the same normalized label (for example a curated Gunn
   * subject and the same name in another vocabulary) become one entry, and
   * each page is listed once per entry, preferring the curated page range.
   */
  protected function buildSubjectIndex(NodeInterface $source): array {
    $source_id = (int) $source->id();
    $ids = $this->getDescendantIds($source_id);
    $issues = $this->getIssueSummaries($source);
    if (!$ids || !$issues) {
      return [];
    }
    $in_source = array_flip($ids);
    $parents = [];
    $labels = [];
    foreach (array_chunk($ids, 1000) as $chunk) {
      foreach ($this->database->select('node__field_member_of', 'm')
        ->fields('m', ['entity_id', 'field_member_of_target_id'])
        ->condition('entity_id', $chunk, 'IN')->condition('deleted', 0)
        ->execute() as $row) {
        $parents[(int) $row->entity_id][] = (int) $row->field_member_of_target_id;
      }
    }
    $issue_of = function (int $nid) use ($parents, $issues): ?int {
      $seen = [];
      $frontier = [$nid];
      while ($frontier) {
        $next = [];
        foreach ($frontier as $id) {
          if (isset($issues[$id])) {
            return $id;
          }
          if (!isset($seen[$id])) {
            $seen[$id] = TRUE;
            array_push($next, ...($parents[$id] ?? []));
          }
        }
        $frontier = $next;
      }
      return NULL;
    };

    // Curated ranges come first so their labels win over native duplicates.
    $refs = [];
    $group_labels = [];
    if ($this->database->schema()->tableExists('lehigh_source_index_entry')) {
      foreach ($this->database->select('lehigh_source_index_entry', 'i')
        ->fields('i', ['subject', 'page', 'issue', 'volume', 'start_page', 'end_page'])
        ->condition('source', $source_id)->execute() as $row) {
        $page = (int) $row->page;
        $issue = (int) $row->issue;
        if (!isset($in_source[$page]) || $issue_of($page) !== $issue) {
          continue;
        }
        $group_labels[$issue] ??= 'vol. ' . $row->volume;
        $range = $row->start_page == $row->end_page ? (string) $row->start_page : $row->start_page . '–' . $row->end_page;
        $refs[] = [(int) $row->subject, $page, $issue, $range, TRUE];
      }
    }
    $native = [];
    foreach ($this->subjectFields() as $field) {
      $table = 'node__' . $field;
      if (!$this->database->schema()->tableExists($table)) {
        continue;
      }
      foreach (array_chunk($ids, 1000) as $chunk) {
        $query = $this->database->select($table, 's');
        $query->addField('s', 'entity_id', 'nid');
        $query->addField('s', $field . '_target_id', 'tid');
        foreach ($query->condition('entity_id', $chunk, 'IN')->condition('deleted', 0)->execute() as $row) {
          $native[(int) $row->nid][(int) $row->tid] = (int) $row->tid;
        }
      }
    }
    if ($native) {
      $nids = array_keys($native);
      foreach (array_chunk($nids, 1000) as $chunk) {
        $labels += $this->database->select('node_field_data', 'n')->fields('n', ['nid', 'title'])
          ->condition('nid', $chunk, 'IN')->condition('default_langcode', 1)->execute()->fetchAllKeyed();
        foreach ($this->database->select('node__field_part_detail', 'p')
          ->fields('p', ['entity_id', 'field_part_detail_number'])
          ->condition('entity_id', $chunk, 'IN')->condition('deleted', 0)
          ->condition('field_part_detail_type', 'page')->condition('field_part_detail_number', '', '<>')
          ->execute() as $row) {
          $labels[(int) $row->entity_id] = $row->field_part_detail_number;
        }
      }
      foreach ($native as $nid => $tids) {
        if (!($issue = $issue_of($nid))) {
          continue;
        }
        foreach ($tids as $tid) {
          // A subject on the issue itself links the issue with no page list.
          $refs[] = [$tid, $nid, $issue, $nid === $issue ? NULL : (string) ($labels[$nid] ?? $nid), FALSE];
        }
      }
    }
    if (!$refs) {
      return [];
    }

    $terms = [];
    foreach (array_chunk(array_unique(array_column($refs, 0)), 1000) as $chunk) {
      $terms += $this->database->select('taxonomy_term_field_data', 't')->fields('t', ['tid', 'name'])
        ->condition('tid', $chunk, 'IN')->condition('status', 1)->condition('default_langcode', 1)
        ->execute()->fetchAllKeyed();
    }
    $position = array_flip(array_keys($issues));
    $entries = [];
    $curated_pages = [];
    foreach ($refs as [$tid, $nid, $issue, $label, $curated]) {
      if (!isset($terms[$tid])) {
        continue;
      }
      $key = $this->indexKey($terms[$tid]);
      $entries[$key]['tids'][$tid] = $tid;
      if (!$curated && isset($curated_pages[$key][$nid])) {
        continue;
      }
      if ($curated) {
        $curated_pages[$key][$nid] = TRUE;
      }
      $entries[$key]['title'] ??= $terms[$tid];
      $entries[$key]['groups'][$issue] ??= [
        'issue' => $issue,
        'label' => $group_labels[$issue] ?? $issues[$issue]['label'],
        'position' => $position[$issue],
        'hits' => [],
      ];
      if ($label !== NULL) {
        $entries[$key]['groups'][$issue]['hits'][$nid . ':' . $label] ??= ['nid' => $nid, 'label' => $label];
      }
    }
    $index = [];
    foreach ($entries as $entry) {
      usort($entry['groups'], static fn(array $a, array $b): int => $a['position'] <=> $b['position']);
      foreach ($entry['groups'] as &$group) {
        uasort($group['hits'], static fn(array $a, array $b): int => strnatcasecmp($a['label'], $b['label']) ?: ($a['nid'] <=> $b['nid']));
        $group['hits'] = array_values($group['hits']);
        unset($group['position']);
      }
      unset($group);
      $entry['tids'] = array_values($entry['tids']);
      $letter = mb_strtoupper(mb_substr($this->indexKey($entry['title']), 0, 1));
      $index[preg_match('/^[A-Z]$/', $letter) ? $letter : '#'][] = $entry;
    }
    ksort($index);
    foreach ($index as &$letter_entries) {
      usort($letter_entries, fn(array $a, array $b): int => strnatcasecmp($this->indexKey($a['title']), $this->indexKey($b['title'])));
    }
    return $index;
  }

  /**
   * Normalizes a subject label so trivially different duplicates merge.
   */
  protected function indexKey(string $label): string {
    $label = html_entity_decode($label, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $label = str_replace(['’', '‘', '“', '”'], ["'", "'", '"', '"'], $label);
    $label = preg_replace('/\s+/u', ' ', trim($label));
    return mb_strtolower(rtrim($label, ' .,;:'));
  }

  /**
   * Reads or builds a durable browser cache row.
   */
  protected function cached(string $cid, int $source_id, callable $build): array {
    $this->access->track((new CacheableMetadata())->setCacheTags([
      'lehigh_source_browser', 'lehigh_source_browser:' . $source_id,
      'lehigh_source_index_entry_list',
    ]));
    $generation = ['', ''];
    if ($this->hasCacheTable()) {
      // Read the row and both generations in one database snapshot. Never take
      // a new generation after building: that could bless pre-edit content.
      $rows = $this->database->select(self::CACHE_TABLE, 'c')->fields('c', ['cid', 'data'])
        ->condition('cid', [$cid, 'generation:0', 'generation:' . $source_id], 'IN')
        ->execute()->fetchAllKeyed();
      $generation = [$rows['generation:0'] ?? '', $rows['generation:' . $source_id] ?? ''];
      if (isset($rows[$cid])) {
        $value = unserialize($rows[$cid], ['allowed_classes' => FALSE]);
        if (is_array($value) && ($value['generation'] ?? NULL) === $generation && isset($value['data'])) {
          return $value['data'];
        }
      }
    }
    $data = $build($generation);
    $this->store($cid, $source_id, $data, $generation);
    return $data;
  }

  /**
   * Writes data with the generations captured before its build started.
   */
  protected function store(string $cid, int $source_id, array $data, array $generation): void {
    if (!$this->hasCacheTable()) {
      return;
    }
    $this->database->merge(self::CACHE_TABLE)->key('cid', $cid)->fields([
      'source' => $source_id,
      'data' => serialize(['generation' => $generation, 'data' => $data]),
      'created' => time(),
    ])->execute();
  }

  /**
   * Whether the deploy's database update has run.
   */
  public function hasCacheTable(): bool {
    return $this->cacheTableExists ??= $this->database->schema()->tableExists(self::CACHE_TABLE);
  }

  /**
   * Clears cached rows and changes their generations in the same transaction.
   *
   * Generations survive even when no data rows exist. An overlapping builder
   * may finish writing old rows, but readers reject their old generation.
   *
   * @param int[]|null $source_ids
   *   Source node IDs, or NULL for every source.
   */
  public function invalidate(?array $source_ids = NULL): void {
    if ($source_ids === []) {
      return;
    }
    $source_ids = $source_ids === NULL ? NULL : array_values(array_unique(array_map('intval', $source_ids)));
    $tags = $source_ids === NULL ? ['lehigh_source_browser']
      : array_map(static fn(int $id): string => 'lehigh_source_browser:' . $id, $source_ids);
    $this->descendants = [];
    if (!$this->hasCacheTable()) {
      Cache::invalidateTags($tags);
      return;
    }
    $transaction = $this->database->startTransaction();
    try {
      $query = $this->database->delete(self::CACHE_TABLE);
      if ($source_ids !== NULL) {
        $query->condition('source', $source_ids, 'IN');
      }
      $query->execute();
      foreach ($source_ids ?? [0] as $id) {
        $this->database->merge(self::CACHE_TABLE)->key('cid', 'generation:' . $id)->fields([
          'source' => $id,
          'data' => bin2hex(random_bytes(16)),
          'created' => time(),
        ])->execute();
      }
      // Core defers tag invalidation until the surrounding transaction commits.
      Cache::invalidateTags($tags);
    }
    catch (\Throwable $exception) {
      $transaction->rollBack();
      throw $exception;
    }
  }

  /**
   * Seeds all shared rows, without building URLs, files, thumbnails or viewers.
   */
  public function warmCache(NodeInterface $source): array {
    if (!$this->hasCacheTable()) {
      throw new \RuntimeException('Run drush updb before warming the source-browser cache.');
    }
    $started = microtime(TRUE);
    $issues = $this->getIssueSummaries($source);
    foreach (array_keys($issues) as $id) {
      $this->getIssueItemIds((int) $id);
      $this->getIssuePageSummaries((int) $id);
    }
    $subjects = $references = 0;
    $letters = $this->getSubjectIndexLetters($source);
    foreach ($letters as $letter) {
      $entries = $this->getSubjectIndexEntries($source, $letter);
      $subjects += count($entries);
      foreach ($entries as $entry) {
        foreach ($entry['groups'] as $group) {
          $references += count($group['hits']);
        }
      }
    }
    $owners = array_unique([(int) $source->id(), ...array_keys($issues)]);
    $size = $this->database->select(self::CACHE_TABLE, 'c')
      ->condition('source', $owners, 'IN')->condition('cid', 'generation:%', 'NOT LIKE');
    $size->addExpression('COALESCE(SUM(LENGTH(c.data)), 0)', 'bytes');
    $bytes = (int) $size->execute()->fetchField();
    $this->descendants = [];
    return [
      'issues' => count($issues),
      'letters' => count($letters),
      'subjects' => $subjects,
      'references' => $references,
      'bytes' => $bytes,
      'seconds' => round(microtime(TRUE) - $started, 3),
    ];
  }

  /**
   * Clears sources containing a node whose browser-relevant data changed.
   *
   * Ingest, derivative and thumbnail saves that leave the watched fields
   * alone keep the cache. A moved node clears its old and new sources.
   */
  public function invalidateForNode(NodeInterface $node, ?NodeInterface $original = NULL): void {
    if ($original) {
      $changed = FALSE;
      foreach (self::WATCHED_FIELDS as $field) {
        if ($node->hasField($field) && !$node->get($field)->equals($original->get($field))) {
          $changed = TRUE;
          break;
        }
      }
      if (!$changed) {
        return;
      }
    }
    $frontier = [(int) $node->id()];
    foreach ([$node, $original] as $version) {
      if ($version && $version->hasField('field_member_of')) {
        foreach ($version->get('field_member_of') as $item) {
          $frontier[] = (int) $item->target_id;
        }
      }
    }
    // Walk up the hierarchy; cached sources are among the ancestors.
    $seen = [];
    while ($frontier = array_values(array_diff(array_unique($frontier), array_keys($seen)))) {
      foreach ($frontier as $id) {
        $seen[$id] = TRUE;
      }
      $frontier = array_map('intval', $this->database->select('node__field_member_of', 'm')
        ->fields('m', ['field_member_of_target_id'])->condition('entity_id', $frontier, 'IN')
        ->condition('deleted', 0)->execute()->fetchCol());
    }
    $this->invalidate(array_keys($seen));
  }

  /**
   * Loads one viewable, published node.
   */
  public function loadNode(int $nid): ?NodeInterface {
    return $this->loadNodesByIds([$nid])[$nid] ?? NULL;
  }

  /**
   * Returns source collections flagged for the browser.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Source nodes keyed by node ID.
   */
  public function getSources(?NodeInterface $current = NULL): array {
    $ids = $this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->condition('field_display_hints.entity:taxonomy_term.name', 'Journal Browser')
      ->execute();
    $sources = array_filter($this->loadNodesByIds(array_values($ids)), fn(NodeInterface $node): bool => $this->isBrowserSource($node));

    uasort($sources, static fn(NodeInterface $a, NodeInterface $b): int => strcasecmp($a->label(), $b->label()));
    return $sources;
  }

  /**
   * The collection metadata switch that enables this view.
   */
  public function isBrowserSource(NodeInterface $node): bool {
    return $this->access->canView($node)
      && lehigh_site_support_identify_collection($node, TRUE)
      && lehigh_site_support_has_display_hint($node, 'Journal Browser');
  }

  /**
   * Returns the date metadata, including diary creation dates.
   */
  public function getDate(NodeInterface $node): string {
    foreach (['field_edtf_date_issued', 'field_edtf_date_created', 'field_edtf_date'] as $field) {
      if ($node->hasField($field) && !$node->get($field)->isEmpty()) {
        return (string) $node->get($field)->value;
      }
    }
    return '';
  }

  /**
   * Returns direct, accessible subcollections, including newly imported ones.
   */
  public function getSubcollections(NodeInterface $source): array {
    return array_filter($this->loadNodesByIds($this->getDirectChildIds((int) $source->id())),
      static fn(NodeInterface $node): bool => lehigh_site_support_identify_collection($node, TRUE));
  }

  /**
   * Returns issue/document candidates for a source without loading all pages.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Issue/document nodes keyed by node ID.
   */
  public function getIssues(NodeInterface $source): array {
    $issue_models = [
      'Publication Issue',
      'Paged Content',
      'Compound Object',
    ];
    if (in_array($this->getModel($source), $issue_models, TRUE)) {
      return [(int) $source->id() => $source];
    }

    $candidate_ids = $this->getDescendantIds((int) $source->id());
    $issues = $this->loadNodesByIds($this->filterNodeIdsByModel($candidate_ids, $issue_models));
    // Containers with Publication Issues are volumes.
    foreach ($issues as $id => $issue) {
      if ($this->getModel($issue) !== 'Publication Issue') {
        foreach ($issues as $other) {
          if ($this->getModel($other) === 'Publication Issue' && $this->isDescendantOf($other, $issue)) {
            unset($issues[$id]);
            break;
          }
        }
      }
    }
    if (!$issues) {
      $issues = array_filter($this->getDescendants($source), fn(NodeInterface $node): bool =>
        !lehigh_site_support_identify_collection($node, TRUE) && $this->getModel($node) !== 'Page');
    }
    if (!$issues && $this->getDirectChildIds((int) $source->id())) {
      // Flat collections of pages use the source as their enclosing document.
      $issues = [(int) $source->id() => $source];
    }
    return $issues;
  }

  /**
   * Returns entry and page nodes for one selected issue/document.
   *
   * @return array{entries: array<int, \Drupal\node\NodeInterface>, pages: array<int, \Drupal\node\NodeInterface>}
   *   Entries and pages keyed by node ID.
   */
  public function getIssueItems(NodeInterface $issue): array {
    $ids = $this->getIssueItemIds((int) $issue->id());
    $pages = $this->loadNodesByIds($ids['pages']);
    $entries = $this->loadNodesByIds($ids['entries']);
    uasort($pages, function (NodeInterface $a, NodeInterface $b): int {
      $weight_a = $a->hasField('field_weight') ? (float) $a->get('field_weight')->value : 0;
      $weight_b = $b->hasField('field_weight') ? (float) $b->get('field_weight')->value : 0;
      return ($weight_a <=> $weight_b) ?: strnatcasecmp($this->getPartDetail($a, 'page')['number'], $this->getPartDetail($b, 'page')['number']) ?: strnatcasecmp($a->label(), $b->label());
    });
    return ['entries' => $entries, 'pages' => $pages];
  }

  /**
   * Published item IDs are shared; loaded entities and file access are not.
   *
   * Index requests only need these IDs to decide which tabs are available.
   *
   * @return array{pages: int[], entries: int[]}
   *   IDs owned by the issue, so descendant edits invalidate this row too.
   */
  public function getIssueItemIds(int $issue_id): array {
    return $this->cached('items:' . $issue_id, $issue_id, function () use ($issue_id): array {
      $ids = $this->getDescendantIds($issue_id);
      $pages = array_values(array_unique($this->filterNodeIdsByModel($ids, ['Page'])));
      // Match getIssueItems() ordering without loading every page entity.
      $ordering = [];
      foreach (array_chunk($pages, 1000) as $chunk) {
        $query = $this->database->select('node_field_data', 'n');
        $query->leftJoin('node__field_weight', 'w', 'w.entity_id = n.nid AND w.deleted = 0 AND w.langcode = n.langcode');
        $query->leftJoin('node__field_part_detail', 'p', "p.entity_id = n.nid AND p.deleted = 0 AND p.langcode = n.langcode AND p.field_part_detail_type = 'page'");
        $query->fields('n', ['nid', 'title'])->fields('w', ['field_weight_value'])
          ->fields('p', ['field_part_detail_number'])->condition('n.nid', $chunk, 'IN')
          ->condition('n.default_langcode', 1)->orderBy('p.delta');
        foreach ($query->execute() as $row) {
          $ordering[(int) $row->nid] ??= $row;
        }
      }
      uasort($ordering, static fn(object $a, object $b): int =>
        ((float) $a->field_weight_value <=> (float) $b->field_weight_value)
        ?: strnatcasecmp((string) $a->field_part_detail_number, (string) $b->field_part_detail_number)
        ?: strnatcasecmp($a->title, $b->title));
      $pages = array_keys($ordering);
      return ['pages' => $pages, 'entries' => array_values(array_diff($ids, $pages))];
    });
  }

  /**
   * Shared page labels for the complete selector, without loading entities.
   */
  public function getIssuePageSummaries(int $issue_id): array {
    return $this->cached('page-labels:' . $issue_id, $issue_id, function () use ($issue_id): array {
      $ids = $this->getIssueItemIds($issue_id)['pages'];
      $summaries = [];
      foreach (array_chunk($ids, 1000) as $chunk) {
        $query = $this->database->select('node_field_data', 'n');
        $query->leftJoin('node__field_part_detail', 'p', "p.entity_id = n.nid AND p.deleted = 0 AND p.langcode = n.langcode AND p.field_part_detail_type = 'page'");
        $query->fields('n', ['nid', 'title'])->fields('p', ['field_part_detail_number', 'field_part_detail_title'])
          ->condition('n.nid', $chunk, 'IN')->condition('n.default_langcode', 1)->condition('n.status', 1)->orderBy('p.delta');
        foreach ($query->execute() as $row) {
          $id = (int) $row->nid;
          $summaries[$id] ??= [
            'nid' => $id,
            'title' => $row->title,
            'page_label' => (string) ($row->field_part_detail_number ?: $row->field_part_detail_title),
          ];
        }
      }
      return array_replace(array_intersect_key(array_flip($ids), $summaries), $summaries);
    });
  }

  /**
   * Loads a bounded page batch, preserving the cached browse order.
   */
  public function loadPageBatch(array $page_ids, int $selected, int $size = 25): array {
    $position = array_search($selected, $page_ids, TRUE);
    $offset = intdiv($position === FALSE ? 0 : $position, $size) * $size;
    $ids = array_slice($page_ids, $offset, $size);
    $nodes = $this->loadNodesByIds($ids);
    $pages = [];
    foreach ($ids as $id) {
      if (isset($nodes[$id])) {
        $pages[$id] = $nodes[$id];
      }
    }
    return $pages;
  }

  /**
   * Gets source descendants by walking field_member_of relationships.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Descendants keyed by node ID.
   */
  public function getDescendants(NodeInterface $source): array {
    $id = (int) $source->id();
    if (!isset($this->descendants[$id])) {
      $this->descendants[$id] = $this->loadNodesByIds($this->getDescendantIds($id));
    }
    foreach ($this->descendants[$id] as $node) {
      $this->access->canView($node);
    }
    return $this->descendants[$id];
  }

  /**
   * Returns direct published, viewable child IDs.
   */
  protected function getDirectChildIds(int $parent_id): array {
    return array_map('intval', array_values($this->entityTypeManager->getStorage('node')->getQuery()
      ->accessCheck(TRUE)->condition('status', 1)->condition('field_member_of', $parent_id)->execute()));
  }

  /**
   * Walks published relationships, guarding against cycles and missing levels.
   */
  protected function getDescendantIds(int $source_id): array {
    $seen = [$source_id => TRUE];
    $frontier = [$source_id];
    while ($frontier) {
      $query = $this->database->select('node__field_member_of', 'm')->distinct();
      $query->innerJoin('node_field_data', 'n', 'n.nid = m.entity_id');
      $children = $query->fields('m', ['entity_id'])->condition('m.deleted', 0)
        ->condition('n.status', 1)->condition('n.default_langcode', 1)
        ->condition('m.field_member_of_target_id', $frontier, 'IN')->execute()->fetchCol();
      $frontier = [];
      foreach ($children as $id) {
        $id = (int) $id;
        if (!isset($seen[$id])) {
          $seen[$id] = TRUE;
          $frontier[] = $id;
        }
      }
    }
    unset($seen[$source_id]);
    return array_keys($seen);
  }

  /**
   * Checks membership through every parent, including multi-parent objects.
   */
  public function isDescendantOf(NodeInterface $node, NodeInterface $source, array $seen = []): bool {
    $id = (int) $node->id();
    if ($id === (int) $source->id()) {
      return TRUE;
    }
    if (isset($seen[$id]) || !$this->access->canView($node) || !$node->hasField('field_member_of')) {
      return FALSE;
    }
    $seen[$id] = TRUE;
    foreach ($node->get('field_member_of')->referencedEntities() as $parent) {
      if ($parent instanceof NodeInterface && $this->isDescendantOf($parent, $source, $seen)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Filters node IDs by Islandora model label.
   *
   * @param int[] $node_ids
   *   Node IDs.
   * @param string[] $models
   *   Model labels.
   *
   * @return int[]
   *   Matching node IDs.
   */
  protected function filterNodeIdsByModel(array $node_ids, array $models): array {
    if (!$node_ids) {
      return [];
    }

    $query = $this->database->select('node__field_model', 'm');
    $query->innerJoin('taxonomy_term_field_data', 't', 't.tid = m.field_model_target_id');
    $query->fields('m', ['entity_id']);
    $query->condition('m.entity_id', $node_ids, 'IN');
    $query->condition('t.name', $models, 'IN');
    return array_map('intval', $query->execute()->fetchCol());
  }

  /**
   * Loads viewable nodes by ID.
   *
   * @param int[] $node_ids
   *   Node IDs.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Nodes keyed by node ID.
   */
  protected function loadNodesByIds(array $node_ids): array {
    if (!$node_ids) {
      return [];
    }

    /** @var \Drupal\node\NodeInterface[] $nodes */
    $nodes = $this->entityTypeManager->getStorage('node')->loadMultiple($node_ids);
    $nodes = array_filter($nodes, function (NodeInterface $node): bool {
      return $this->access->canView($node);
    });
    uasort($nodes, fn(NodeInterface $a, NodeInterface $b): int => $this->compareNodes($a, $b));
    return $nodes;
  }

  /**
   * Gets direct children for a parent node from a loaded node set.
   *
   * @param \Drupal\node\NodeInterface $parent
   *   Parent node.
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Candidate nodes.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Direct children.
   */
  public function getChildren(NodeInterface $parent, array $nodes): array {
    $children = [];
    foreach ($nodes as $node) {
      if (!$node->hasField('field_member_of') || $node->get('field_member_of')->isEmpty()) {
        continue;
      }
      foreach ($node->get('field_member_of') as $item) {
        if ((int) $item->target_id === (int) $parent->id()) {
          $children[(int) $node->id()] = $node;
          break;
        }
      }
    }
    uasort($children, fn(NodeInterface $a, NodeInterface $b): int => $this->compareNodes($a, $b));
    return $children;
  }

  /**
   * Performs source-scoped full-text search.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  public function searchWithinSource(NodeInterface $source, string $query, int $limit = 25, int $offset = 0, ?NodeInterface $issue = NULL): array {
    $query = trim($query);
    if ($query === '') {
      return [];
    }
    $scope = $issue ?? $source;
    if (!$this->isDescendantOf($scope, $source)) {
      return [];
    }
    $results = $this->searchApiWithinSource($scope, $query, $limit, $offset);
    return $results ?? $this->metadataSearchWithinSource($scope, $query, $limit, $offset);
  }

  /**
   * Subject reference fields included in native and curated browsing.
   */
  protected function subjectFields(): array {
    return [
      'field_subject', 'field_subject_general', 'field_subject_lcsh',
      'field_subjects_name', 'field_geographic_subject', 'field_temporal_subject',
    ];
  }

  /**
   * Checks transcript availability without reading attached text files.
   */
  public function hasTranscriptions(array $nodes): bool {
    foreach ($nodes as $node) {
      if (!$this->canReadFiles($node)) {
        continue;
      }
      $query = $this->entityTypeManager->getStorage('media')->getQuery()->accessCheck(TRUE)
        ->condition('status', 1)->condition('field_media_of', $node->id())
        ->condition('field_media_use', self::TRANSCRIPTION_USE);
      foreach ($this->entityTypeManager->getStorage('media')->loadMultiple($query->execute()) as $media) {
        if ($this->access->canView($media) && $this->downloadResolver->getFile($media)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Builds an alphabetical index for nodes.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Nodes to index.
   *
   * @return array<string, array<int, array<string, string>>>
   *   Index entries grouped by first letter.
   */
  public function buildAlphabeticalIndex(array $nodes): array {
    $terms = [];
    foreach ($nodes as $node) {
      foreach ([
        'field_subject',
        'field_subject_general',
        'field_subject_lcsh',
        'field_subjects_name',
        'field_geographic_subject',
        'field_temporal_subject',
      ] as $field) {
        if (!$node->hasField($field)) {
          continue;
        }
        foreach ($node->get($field)->referencedEntities() as $term) {
          if (!$this->access->canView($term)) {
            continue;
          }
          $tid = (int) $term->id();
          $terms[$tid]['title'] = $term->label();
          $terms[$tid]['tid'] = $tid;
          $terms[$tid]['url'] = $term->toUrl()->toString();
          $terms[$tid]['hits'][(int) $node->id()] = [
            'nid' => (int) $node->id(),
            'title' => $node->label(),
            'url' => $node->toUrl()->toString(),
          ];
        }
      }
    }
    $index = [];
    foreach ($terms as $term) {
      $letter = mb_strtoupper(mb_substr($term['title'], 0, 1));
      $letter = preg_match('/^[A-Z]$/', $letter) ? $letter : '#';
      $term['hits'] = array_values($term['hits']);
      $index[$letter][] = $term;
    }

    ksort($index);
    foreach ($index as &$entries) {
      usort($entries, static fn(array $a, array $b): int => strnatcasecmp($a['title'], $b['title']));
    }
    return $index;
  }

  /**
   * Returns curated transcription media (not OCR) for the given nodes.
   *
   * @param \Drupal\node\NodeInterface[] $nodes
   *   Nodes to inspect.
   *
   * @return array<int, array<string, mixed>>
   *   Transcription rows.
   */
  public function getTranscriptions(array $nodes): array {
    $node_ids = array_values(array_unique(array_map(static fn(NodeInterface $node): int => (int) $node->id(), $nodes)));
    if (!$node_ids) {
      return [];
    }

    $media_storage = $this->entityTypeManager->getStorage('media');
    $query = $media_storage->getQuery()->condition('field_media_of', $node_ids, 'IN')
      ->condition('field_media_use', self::TRANSCRIPTION_USE)
      ->condition('status', 1)->accessCheck(TRUE)->sort('name');
    $mids = $query->execute();
    if (!$mids) {
      return [];
    }

    $nodes_by_id = [];
    foreach ($nodes as $node) {
      $nodes_by_id[(int) $node->id()] = $node;
    }

    $transcriptions = [];
    /** @var \Drupal\media\MediaInterface[] $media_items */
    $media_items = $media_storage->loadMultiple($mids);
    foreach ($media_items as $media) {
      $parent = $this->getMediaParent($media, $nodes_by_id);
      if (!$parent || !$this->access->canView($media) || !$this->canReadFiles($parent)) {
        continue;
      }
      $file = $this->downloadResolver->getFile($media);
      if (!$file) {
        continue;
      }
      $nid = (int) $parent->id();
      $is_pdf = $file && ($file->getMimeType() === 'application/pdf'
        || strtolower(pathinfo($file->getFileUri(), PATHINFO_EXTENSION)) === 'pdf');
      $text = $is_pdf ? '' : $this->readTextFile($file);
      $unavailable = !$is_pdf && ($text === NULL || trim($text) === '');
      if ($unavailable) {
        // A storage repair may restore the bytes without saving the entity.
        $this->access->track((new CacheableMetadata())->setCacheMaxAge(0));
      }
      $transcriptions[$nid][] = [
        'mid' => (int) $media->id(),
        'title' => $media->label(),
        'node_title' => $parent ? $parent->label() : '',
        'node_url' => $parent ? $parent->toUrl()->toString() : '',
        'url' => $media->toUrl()->toString(),
        'file_url' => $file ? $file->createFileUrl(FALSE) : '',
        'is_pdf' => (bool) $is_pdf,
        'text' => $text ?? '',
        'unavailable' => $unavailable,
        'truncated' => $file && !$is_pdf && $file->getSize() > 100000,
      ];
    }

    return $transcriptions ? array_merge(...array_values($transcriptions)) : [];
  }

  /**
   * Performs page-scoped full-text search.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  public function searchWithinPage(NodeInterface $page, string $query, int $limit = 10): array {
    $query = trim($query);
    if ($query === '') {
      return [];
    }

    $results = $this->searchApiWithinNode($page, $query, $limit);
    if ($results) {
      return $results;
    }

    $haystacks = [
      $page->label(),
      $this->getDescription($page),
    ];
    foreach ($this->getTranscriptions([$page]) as $transcription) {
      $haystacks[] = $transcription['text'] ?? '';
    }

    foreach ($haystacks as $text) {
      if ($text !== '' && stripos($text, $query) !== FALSE) {
        return [$this->normalizeSearchResult($page, $this->buildSnippet($text, $query), 'page')];
      }
    }

    return [];
  }

  /**
   * Uses Search API/Solr for source-scoped full-text search.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  protected function searchApiWithinSource(NodeInterface $source, string $query, int $limit, int $offset = 0): ?array {
    return $this->searchApi($query, $limit, [
      'field_descendant_of' => (int) $source->id(),
    ], $offset, $source);
  }

  /**
   * Uses Search API/Solr for node-scoped full-text search.
   *
   * @param \Drupal\node\NodeInterface $node
   *   Node to search.
   * @param string $query
   *   Search query.
   * @param int $limit
   *   Maximum result count.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  protected function searchApiWithinNode(NodeInterface $node, string $query, int $limit): ?array {
    return $this->searchApi($query, $limit, [
      'nid' => (int) $node->id(),
    ]);
  }

  /**
   * Uses Search API/Solr for full-text search with exact filters.
   *
   * @param string $query
   *   Search query.
   * @param int $limit
   *   Maximum result count.
   * @param array<string, int> $conditions
   *   Search API field conditions.
   * @param int $offset
   *   Result offset.
   * @param \Drupal\node\NodeInterface|null $scope
   *   Optional hierarchy scope, verified again on each returned entity.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  protected function searchApi(string $query, int $limit, array $conditions, int $offset = 0, ?NodeInterface $scope = NULL): ?array {
    try {
      /** @var \Drupal\search_api\IndexInterface|null $index */
      $index = $this->entityTypeManager->getStorage('search_api_index')->load($this->configFactory->get('lehigh_islandora.journal_browser')->get('search_index') ?? 'default_solr_index');
      if (!$index || !$index->status()) {
        return NULL;
      }
      $this->access->track($index);
      $this->access->track($index->getServerInstance());
      $this->access->track($this->configFactory->get('lehigh_islandora.journal_browser'));

      $available_fields = array_keys($index->getFields());
      if (array_diff(array_keys($conditions), $available_fields)) {
        return NULL;
      }
      $fulltext_fields = $index->getFulltextFields();

      $search = $index->query([
        'search id' => 'lehigh_islandora_source_browser',
      ]);
      $search->keys($query);
      if ($fulltext_fields) {
        $search->setFulltextFields($fulltext_fields);
      }
      foreach ($conditions as $field => $value) {
        if ($field === 'field_descendant_of' && in_array('nid', $available_fields, TRUE)) {
          $group = $search->createConditionGroup('OR');
          $group->addCondition($field, $value);
          $group->addCondition('nid', $value);
          $search->addConditionGroup($group);
        }
        else {
          $search->addCondition($field, $value);
        }
      }
      $search->range($offset, $limit);
      $search->sort('search_api_relevance', 'DESC');

      $result_set = $search->execute();
      $this->access->track((new CacheableMetadata())->setCacheTags(['search_api_list']));
      $result_set->preLoadResultItems();
      $results = [];
      foreach ($result_set->getResultItems() as $item) {
        $object = $item->getOriginalObject(TRUE);
        $node = $object ? $object->getValue() : NULL;
        if (!$node instanceof NodeInterface || !$this->access->canView($node) || !$this->canReadFiles($node) || ($scope && !$this->isDescendantOf($node, $scope))) {
          continue;
        }
        $results[] = $this->normalizeSearchResult($node, $item->getExcerpt(), 'full_text');
      }

      return $results;
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Performs a conservative source-scoped metadata fallback search.
   *
   * @return array<int, array<string, mixed>>
   *   Normalized search result rows.
   */
  protected function metadataSearchWithinSource(NodeInterface $source, string $query, int $limit, int $offset = 0): array {
    $matches = [];
    $nodes = [(int) $source->id() => $source] + $this->getDescendants($source);
    foreach ($nodes as $node) {
      $text = $node->label() . "\n" . $this->getDescription($node);
      foreach (['field_subject', 'field_subject_general', 'field_subjects_name'] as $field) {
        if ($node->hasField($field)) {
          foreach ($node->get($field)->referencedEntities() as $term) {
            if ($this->access->canView($term)) {
              $text .= "\n" . $term->label();
            }
          }
        }
      }
      if (mb_stripos($text, $query) !== FALSE) {
        $matches[] = $this->normalizeSearchResult($node, $this->buildSnippet($text, $query), 'metadata');
      }
    }
    return array_slice($matches, $offset, $limit);
  }

  /**
   * Normalizes one search result row.
   */
  protected function normalizeSearchResult(NodeInterface $node, ?string $snippet, string $match_source): array {
    $snippet = trim((string) $snippet);
    if ($snippet === '') {
      $snippet = $this->getDescription($node);
    }

    return [
      'node' => $node,
      'nid' => (int) $node->id(),
      'title' => $node->label(),
      'model' => $this->getModel($node),
      'description' => $this->getDescription($node),
      'snippet' => Xss::filter($snippet, ['strong', 'em']),
      'url' => $node->toUrl()->toString(),
      'match_source' => $match_source,
    ];
  }

  /**
   * Builds a short plain-text snippet around the first match.
   */
  protected function buildSnippet(string $text, string $query): string {
    $text = trim(strip_tags($text));
    $position = mb_stripos($text, $query);
    if ($position === FALSE) {
      return mb_substr($text, 0, 300);
    }

    $start = max(0, $position - 120);
    $snippet = mb_substr($text, $start, 300);
    return ($start > 0 ? '...' : '') . $snippet;
  }

  /**
   * Returns a node model label.
   */
  public function getModel(NodeInterface $node): string {
    if ($node->hasField('field_model') && !$node->get('field_model')->isEmpty() && $node->get('field_model')->entity) {
      return $node->get('field_model')->entity->label();
    }
    return '';
  }

  /**
   * Returns a part-detail row by type.
   */
  public function getPartDetail(NodeInterface $node, string $type): array {
    if (!$node->hasField('field_part_detail') || $node->get('field_part_detail')->isEmpty()) {
      return ['caption' => '', 'number' => '', 'title' => ''];
    }

    foreach ($node->get('field_part_detail') as $part) {
      if ((string) $part->type === $type) {
        return [
          'caption' => (string) $part->caption,
          'number' => (string) $part->number,
          'title' => (string) $part->title,
        ];
      }
    }

    return ['caption' => '', 'number' => '', 'title' => ''];
  }

  /**
   * Builds available download links for a node.
   */
  public function getDownloads(NodeInterface $node): array {
    return $this->downloadResolver->resolve($node);
  }

  /**
   * Resolves downloads for a set of pages or entries together.
   */
  public function getDownloadsForNodes(array $nodes): array {
    return $this->downloadResolver->resolveMany($nodes);
  }

  /**
   * Uses the common file/viewer access policy.
   */
  public function canReadFiles(NodeInterface $node): bool {
    return $this->access->canReadFiles($node);
  }

  /**
   * Returns an accessible thumbnail URL without exposing restricted media.
   */
  public function getThumbnail(NodeInterface $node): string {
    if (!$this->canReadFiles($node) || !$node->hasField('field_thumbnail')) {
      return '';
    }
    $media = $node->get('field_thumbnail')->entity;
    if (!$media instanceof MediaInterface || !$this->access->canView($media)) {
      return '';
    }
    $file = $this->downloadResolver->getFile($media);
    return $file && str_starts_with($file->getMimeType(), 'image/') ? $file->createFileUrl(FALSE) : '';
  }

  /**
   * Returns displayable description text when available.
   */
  public function getDescription(NodeInterface $node): string {
    foreach (['field_abstract', 'field_description', 'body'] as $field_name) {
      if ($node->hasField($field_name) && !$node->get($field_name)->isEmpty()) {
        return trim(strip_tags((string) $node->get($field_name)->value));
      }
    }
    return '';
  }

  /**
   * Returns the parent node for a media item from a candidate map.
   *
   * @param \Drupal\media\MediaInterface $media
   *   Media item.
   * @param array<int, \Drupal\node\NodeInterface> $nodes_by_id
   *   Candidate parent nodes keyed by ID.
   */
  protected function getMediaParent(MediaInterface $media, array $nodes_by_id): ?NodeInterface {
    if (!$media->hasField('field_media_of') || $media->get('field_media_of')->isEmpty()) {
      return NULL;
    }

    $node_id = (int) $media->get('field_media_of')->target_id;
    return $nodes_by_id[$node_id] ?? NULL;
  }

  /**
   * Reads a bounded text preview from a file when it is plain text.
   */
  protected function readTextFile(FileInterface $file): ?string {
    $uri = $file->getFileUri();
    $extension = strtolower(pathinfo($uri, PATHINFO_EXTENSION));
    if (!str_starts_with($file->getMimeType(), 'text/') && !in_array($extension, ['txt', 'text', 'hocr', 'html', 'htm'], TRUE)) {
      return NULL;
    }

    $text = @file_get_contents($uri, FALSE, NULL, 0, 100000);
    if ($text === FALSE) {
      return NULL;
    }

    if (!in_array($extension, ['hocr', 'html', 'htm'], TRUE) && $file->getMimeType() !== 'text/html') {
      return $text;
    }
    return trim(strip_tags(preg_replace('/<\/(p|div|br|li)>/i', "\n", $text)));
  }

  /**
   * Sorts nodes chronologically, then by part detail, then title.
   */
  protected function compareNodes(NodeInterface $a, NodeInterface $b): int {
    $date_a = $this->getDate($a);
    $date_b = $this->getDate($b);
    if ($date_a !== $date_b) {
      return $date_a === '' ? 1 : ($date_b === '' ? -1 : strcmp($date_a, $date_b));
    }

    $page_a = $this->getPartDetail($a, 'page')['number'];
    $page_b = $this->getPartDetail($b, 'page')['number'];
    if ($page_a !== $page_b) {
      return strnatcasecmp($page_a, $page_b);
    }

    return strnatcasecmp($a->label(), $b->label());
  }

}
