<?php

declare(strict_types=1);

namespace Drupal\lehigh_islandora\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Controller\ControllerBase;
use Drupal\lehigh_islandora\JournalBrowser\BrowserAccess;
use Drupal\lehigh_islandora\JournalBrowser\JournalBrowserBuilder;
use Drupal\lehigh_islandora\JournalBrowser\JournalBrowserRepository;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Serves the same accessible source-browser state as HTML and JSON.
 */
final class SourceBrowserController extends ControllerBase {

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected JournalBrowserBuilder $builder,
    protected JournalBrowserRepository $repository,
    protected BrowserAccess $browserAccess,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('lehigh_islandora.journal_browser.builder'),
      $container->get('lehigh_islandora.journal_browser.repository'),
      $container->get('lehigh_islandora.source_browser.access'),
    );
  }

  /**
   * Supplies the landing route title.
   */
  public function landingTitle(): string {
    return (string) $this->t('Pfaffs');
  }

  /**
   * Resolves an explicitly requested or the first metadata-enabled source.
   */
  public function landing(Request $request): array {
    $requested = (int) $request->query->get('source');
    if ($requested > 0) {
      $node = $this->entityTypeManager()->getStorage('node')->load($requested);
      if (!$node instanceof NodeInterface) {
        throw new NotFoundHttpException();
      }
      return $this->view($node);
    }
    $sources = $this->repository->getSources();
    if ($node = reset($sources)) {
      return $this->view($node);
    }
    $build = ['#markup' => $this->t('No browsable sources were found.')];
    $this->browserAccess->getCacheability()->applyTo($build);
    return $build;
  }

  /**
   * Renders the browser and current Islandora viewer.
   */
  public function view(NodeInterface $node): array {
    $this->assertSource($node);
    $browser = $this->builder->build($node);
    $selected = $browser['selected_issue'];
    $viewer = [];
    if ($browser['tab'] === 'pages' && $selected && $selected['can_view']) {
      $viewer = [
        '#theme' => 'mirador',
        '#mirador_view_id' => 'mirador_' . $selected['nid'],
        '#iiif_manifest_url' => $selected['manifest_url'],
        '#thumbnail_navigation_position' => 'far-right',
        '#window_config' => [
          'canvasId' => $selected['selected_page']['canvas'] ?? '',
          'sideBarOpen' => FALSE,
          'textOverlay' => [
            'enabled' => FALSE,
            'selectable' => FALSE,
            'visible' => FALSE,
          ],
        ],
      ];
    }
    if ($browser['tab'] === 'transcription' && $browser['selected_issue']) {
      foreach ($browser['selected_issue']['transcriptions'] as &$transcript) {
        if ($transcript['is_pdf']) {
          $media = $this->entityTypeManager()->getStorage('media')->load($transcript['mid']);
          if ($media) {
            $transcript['pdf_viewer'] = $this->entityTypeManager()->getViewBuilder('media')->view($media, 'pdfjs');
          }
        }
      }
      unset($transcript);
    }
    $build = [
      '#theme' => 'lehigh_source_browser',
      '#browser' => $browser,
      '#selected_issue_viewer' => $viewer,
      '#attached' => [
        'library' => ['lehigh_islandora/source-browser'],
        // Keep AJAX settings well-formed on tabs without a viewer.
        'drupalSettings' => ['mirador' => ['viewers' => []]],
      ],
    ];
    $browser['#cacheability']->applyTo($build);
    return $build;
  }

  /**
   * Returns the browser model with complete aggregate cache metadata.
   */
  public function json(NodeInterface $node): CacheableJsonResponse {
    $this->assertSource($node);
    $browser = $this->builder->build($node);
    $cacheability = $browser['#cacheability'];
    unset($browser['#cacheability']);
    return (new CacheableJsonResponse($browser))->addCacheableDependency($cacheability);
  }

  /**
   * Returns only the transcription and page details for an existing viewer.
   */
  public function transcription(NodeInterface $node, int $issue_id, int $page_id): CacheableJsonResponse {
    $this->browserAccess->reset();
    $this->assertSource($node);
    $storage = $this->entityTypeManager()->getStorage('node');
    $issue = $storage->load($issue_id);
    $page = $storage->load($page_id);
    if (!$issue instanceof NodeInterface || !$page instanceof NodeInterface
      || !$this->repository->isDescendantOf($issue, $node)
      || !$this->repository->isDescendantOf($page, $issue)
      || $this->repository->getModel($page) !== 'Page'
      || !$this->repository->canReadFiles($issue) || !$this->repository->canReadFiles($page)) {
      throw new NotFoundHttpException();
    }
    $data = [
      'transcriptions' => $this->repository->getTranscriptions([$page, $issue]),
    ];
    return (new CacheableJsonResponse($data))->addCacheableDependency($this->browserAccess->getCacheability());
  }

  /**
   * Returns scoped search results and stable pagination URLs.
   */
  public function search(NodeInterface $node): CacheableJsonResponse {
    $this->assertSource($node);
    $browser = $this->builder->build($node);
    return (new CacheableJsonResponse([
      'query' => $browser['query'],
      'scope' => $browser['scope'],
      'offset' => $browser['offset'],
      'results' => $browser['search_results'],
      'previous_url' => $browser['previous_results_url'],
      'next_url' => $browser['next_results_url'],
    ]))->addCacheableDependency($browser['#cacheability']);
  }

  /**
   * Returns source-local index facets or one term's page/range hits.
   */
  public function index(NodeInterface $node, ?int $term_id = NULL): CacheableJsonResponse {
    $this->assertSource($node);
    $index = $this->builder->buildIndex($node, $term_id);
    if ($term_id !== NULL) {
      $entry = $index ? reset($index)[0] : NULL;
      if (!$entry) {
        throw new NotFoundHttpException();
      }
      return (new CacheableJsonResponse($entry))->addCacheableDependency($this->browserAccess->getCacheability());
    }
    return (new CacheableJsonResponse($index))->addCacheableDependency($this->browserAccess->getCacheability());
  }

  /**
   * Returns accessible PDFs for the selected issue, or the source itself.
   */
  public function downloads(NodeInterface $node): CacheableJsonResponse {
    $this->assertSource($node);
    $browser = $this->builder->build($node);
    $downloads = $browser['selected_issue']['downloads'] ?? $this->repository->getDownloads($node);
    return (new CacheableJsonResponse($downloads))->addCacheableDependency($this->browserAccess->getCacheability());
  }

  /**
   * Every entry point uses the collection metadata switch and view access.
   */
  protected function assertSource(NodeInterface $node): void {
    if (!$this->repository->isBrowserSource($node)) {
      throw new NotFoundHttpException();
    }
  }

}
