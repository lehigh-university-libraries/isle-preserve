<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\JournalBrowser;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Builds one complete, shareable source-browser state from Drupal metadata.
 */
final class JournalBrowserBuilder {

  /**
   * The browser route path, generated once per request.
   */
  protected ?string $basePath = NULL;

  /**
   * Constructs the builder.
   */
  public function __construct(
    protected JournalBrowserRepository $repository,
    protected RequestStack $requestStack,
    protected BrowserAccess $access,
    protected BrowserTargetResolver $targets,
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Builds server-rendered and API state using the same access decisions.
   */
  public function build(NodeInterface $source): array {
    $this->access->reset();
    $this->access->canView($source);
    $config = $this->configFactory->get('lehigh_islandora.journal_browser');
    $this->access->track($config);
    $request = $this->requestStack->getCurrentRequest();
    $query = trim((string) ($request?->query->get('q', '') ?? ''));
    $tab = (string) ($request?->query->get('tab', $config->get('default_tab') ?? 'pages') ?? 'pages');
    $tab = in_array($tab, ['pages', 'entries', 'index', 'transcription', 'about'], TRUE) ? $tab : 'pages';
    $scope = $request?->query->get('scope') === 'issue' ? 'issue' : 'source';
    $state = ['q' => $query, 'tab' => $tab, 'scope' => $scope];
    $letters = $this->repository->getSubjectIndexLetters($source);
    $summaries = $this->repository->getIssueSummaries($source);
    $issue_id = (int) ($request?->query->get('issue') ?? 0);
    if (!isset($summaries[$issue_id])) {
      $issue_id = (int) (array_key_first($summaries) ?? 0);
    }
    $volumes = [];
    foreach ($summaries as $id => &$summary) {
      $summary['active'] = $id === $issue_id;
      $summary['url'] = $this->browserUrl($source, $state + ['issue' => $id]);
      // Include the year: some legacy newspapers reused volume numbers.
      $year = substr($summary['date'], 0, 4);
      $key = $year . ':volume-' . $summary['volume_number'];
      $volume_label = trim($year . ($summary['volume_number'] !== '' ? ' (Vol. ' . $summary['volume_number'] . ')' : '')) ?: 'Undated documents';
      $volumes[$key] ??= ['key' => $key, 'label' => $volume_label, 'active' => FALSE, 'issues' => []];
      $volumes[$key]['issues'][] = $summary;
      $volumes[$key]['active'] = $volumes[$key]['active'] || $summary['active'];
    }
    unset($summary);
    $selected = NULL;
    $available_tabs = $letters ? ['index'] : [];
    $issue = $issue_id ? $this->repository->loadNode($issue_id) : NULL;
    if ($issue) {
      $api = $request?->attributes->get('_route') === 'lehigh_islandora.source_browser_json';
      $item_ids = $this->repository->getIssueItemIds($issue_id);
      $page_labels = $this->repository->getIssuePageSummaries($issue_id);
      $page_ids = array_keys($page_labels);
      $page_id = (int) ($request?->query->get('page') ?? 0);
      if (!isset($page_labels[$page_id])) {
        $page_id = (int) ($page_ids[0] ?? 0);
      }
      $state['issue'] = $issue_id;
      $state['page'] = $page_id;
      $available_tabs = [];
      $page_node = $page_id ? $this->repository->loadNode($page_id) : NULL;
      if ($this->repository->getDate($issue) || $this->repository->getDescription($issue) || $this->metadata($issue)
        || ($page_node && ($this->repository->getDate($page_node) || $this->repository->getDescription($page_node) || $this->metadata($page_node)))) {
        $available_tabs[] = 'about';
      }
      if ($page_ids) {
        array_unshift($available_tabs, 'pages');
      }
      if ($item_ids['entries']) {
        $available_tabs[] = 'entries';
      }
      if ($letters) {
        $available_tabs[] = 'index';
      }
      $transcript_nodes = $page_node ? [$page_node, $issue] : [$issue];
      if ($this->repository->hasTranscriptions($transcript_nodes)) {
        $available_tabs[] = 'transcription';
      }
      if (!in_array($tab, $available_tabs, TRUE)) {
        $tab = $available_tabs[0] ?? 'pages';
        $state['tab'] = $tab;
      }
      $items = $api || $tab === 'entries' ? $this->repository->getIssueItems($issue) : [
        'pages' => $tab === 'pages' ? $this->repository->loadPageBatch($page_ids, $page_id) : [],
        'entries' => [],
      ];
      $canvases = $tab === 'pages' ? $this->targets->getCanvases($issue) : [];
      $download_nodes = in_array($tab, ['pages', 'entries'], TRUE)
        ? array_merge([$issue], array_values($items['pages']), array_values($items['entries'])) : [];
      $downloads = $download_nodes ? $this->repository->getDownloadsForNodes($download_nodes) : [];
      $navigation = [];
      foreach ($page_labels as $id => $label) {
        $navigation[$id] = $label + [
          'active' => $id === $page_id,
          'navigation_url' => $this->browserUrl($source, array_replace($state, ['page' => $id])),
        ] + ($canvases[$id] ?? []);
      }
      $pages = [];
      foreach ($items['pages'] as $id => $page) {
        $pages[$id] = $this->item($source, $page, $state, $canvases[$id] ?? [], $downloads[$id] ?? []);
        $pages[$id]['active'] = (int) $id === $page_id;
      }
      $entries = [];
      if ($tab === 'entries' || $request?->attributes->get('_route') === 'lehigh_islandora.source_browser_json') {
        foreach ($items['entries'] as $entry) {
          $entry_page = $this->entryPage($entry, $items['pages']);
          $entries[] = $this->item($source, $entry, array_replace($state, ['page' => $entry_page]), $canvases[$entry_page] ?? [], $downloads[(int) $entry->id()] ?? []);
        }
      }
      $selected = $summaries[$issue_id] + [
        'description' => $this->repository->getDescription($issue),
        'date' => $this->repository->getDate($issue),
        'metadata' => $tab === 'about' || $request?->attributes->get('_route') === 'lehigh_islandora.source_browser_json' ? $this->metadata($issue) : [],
        'url' => $issue->toUrl()->toString(),
      ];
      $selected['url'] = $issue->toUrl()->toString();
      $selected['downloads'] = $downloads[$issue_id] ?? [];
      $selected['pages'] = array_values($pages);
      $selected['entries'] = $entries;
      $selected['page_navigation'] = array_values($navigation);
      $selected['selected_page'] = $pages[$page_id] ?? ($page_node
        ? $this->item($source, $page_node, $state, [], []) : NULL);
      $selected['previous_page'] = $this->neighbor($navigation, $page_id, -1);
      $selected['next_page'] = $this->neighbor($navigation, $page_id, 1);
      $position = array_search($page_id, $page_ids, TRUE);
      $offset = intdiv($position === FALSE ? 0 : $position, 25) * 25;
      $selected['previous_pages_url'] = $offset > 0
        ? $this->browserUrl($source, array_replace($state, ['page' => $page_ids[$offset - 25]])) : '';
      $selected['next_pages_url'] = isset($page_ids[$offset + 25])
        ? $this->browserUrl($source, array_replace($state, ['page' => $page_ids[$offset + 25]])) : '';
      $selected['page_range'] = $page_ids ? ($offset + 1) . '–' . min($offset + 25, count($page_ids)) . ' of ' . count($page_ids) : '';
      $selected['previous_issue'] = $this->neighbor($summaries, $issue_id, -1);
      $selected['next_issue'] = $this->neighbor($summaries, $issue_id, 1);
      $selected['manifest_url'] = Url::fromUserInput('/node/' . $issue_id . '/book-manifest', ['absolute' => TRUE])->toString();
      $selected['can_view'] = $tab === 'pages' && $this->repository->canReadFiles($issue) && (bool) $canvases
        && (!$page_node || isset($canvases[$page_id]));
      $selected['transcriptions'] = $tab === 'transcription' ? $this->repository->getTranscriptions($transcript_nodes) : [];
    }
    $page_size = max(1, min(100, (int) ($config->get('page_size') ?? 25)));
    $offset = max(0, min(100000, (int) ($request?->query->get('offset') ?? 0)));
    $results = $query === '' ? [] : $this->repository->searchWithinSource($source, $query, $page_size + 1, $offset,
      $scope === 'issue' ? $issue : NULL);
    $has_next = count($results) > $page_size;
    $results = array_slice($results, 0, $page_size);
    foreach ($results as &$result) {
      $target_issue = $this->targets->getIssueId($result['node'], $summaries);
      $result['browser_url'] = $target_issue ? $this->browserUrl($source, [
        'issue' => $target_issue,
        'page' => $this->repository->getModel($result['node']) === 'Page' ? $result['nid'] : 0,
        'tab' => 'pages',
      ]) : $result['url'];
      unset($result['node']);
    }
    unset($result);
    $sources = [];
    $source_nodes = $this->repository->getSources();
    foreach ($source_nodes as $node) {
      $sources[] = [
        'nid' => (int) $node->id(),
        'label' => $node->label(),
        'active' => (int) $node->id() === (int) $source->id(),
        'url' => $this->browserUrl($node),
      ];
    }
    $letter = (string) ($request?->query->get('letter', '') ?? '');
    if (!in_array($letter, $letters, TRUE)) {
      $letter = $letters[0] ?? '';
    }
    $index = [];
    if ($tab === 'index' && $letter !== '') {
      $index = [$letter => $this->withIndexUrls($source, $this->repository->getSubjectIndexEntries($source, $letter))];
    }
    return [
      'source' => [
        'nid' => (int) $source->id(),
        'title' => $source->label(),
        'url' => $source->toUrl()->toString(),
        'browse_url' => $this->browserUrl($source),
      ],
      'sources' => $sources,
      'volumes' => array_values($volumes),
      'issues' => array_values($summaries),
      'selected_issue' => $selected,
      'query' => $query,
      'scope' => $scope,
      'offset' => $offset,
      'search_results' => $results,
      'previous_results_url' => $offset ? $this->browserUrl($source, $state + ['offset' => max(0, $offset - $page_size)]) : '',
      'next_results_url' => $has_next ? $this->browserUrl($source, $state + ['offset' => $offset + $page_size]) : '',
      'tab' => $tab,
      'tabs' => array_map(fn(string $key): string => $this->browserUrl($source, array_replace($state, ['tab' => $key])),
        array_combine(
          $available_tabs,
          $available_tabs,
        )),
      'index' => $index,
      'index_letters' => array_combine($letters, array_map(
        fn(string $key): string => $this->browserUrl($source, array_replace($state, ['letter' => $key, 'tab' => 'index'])),
        $letters,
      )) ?: [],
      'index_all_url' => $this->browserUrl($source, array_replace($state, ['tab' => 'index'])),
      'letter' => $letter,
      'subcollections' => array_map(fn(NodeInterface $node): array => [
        'title' => $node->label(),
        'url' => $this->repository->isBrowserSource($node) ? $this->browserUrl($node) : $node->toUrl()->toString(),
      ], array_values($this->repository->getSubcollections($source))),
      '#cacheability' => $this->access->getCacheability(),
    ];
  }

  /**
   * Returns the book-style index, optionally only the entry for one term.
   */
  public function buildIndex(NodeInterface $source, ?int $tid = NULL): array {
    $index = [];
    foreach ($this->repository->getSubjectIndexLetters($source) as $letter) {
      $entries = $this->repository->getSubjectIndexEntries($source, $letter);
      if ($tid !== NULL) {
        $entries = array_values(array_filter($entries, static fn(array $entry): bool => in_array($tid, $entry['tids'], TRUE)));
      }
      if ($entries) {
        $index[$letter] = $this->withIndexUrls($source, $entries);
      }
    }
    return $index;
  }

  /**
   * Adds browser links to cached index entries.
   */
  protected function withIndexUrls(NodeInterface $source, array $entries): array {
    foreach ($entries as &$entry) {
      foreach ($entry['groups'] as &$group) {
        $group['browser_url'] = $this->browserUrl($source, ['issue' => $group['issue'], 'tab' => 'pages']);
        foreach ($group['hits'] as &$hit) {
          $hit['browser_url'] = $this->browserUrl($source, [
            'issue' => $group['issue'],
            'page' => $hit['nid'],
            'tab' => 'pages',
          ]);
        }
        unset($hit);
      }
      unset($group);
    }
    return $entries;
  }

  /**
   * Finds an entry's first child page or its page-number metadata target.
   */
  protected function entryPage(NodeInterface $entry, array $pages): int {
    $number = $this->repository->getPartDetail($entry, 'page')['number'];
    foreach ($pages as $id => $page) {
      if ($this->repository->isDescendantOf($page, $entry) || ($number !== '' && $this->repository->getPartDetail($page, 'page')['number'] === $number)) {
        return (int) $id;
      }
    }
    return 0;
  }

  /**
   * Normalizes a page/entry and keeps page state in every link.
   */
  protected function item(NodeInterface $source, NodeInterface $node, array $state, array $canvas, array $downloads): array {
    $id = (int) $node->id();
    $is_page = $this->repository->getModel($node) === 'Page';
    $state['page'] = $is_page ? $id : $state['page'];
    $detail = $this->repository->getPartDetail($node, 'page');
    $api = $this->requestStack->getCurrentRequest()?->attributes->get('_route') === 'lehigh_islandora.source_browser_json';
    $show_row = in_array($state['tab'], ['pages', 'entries'], TRUE);
    return [
      'nid' => $id,
      'title' => $node->label(),
      'page_label' => $detail['number'] ?: $detail['title'],
      'date' => $this->repository->getDate($node),
      'description' => $api || $show_row || ($id === $state['page'] && $state['tab'] === 'about') ? $this->repository->getDescription($node) : '',
      'metadata' => $api || ($id === $state['page'] && $state['tab'] === 'about') ? $this->metadata($node) : [],
      'thumbnail' => $state['tab'] === 'pages' ? $this->repository->getThumbnail($node) : '',
      'url' => $api || $show_row ? $node->toUrl()->toString() : '',
      'browser_url' => $api || $show_row ? $this->browserUrl($source, array_replace($state, ['tab' => 'pages'])) : '',
      'navigation_url' => $this->browserUrl($source, $state),
      'transcription_url' => $api || $state['tab'] === 'pages' ? $this->browserUrl($source, array_replace($state, ['tab' => 'transcription'])) : '',
      'downloads' => in_array($state['tab'], ['pages', 'entries'], TRUE) ? $downloads : [],
    ] + $canvas;
  }

  /**
   * Supplies metadata for page and volume descriptions without raw HTML.
   */
  public function metadata(NodeInterface $node): array {
    $rows = [];
    foreach ([
      'field_publisher', 'field_note', 'field_rights', 'field_source',
      'field_subject', 'field_subject_general', 'field_subjects_name',
      'field_geographic_subject',
    ] as $name) {
      if (!$node->hasField($name) || $node->get($name)->isEmpty()) {
        continue;
      }
      $field = $node->get($name);
      $values = [];
      foreach ($field as $item) {
        if (isset($item->target_id) && $item->entity) {
          if ($this->access->canView($item->entity)) {
            $values[] = ['label' => $item->entity->label(), 'url' => $item->entity->toUrl()->toString()];
          }
        }
        elseif (isset($item->value)) {
          $values[] = ['label' => trim(strip_tags((string) $item->value))];
        }
      }
      if ($values) {
        $rows[] = ['label' => $field->getFieldDefinition()->getLabel(), 'values' => $values];
      }
    }
    return $rows;
  }

  /**
   * Gets a neighbor from an ordered list without wrapping at either end.
   */
  protected function neighbor(array $items, int $id, int $direction): ?array {
    $keys = array_keys($items);
    $position = array_search($id, $keys, TRUE);
    return $position !== FALSE && isset($keys[$position + $direction]) ? $items[$keys[$position + $direction]] : NULL;
  }

  /**
   * Makes stable URLs from validated state; routing adds any site base path.
   */
  public function browserUrl(NodeInterface $source, array $query = []): string {
    // Generate the route once; index letters can need thousands of links.
    $this->basePath ??= Url::fromRoute('lehigh_islandora.source_browser_landing')->toString();
    return $this->basePath . '?' . UrlHelper::buildQuery(['source' => (int) $source->id()]
      + array_filter($query, static fn(mixed $value): bool => $value !== '' && $value !== 0));
  }

}
