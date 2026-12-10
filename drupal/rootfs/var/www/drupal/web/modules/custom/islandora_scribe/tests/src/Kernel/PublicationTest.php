<?php

namespace Drupal\Tests\islandora_scribe\Kernel;

use Symfony\Component\Yaml\Yaml;
use Drush\Log\DrushLoggerManager;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\islandora_scribe\Controller\EditorController;
use Drupal\islandora_scribe\Commands\ScribeCommands;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\user\UserInterface;
use GuzzleHttp\Middleware;
use Drupal\Core\File\FileSystemInterface;
use Drupal\islandora\IslandoraUtils;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\node\NodeInterface;
use Drupal\media\MediaTypeInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Site\Settings;
use Drupal\file\FileInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\islandora\MediaSource\MediaSourceService;
use Drupal\islandora_scribe\Integration;
use Drupal\islandora_scribe\RuntimeSettings;
use Drupal\islandora_scribe\SignedEvent;
use Drupal\media\MediaInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Psr\Log\NullLogger;

/**
 * Exercises durable acceptance, ordering, replacement and storage retry.
 */
#[\PHPUnit\Framework\Attributes\Group('islandora_scribe')]
final class PublicationTest extends KernelTestBase {

  /**
   * Tests that catalog authority identifiers reach Scribe.
   */
  public function testCatalogMetadataIncludesGettyAndCatalogLanguage(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(123);
    $node->method('label')->willReturn('Page');
    $node->method('hasField')->willReturnCallback(fn($name) => in_array($name, ['field_genre', 'field_language'], TRUE));
    $genreTerm = $this->createMock(TermInterface::class);
    $genreTerm->method('hasField')->willReturnCallback(fn($name) => $name === 'field_authority_link');
    $uri = $this->createMock(FieldItemListInterface::class);
    $uri->method('getValue')->willReturn([['source' => 'aat', 'uri' => 'http://vocab.getty.edu/aat/300026656']]);
    $genreTerm->method('get')->willReturn($uri);
    $genre = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $genre->method('referencedEntities')->willReturn([$genreTerm]);
    $languageTerm = $this->createMock(TermInterface::class);
    $languageTerm->method('hasField')->willReturn(TRUE);
    $authority = $this->createMock(FieldItemListInterface::class);
    $authority->method('getValue')->willReturn([[
      'source' => 'iso639-2',
      'uri' => 'http://id.loc.gov/vocabulary/iso639-2/lat',
    ]
]);
    $languageTerm->method('get')->willReturn($authority);
    $language = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $language->method('referencedEntities')->willReturn([$languageTerm]);
    $node->method('get')->willReturnCallback(fn($name) => $name === 'field_genre' ? $genre : $language);
    self::assertSame([
      'external_identifier' => '123',
      'title' => 'Page',
      'catalog.genre' => 'http://vocab.getty.edu/aat/300026656',
      'catalog.language' => 'lat',
    ], $this->integration->catalogMetadata($node));
  }

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];
  /**
   * The integration under test.
   */
  private Integration $integration;
  /**
   * The mock HTTP handler.
   */
  private MockHandler $http;
  /**
   * Captured export requests.
   */
  private array $requests = [];
  /**
   * Whether to simulate a storage failure.
   */
  private bool $failStorage = FALSE;
  /**
   * Whether the derivative media already exists.
   */
  private bool $targetExists = TRUE;
  /**
   * The number of file writes.
   */
  private int $writes = 0;
  /**
   * The number of media saves.
   */
  private int $mediaSaves = 0;
  /**
   * The file currently referenced by the media.
   */
  private int $mediaFileId = 20;
  /**
   * The stored derivative mapping.
   */
  private array $mapping;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $root = dirname(__DIR__, 3);
    require_once $root . '/islandora_scribe.install';
    foreach (['RuntimeSettings', 'SignedEvent', 'Integration'] as $class) {
      require_once $root . '/src/' . $class . '.php';
    }
    $database = $this->container->get('database');
    foreach (islandora_scribe_schema() as $table => $schema) {
      $database->schema()->createTable($table, $schema);
    }
    $settings = new RuntimeSettings(new Settings([
      'islandora_scribe' => [
        'base_url' => 'https://scribe.example',
        'workspace_id' => 42,
        'webhook_secret' => str_repeat('w', 32),
        'correlation_secret' => str_repeat('c', 32),
        'api_key' => 'test-read-key',
      ],
    ]));
    $old = $this->createMock(FileInterface::class);
    $old->method('id')->willReturn(20);
    $old->method('getFileUri')->willReturn('public://test.hocr');
    $new = $this->createMock(FileInterface::class);
    $new->method('id')->willReturn(21);
    $media = $this->createMock(MediaInterface::class);
    $media->method('id')->willReturn(10);
    $media->method('bundle')->willReturn('file');
    $media->method('set')->willReturnCallback(function ($field, $value) use ($media) {
      self::assertSame('field_media_file', $field);
      $this->mediaFileId = $value['target_id'];
      return $media;
    });
    $media->method('save')->willReturnCallback(function () {
      $this->mediaSaves++;
      return 2;
    });
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturn($media);
    $query = $this->createMock(QueryInterface::class);
    foreach (['accessCheck', 'condition', 'range'] as $method) {
      $query->method($method)->willReturnSelf();
    }
    $query->method('execute')->willReturnCallback(fn() => $this->targetExists ? [10 => 10] : []);
    $storage->method('getQuery')->willReturn($query);
    $storage->expects(self::never())->method('create');
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(200);
    $type = $this->createMock(MediaTypeInterface::class);
    $type->method('id')->willReturn('file');
    $term = $this->createMock(TermInterface::class);
    $term->method('id')->willReturn(5);
    $nodeStorage = $this->createMock(EntityStorageInterface::class);
    $nodeStorage->method('load')->willReturn($node);
    $typeStorage = $this->createMock(EntityStorageInterface::class);
    $typeStorage->method('load')->willReturn($type);
    $termStorage = $this->createMock(EntityStorageInterface::class);
    $termStorage->method('load')->willReturn($term);
    $entities->method('getStorage')->willReturnMap([
    ['media', $storage],
    ['node', $nodeStorage],
    [
      'media_type',
      $typeStorage,
    ],
    [
      'taxonomy_term',
      $termStorage,
    ],
    ]);
    $source = $this->createMock(MediaSourceService::class);
    $source->method('getSourceFile')->willReturnCallback(fn() => $this->writes ? $new : $old);
    $source->method('getSourceFieldName')->willReturn('field_media_file');
    $source->method('putToNode')->willReturnCallback(function ($node, $type, $term, $stream, $mime) use ($media) {
      self::assertSame('text/vnd.hocr+html', $mime);
      self::assertSame('<html>published</html>', stream_get_contents($stream));
      $this->writes++;
      $this->mediaFileId = 21;
      return $media;
    });
    $files = $this->createMock(FileRepositoryInterface::class);
    $files->method('writeData')->willReturnCallback(function ($bytes) use ($new) {
      self::assertSame('<html>published</html>', $bytes);
      if ($this->failStorage) {
        throw new \RuntimeException('Simulated storage failure');
      }
      $this->writes++;
      return $new;
    });
    $fileSystem = $this->createMock(FileSystemInterface::class);
    $fileSystem->method('dirname')->willReturn('public://');
    $fileSystem->method('prepareDirectory')->willReturn(TRUE);
    $this->http = new MockHandler();
    $handler = HandlerStack::create($this->http);
    $handler->push(Middleware::history($this->requests));
    $utils = $this->createMock(IslandoraUtils::class);
    $utils->method('getTermForUri')->willReturn($term);
    $sourceMedia = $this->createMock(MediaInterface::class);
    $sourceMedia->method('id')->willReturn(1);
    $sourceMedia->method('uuid')->willReturn('source-uuid');
    $sourceMedia->method('hasField')->with(IslandoraUtils::MEDIA_OF_FIELD)->willReturn(TRUE);
    $sourceField = $this->createMock(FieldItemListInterface::class);
    $sourceField->method('getValue')->willReturn([['target_id' => 201]]);
    $sourceMedia->method('get')->with(IslandoraUtils::MEDIA_OF_FIELD)->willReturn($sourceField);
    $storage->method('loadByProperties')->willReturnCallback(fn($properties) => $properties['uuid'] === 'source-uuid' ? [$sourceMedia] : []);
    $utils->method('getMediaWithTerm')->willReturn($sourceMedia);
    $this->integration = new Integration($database, $this->container->get('queue'), $this->container->get('lock'), $entities, $source, new Client([
      'handler' => $handler,
    ]), $settings, $files, $fileSystem, new NullLogger(), $utils);
    $this->mapping = [
      'operation_id' => str_repeat('a', 32),
      'workspace_id' => 42,
      'source_media_id' => 1,
      'source_file_id' => 2,
      'derivative_media_id' => 10,
      'derivative_file_id' => 20,
      'ingest_complete' => 1,
      'external_reference_id' => 'source-uuid',
      'item_id' => 'item-1',
      'item_image_id' => 7,
      'file_uri' => 'public://test.hocr',
      'uri_hash' => hash('sha256', 'public://test.hocr'),
    ];
    $database->insert('islandora_scribe_mapping')->fields($this->mapping)->execute();
  }

  /**
   * Builds a publication event for testing.
   */
  private function event(string $id, int $revision): array {
    return [
      'id' => $id,
      'specversion' => '1.0',
      'type' => 'dev.scribe.annotations.published',
      'data' => [
        'workspaceId' => 42,
        'itemId' => 'item-1',
        'itemImageId' => 7,
        'externalReferenceId' => 'source-uuid',
        'publishedRevision' => $revision,
      ],
    ];
  }

  /**
   * Queues a mock response for the requested published revision.
   */
  private function export(int $revision): void {
    $this->http->append(new Response(200, [], json_encode([
      'itemImageId' => '7',
      'revision' => (string) $revision,
      'mediaType' => 'text/vnd.hocr+html; charset=utf-8',
      'content' => base64_encode('<html>published</html>'),
    ])));
  }

  /**
   * Immediate delivery removes only successfully applied queue items.
   */
  public function testImmediateDeliveryAndDurableRetry(): void {
    $queue = $this->container->get('queue')->get('islandora_scribe_publication', TRUE);
    $event = $this->event('immediate', 2);
    $queueId = $this->integration->accept($event);
    self::assertGreaterThan(0, $queueId);
    $this->export(2);
    $this->integration->applyNow($event['id'], $queueId);
    self::assertSame(0, (int) $queue->numberOfItems());
    self::assertSame(2, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);

    $event = $this->event('retry-immediate', 3);
    $queueId = $this->integration->accept($event);
    $this->http->append(new Response(503));
    try {
      $this->integration->applyNow($event['id'], $queueId);
      self::fail('Expected export failure.');
    }
    catch (\RuntimeException $e) {
      self::assertSame(1, (int) $queue->numberOfItems());
    }
    $this->export(3);
    $this->integration->applyNow($event['id'], $queueId);
    self::assertSame(0, (int) $queue->numberOfItems());
  }

  /**
   * An explicit pull imports the exact current mapped image revision.
   */
  public function testPullCurrentRevision(): void {
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $this->export(4);
    self::assertSame(4, $this->integration->pull(7));
    self::assertSame(4, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
    self::assertSame(0, (int) $this->container->get('queue')->get('islandora_scribe_publication', TRUE)->numberOfItems());
  }

  /**
   * Pulling an already imported revision does not export or rewrite its file.
   */
  public function testPullUnchangedRevisionDoesNotWrite(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields(['last_revision' => 4])
      ->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    self::assertSame(4, $this->integration->pull(7));
    self::assertSame(0, $this->writes);
    self::assertSame(0, $this->mediaSaves);
    self::assertCount(1, $this->requests);
  }

  /**
   * Throttled annotation and export requests retry before the pull succeeds.
   */
  public function testPullRetriesRateLimitedRequests(): void {
    $this->http->append(new Response(429, ['Retry-After' => '0']));
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $this->http->append(new Response(429, ['Retry-After' => '0']));
    $this->export(4);
    self::assertSame(4, $this->integration->pull(7));
    self::assertSame(4, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
    self::assertCount(4, $this->requests);
  }

  /**
   * Mapping lookups retry throttling and stop after the bounded attempts.
   */
  public function testLookupRateLimitAndPermanentErrors(): void {
    $method = new \ReflectionMethod(Integration::class, 'itemRequest');
    $this->http->append(new Response(429, ['Retry-After' => '0']));
    $this->http->append(new Response(200, [], '{"items":[]}'));
    self::assertSame(['items' => []], $method->invoke($this->integration, 'ListItems', []));
    self::assertCount(2, $this->requests);

    $this->http->append(new Response(429, ['Retry-After' => '1']));
    $this->http->append(new Response(200, [], '{"items":[]}'));
    $start = microtime(TRUE);
    self::assertSame(['items' => []], $method->invoke($this->integration, 'ListItems', []));
    self::assertGreaterThanOrEqual(0.9, microtime(TRUE) - $start);
    self::assertCount(4, $this->requests);

    for ($i = 0; $i < 4; $i++) {
      $this->http->append(new Response(429, ['Retry-After' => '0']));
    }
    try {
      $method->invoke($this->integration, 'ListItems', []);
      self::fail('Expected a rate-limit error after four attempts.');
    }
    catch (RequestException $e) {
      self::assertSame(429, $e->getResponse()->getStatusCode());
    }
    self::assertCount(8, $this->requests);

    $this->http->append(new Response(401));
    try {
      $method->invoke($this->integration, 'ListItems', []);
      self::fail('Expected an authentication error.');
    }
    catch (RequestException $e) {
      self::assertSame(401, $e->getResponse()->getStatusCode());
    }
    self::assertCount(9, $this->requests);

    $this->http->append(new Response(429, ['Retry-After' => '31']));
    try {
      $method->invoke($this->integration, 'ListItems', []);
      self::fail('Expected a rate-limit error for a long Retry-After.');
    }
    catch (RequestException $e) {
      self::assertSame(429, $e->getResponse()->getStatusCode());
    }
    self::assertCount(10, $this->requests);
  }

  /**
   * Bulk discovery includes mapped nodes and source media found in Scribe.
   */
  public function testDiscoverPullCandidates(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode([
      'items' => [['externalReferenceId' => 'source-uuid']],
      'nextPageToken' => 'next-page',
    ])));
    $this->http->append(new Response(200, [], json_encode([
      'items' => [['externalReferenceId' => 'source-uuid']],
    ])));
    self::assertSame([200, 201], $this->integration->pullCandidateNodeIds());
    self::assertCount(2, $this->requests);
  }

  /**
   * A bulk pull continues after individual node failures.
   */
  public function testDrushBulkContinuesAfterFailures(): void {
    require_once dirname(__DIR__, 3) . '/src/Commands/ScribeCommands.php';
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode([
      'items' => [['externalReferenceId' => 'source-uuid']],
    ])));
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $command = new ScribeCommands($this->integration, $entities, $switcher);
    $command->setLogger($this->createMock(DrushLoggerManager::class));
    $this->expectExceptionMessage('2 of 2 pages or nodes could not be imported.');
    $command->pull(NULL, ['uid' => NULL, 'image' => NULL]);
  }

  /**
   * Drush skips imported nodes by default and refreshes them when requested.
   */
  public function testDrushSkipsImportedNodesUnlessRefreshed(): void {
    require_once dirname(__DIR__, 3) . '/src/Commands/ScribeCommands.php';
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'last_revision' => 4,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $command = new ScribeCommands($this->integration, $entities, $switcher);
    $command->setLogger($this->createMock(DrushLoggerManager::class));
    $command->pull(200, ['uid' => NULL, 'image' => NULL]);
    self::assertCount(0, $this->requests);
    self::assertSame(0, $this->writes);

    $this->http->append(new Response(200, [], '{"items":[]}'));
    $command->pull(NULL, ['uid' => NULL, 'image' => NULL]);
    self::assertCount(1, $this->requests);
    self::assertSame(0, $this->writes);

    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $command->pull(200, ['uid' => NULL, 'image' => NULL, 'refresh' => TRUE]);
    self::assertCount(2, $this->requests);
    self::assertSame(0, $this->writes);

    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '5'])));
    $this->export(5);
    $command->pull(200, ['uid' => NULL, 'image' => NULL, 'refresh' => TRUE]);
    self::assertSame(1, $this->writes);
    self::assertSame(5, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
  }

  /**
   * Drush restores the selected Drupal account after an import failure.
   */
  public function testDrushRestoresSelectedAccountOnFailure(): void {
    require_once dirname(__DIR__, 3) . '/src/Commands/ScribeCommands.php';
    $account = $this->createMock(UserInterface::class);
    $account->method('isActive')->willReturn(TRUE);
    $users = $this->createMock(EntityStorageInterface::class);
    $users->method('load')->with(1)->willReturn($account);
    $entities = $this->createMock(EntityTypeManagerInterface::class);
    $entities->method('getStorage')->with('user')->willReturn($users);
    $switcher = $this->createMock(AccountSwitcherInterface::class);
    $switcher->expects(self::once())->method('switchTo')->with($account);
    $switcher->expects(self::once())->method('switchBack');
    $command = new ScribeCommands($this->integration, $entities, $switcher);
    try {
      $command->pull(200, ['uid' => '1', 'image' => NULL]);
      self::fail('Expected the Scribe lookup to fail.');
    }
    catch (\OutOfBoundsException $e) {
      self::assertStringContainsString('Mock queue is empty', $e->getMessage());
    }
  }

  /**
   * A correlated image can be edited even before its first ingest completes.
   */
  public function testEditorTargetForIncompleteNodeMapping(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'ingest_complete' => 0,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(200);
    self::assertSame(['item_id' => 'item-1', 'item_image_id' => '7'], $this->integration->editorForNode($node));
  }

  /**
   * The edit tab follows node update access and the current mapping.
   */
  public function testEditorTabAccess(): void {
    require_once dirname(__DIR__, 3) . '/src/Controller/EditorController.php';
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $settings = new RuntimeSettings(new Settings([
      'islandora_scribe' => [
        'base_url' => 'https://scribe.example',
        'workspace_id' => 42,
        'webhook_secret' => str_repeat('w', 32),
        'correlation_secret' => str_repeat('c', 32),
        'api_key' => 'test-read-key',
      ],
    ]));
    $controller = new EditorController($this->integration, $settings);
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(200);
    $node->method('access')->willReturn(AccessResult::allowed());
    self::assertTrue($controller->access($node)->isAllowed());
    self::assertStringContainsString('itemImageId=7', $controller->open($node)->getTargetUrl());
    $unmapped = $this->createMock(NodeInterface::class);
    $unmapped->method('id')->willReturn(201);
    $unmapped->method('access')->willReturn(AccessResult::allowed());
    self::assertFalse($controller->access($unmapped)->isAllowed());
    $routes = Yaml::parseFile(dirname(__DIR__, 3) . '/islandora_scribe.routing.yml');
    self::assertSame($routes['islandora_scribe.editor']['requirements']['_custom_access'], $routes['islandora_scribe.pull']['requirements']['_custom_access']);
  }

  /**
   * Web recovery must not bypass access to an existing derivative.
   */
  public function testWebPullRequiresDerivativeUpdateAccess(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(200);
    $node->method('access')->willReturn(TRUE);
    self::assertFalse($this->integration->canPullNode($node));
  }

  /**
   * A requested image must belong to the matching Scribe item.
   */
  public function testPullNodeSelectsImageWithinMatchingItem(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'media_bundle' => 'file',
      'item_id' => '',
      'item_image_id' => NULL,
      'ingest_complete' => 0,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode([
      'items' => [
      ['id' => 'item-1', 'externalReferenceId' => 'source-uuid'],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode([
      'item' => [
        'id' => 'item-1',
        'externalReferenceId' => 'source-uuid',
        'images' => [['id' => '6'], ['id' => '7']],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $this->export(4);
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    self::assertSame(4, $this->integration->pullNode(200, 7));
    self::assertSame(7, (int) $this->integration->mapping($this->mapping['operation_id'])['item_image_id']);
  }

  /**
   * A node pull heals a missing correlation and initial derivative.
   */
  public function testPullNodeRecoversIncompleteMapping(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'media_bundle' => 'file',
      'item_id' => '',
      'item_image_id' => NULL,
      'ingest_complete' => 0,
      'derivative_media_id' => NULL,
      'derivative_file_id' => 0,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode([
      'items' => [
      ['id' => 'item-1', 'externalReferenceId' => 'source-uuid'],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode([
      'item' => [
        'id' => 'item-1',
        'externalReferenceId' => 'source-uuid',
        'images' => [['id' => '7']],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $this->export(4);
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    self::assertSame(4, $this->integration->pullNode(200));
    $mapping = $this->integration->mapping($this->mapping['operation_id']);
    self::assertSame('item-1', $mapping['item_id']);
    self::assertSame(7, (int) $mapping['item_image_id']);
    self::assertSame(1, (int) $mapping['ingest_complete']);
    self::assertSame(4, (int) $mapping['last_revision']);
    self::assertSame(1, $this->writes);
    self::assertSame(1, $this->mediaSaves);
    self::assertCount(5, $this->requests);
  }

  /**
   * Creates a missing mapping and derivative for a node.
   */
  public function testPullNodeCreatesMissingMapping(): void {
    $this->container->get('database')->delete('islandora_scribe_mapping')->execute();
    $this->targetExists = FALSE;
    $this->http->append(new Response(200, [], json_encode([
      'items' => [
      ['id' => 'item-1', 'externalReferenceId' => 'source-uuid'],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode([
      'item' => [
        'id' => 'item-1',
        'externalReferenceId' => 'source-uuid',
        'images' => [['id' => '7']],
      ],
    ])));
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    $this->export(4);
    $this->http->append(new Response(200, [], json_encode(['itemImageId' => '7', 'revision' => '4'])));
    self::assertSame(4, $this->integration->pullNode(200));
    $mapping = $this->container->get('database')->select('islandora_scribe_mapping', 'm')->fields('m')->execute()->fetchAssoc();
    self::assertSame(200, (int) $mapping['node_id']);
    self::assertSame(7, (int) $mapping['item_image_id']);
    self::assertSame(1, (int) $mapping['ingest_complete']);
  }

  /**
   * A missing Scribe item does not leave a pending Drupal mapping.
   */
  public function testPullNodeMissingItemLeavesNoMapping(): void {
    $database = $this->container->get('database');
    $database->delete('islandora_scribe_mapping')->execute();
    $this->http->append(new Response(200, [], json_encode(['items' => []])));
    try {
      $this->integration->pullNode(200);
      self::fail('Expected missing item error.');
    }
    catch (\RuntimeException $e) {
      self::assertStringContainsString('Expected exactly one Scribe item', $e->getMessage());
    }
    self::assertSame(0, (int) $database->select('islandora_scribe_mapping')->countQuery()->execute()->fetchField());
  }

  /**
   * Refuses to guess when multiple Scribe items match the source.
   */
  public function testPullNodeRejectsAmbiguousMatches(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'media_bundle' => 'file',
      'item_id' => '',
      'item_image_id' => NULL,
      'ingest_complete' => 0,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $this->http->append(new Response(200, [], json_encode([
      'items' => [
      ['id' => 'item-1', 'externalReferenceId' => 'source-uuid'],
      ['id' => 'item-2', 'externalReferenceId' => 'source-uuid'],
      ],
    ])));
    $this->expectExceptionMessage('Expected exactly one Scribe item');
    $this->integration->pullNode(200);
  }

  /**
   * A single-image completion is eligible for immediate import.
   */
  public function testSingleImageCompletion(): void {
    $event = $this->event('single-completed', 2);
    $event['type'] = 'dev.scribe.transcription.completed';
    $event['data']['revision'] = 2;
    unset($event['data']['publishedRevision']);
    $queueId = $this->integration->accept($event);
    $this->export(2);
    $this->integration->applyNow($event['id'], $queueId);
    self::assertSame(2, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
  }

  /**
   * Tests read key validation.
   */
  public function testReadKeyValidation(): void {
    foreach ([NULL, '', "key\r\nInjected: header", ' key ', str_repeat('x', 4097)] as $key) {
      $settings = new RuntimeSettings(new Settings([
        'islandora_scribe' => [
          'base_url' => 'https://scribe.example',
          'workspace_id' => 42,
          'webhook_secret' => str_repeat('w', 32),
          'correlation_secret' => str_repeat('c', 32),
          'api_key' => $key,
        ],
      ]));
      try {
        $settings->get();
        self::fail('Invalid read key accepted');
      }
      catch (\RuntimeException $e) {
        self::assertSame('Configure a protected Scribe API key.', $e->getMessage());
      }
    }
  }

  /**
   * Tests signatures.
   */
  public function testSignatures(): void {
    $body = json_encode($this->event('one', 1));
    $secret = str_repeat('w', 32);
    $signature = 'v1=' . hash_hmac('sha256', '1000.' . $body, $secret);
    self::assertSame($this->event('one', 1), SignedEvent::decode($body, '1000', $signature, $secret, 1000));
    foreach ([
      [$body . ' ', '1000', $signature, 1000],
      [$body, '1000', $signature, 1301],
      [$body, '1000', 'v2=bad', 1000],
      [str_repeat('x', 65537), '1000', $signature, 1000],
    ] as [$bytes, $timestamp, $sig, $now]) {
      try {
        SignedEvent::decode($bytes, $timestamp, $sig, $secret, $now);
        self::fail('Invalid signature accepted');
      }
      catch (\InvalidArgumentException $e) {
      }
    }
  }

  /**
   * Tests replay ordering and replacement.
   */
  public function testReplayOrderingAndReplacement(): void {
    $this->integration->accept($this->event('new', 3));
    $this->integration->accept($this->event('new', 3));
    self::assertSame(1, (int) $this->container->get('queue')->get('islandora_scribe_publication', TRUE)->numberOfItems());
    $this->export(3);
    $this->integration->apply('new');
    $this->integration->apply('new');
    $this->integration->accept($this->event('old', 2));
    $this->integration->apply('old');
    self::assertSame(1, $this->writes);
    self::assertCount(1, $this->requests);
    $request = $this->requests[0]['request'];
    self::assertSame('test-read-key', $request->getHeaderLine('X-Scribe-API-Key'));
    self::assertSame('42', $request->getHeaderLine('X-Scribe-Workspace-ID'));
    self::assertFalse($request->hasHeader('Authorization'));
    self::assertStringNotContainsString('test-read-key', (string) $request->getUri());
    self::assertSame(1, $this->mediaSaves);
    self::assertSame(21, $this->mediaFileId);
    $mapping = $this->integration->mapping($this->mapping['operation_id']);
    self::assertSame(3, (int) $mapping['last_revision']);
    self::assertSame(21, (int) $mapping['derivative_file_id']);
  }

  /**
   * Tests cross resource rejection.
   */
  public function testCrossResourceRejection(): void {
    foreach (['workspaceId' => 43, 'itemId' => 'other', 'externalReferenceId' => 'other'] as $key => $value) {
      $event = $this->event('invalid', 1);
      $event['data'][$key] = $value;
      try {
        $this->integration->accept($event);
        self::fail('Cross-resource event accepted');
      }
      catch (\InvalidArgumentException $e) {
      }
    }
    self::assertSame(0, (int) $this->container->get('database')->select('islandora_scribe_event')->countQuery()->execute()->fetchField());
  }

  /**
   * Tests context selection is immutable.
   */
  public function testContextSelectionIsImmutable(): void {
    $source = $this->createMock(MediaInterface::class);
    $source->method('id')->willReturn(100);
    $source->method('uuid')->willReturn('source-context-uuid');
    $mapping = $this->integration->reserve($source, 'public://context-55.hocr', 3, 'file', 4, 55);
    self::assertSame(55, (int) $this->integration->mapping($mapping['operation_id'])['context_id']);
    $replay = $this->integration->reserve($source, 'public://context-55.hocr', 3, 'file', 4, 55);
    self::assertSame($mapping['operation_id'], $replay['operation_id']);
    $this->integration->correlate([
      'operationId' => $mapping['operation_id'],
      'externalReferenceId' => 'source-context-uuid',
      'workspaceId' => 42,
      'itemId' => 'context-item',
      'itemImageId' => 99,
      'contextId' => '55',
    ]);
    try {
      $this->integration->correlate([
        'operationId' => $mapping['operation_id'],
        'externalReferenceId' => 'source-context-uuid',
        'workspaceId' => 42,
        'itemId' => 'context-item',
        'itemImageId' => 99,
        'contextId' => '56',
      ]);
      self::fail('Changed callback context accepted');
    }
    catch (\InvalidArgumentException $e) {
    }
    $this->expectException(\RuntimeException::class);
    $this->integration->reserve($source, 'public://context-55.hocr', 3, 'file', 4, 56);
  }

  /**
   * Tests idempotent single-page reprocessing and revision fencing.
   */
  public function testSingleReprocessingReusesMappingAndFencesRevision(): void {
    $db = $this->container->get('database');
    $db->update('islandora_scribe_mapping')->fields([
      'node_id' => 200,
      'term_id' => 5,
      'media_bundle' => 'file',
      'source_file_id' => 20,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $source = $this->createMock(MediaInterface::class);
    $source->method('id')->willReturn(1);
    $first = $this->integration->reserveSingle($source, 'public://test.hocr', 200, 'file', 5, 55);
    $again = $this->integration->reserveSingle($source, 'public://test.hocr', 200, 'file', 5, 55);
    self::assertTrue($first['reprocess']);
    self::assertSame($first['operation_id'], $again['operation_id']);
    self::assertNotSame($this->mapping['operation_id'], $first['operation_id']);
    try {
      $this->integration->reserveSingle($source, 'public://test.hocr', 200, 'file', 5, 56);
      self::fail('A conflicting reprocess was accepted');
    }
    catch (\RuntimeException $e) {
    }
    $request = [
      'operationId' => $first['operation_id'],
      'externalReferenceId' => 'source-uuid',
      'workspaceId' => 42,
      'nodeId' => 200,
      'contextId' => 55,
      'phase' => 'plan',
    ];
    self::assertSame('item-1', $this->integration->reprocessCallback($request)['itemId']);
    $request['phase'] = 'prepare';
    $request['revision'] = 3;
    $request['resolvedContextId'] = 55;
    self::assertSame(3, $this->integration->reprocessCallback($request)['expectedRevision']);
    $request['revision'] = 4;
    self::assertSame(3, $this->integration->reprocessCallback($request)['expectedRevision']);
    $request['phase'] = 'finish';
    $request['noop'] = TRUE;
    self::assertTrue($this->integration->reprocessCallback($request)['complete']);
    self::assertSame('item-1', $this->integration->mapping($this->mapping['operation_id'])['item_id']);
  }

  /**
   * Tests new context replaces same derivative and fences old events.
   */
  public function testNewContextReplacesSameDerivativeAndFencesOldEvents(): void {
    $this->container->get('database')->delete('islandora_scribe_mapping')->condition('operation_id', $this->mapping['operation_id'])->execute();
    $source = $this->createMock(MediaInterface::class);
    $source->method('id')->willReturn(100);
    $source->method('uuid')->willReturn('source-context-uuid');
    $node = $this->createMock(NodeInterface::class);
    $node->method('id')->willReturn(3);
    $type = $this->createMock(MediaTypeInterface::class);
    $type->method('id')->willReturn('file');
    $term = $this->createMock(TermInterface::class);
    $term->method('id')->willReturn(4);
    $uri = 'public://single-hocr.hocr';
    $old = $this->integration->reserve($source, $uri, 3, 'file', 4, 11);
    $this->integration->correlate([
      'operationId' => $old['operation_id'],
      'externalReferenceId' => 'source-context-uuid',
      'workspaceId' => 42,
      'itemId' => 'old-item',
      'itemImageId' => 99,
      'contextId' => 11,
    ]);
    $stream = fopen('php://temp', 'w+b');
    fwrite($stream, '<html>published</html>');
    rewind($stream);
    $this->integration->initialDerivative($old['operation_id'], $node, $type, $term, $stream, $uri);
    rewind($stream);
    $this->integration->initialDerivative($old['operation_id'], $node, $type, $term, $stream, $uri);
    self::assertSame(1, $this->writes);
    $event = $this->event('superseded', 1);
    $event['data']['itemId'] = 'old-item';
    $event['data']['itemImageId'] = 99;
    $event['data']['externalReferenceId'] = 'source-context-uuid';
    $this->integration->accept($event);
    $new = $this->integration->reserve($source, $uri, 3, 'file', 4, 10);
    self::assertNotSame($old['operation_id'], $new['operation_id']);
    $this->integration->apply('superseded');
    self::assertSame(1, $this->writes);
    $this->integration->correlate([
      'operationId' => $new['operation_id'],
      'externalReferenceId' => 'source-context-uuid',
      'workspaceId' => 42,
      'itemId' => 'new-item',
      'itemImageId' => 100,
      'contextId' => 10,
    ]);
    rewind($stream);
    $this->integration->initialDerivative($new['operation_id'], $node, $type, $term, $stream, $uri);
    fclose($stream);
    self::assertSame(2, $this->writes);
    self::assertSame(10, (int) $this->integration->mapping($new['operation_id'])['derivative_media_id']);
    self::assertSame(2, $this->mediaSaves);
    $this->integration->accept($event);
    self::assertSame(2, $this->writes);
  }

  /**
   * Tests conflicting replay is rejected.
   */
  public function testConflictingReplayIsRejected(): void {
    $this->integration->accept($this->event('same-id', 1));
    $this->expectException(\InvalidArgumentException::class);
    $this->integration->accept($this->event('same-id', 2));
  }

  /**
   * Tests export failure retries.
   */
  public function testExportFailureRetries(): void {
    $this->integration->accept($this->event('export-retry', 5));
    $this->http->append(new Response(503, [], '{"code":"unavailable"}'));
    try {
      $this->integration->apply('export-retry');
      self::fail('Failed export acknowledged');
    }
    catch (\RuntimeException $e) {
    }
    self::assertSame(0, $this->writes);
    self::assertSame(0, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
    $this->export(5);
    $this->integration->apply('export-retry');
    self::assertSame(5, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
  }

  /**
   * Tests storage failure retries.
   */
  public function testStorageFailureRetries(): void {
    $this->integration->accept($this->event('retry', 4));
    $this->export(4);
    $this->failStorage = TRUE;
    try {
      $this->integration->apply('retry');
      self::fail('Storage failure acknowledged');
    }
    catch (\RuntimeException $e) {
    }
    self::assertSame(0, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
    $this->failStorage = FALSE;
    $this->export(4);
    $this->integration->apply('retry');
    self::assertSame(4, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
  }

  /**
   * Tests book completion uses committed revision and ordering.
   */
  public function testBookCompletionUsesCommittedRevisionAndOrdering(): void {
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'book_node_id' => 123,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $event = $this->event('book-completed', 3);
    $event['type'] = 'dev.scribe.transcription.completed';
    $event['data']['revision'] = 3;
    unset($event['data']['publishedRevision']);
    $this->export(3);
    $this->integration->accept($event);
    $this->integration->apply('book-completed');
    self::assertSame(3, (int) $this->integration->mapping($this->mapping['operation_id'])['last_revision']);
    self::assertSame(3, SignedEvent::publication($event, $this->mapping));
  }

  /**
   * Tests unmapped completion and publication are acknowledged.
   */
  public function testUnmappedCompletionAndPublicationAreAcknowledged(): void {
    foreach (['dev.scribe.transcription.completed', 'dev.scribe.annotations.published'] as $type) {
      $event = $this->event('unrelated-' . $type, 1);
      $event['type'] = $type;
      $event['data']['itemImageId'] = 999999;
      $this->integration->accept($event);
    }
    self::assertSame(0, (int) $this->container->get('database')->select('islandora_scribe_event')->countQuery()->execute()->fetchField());
  }

  /**
   * Tests first book completion creates hocr media with one write.
   */
  public function testFirstBookCompletionCreatesHocrMediaWithOneWrite(): void {
    $this->targetExists = FALSE;
    $this->container->get('database')->update('islandora_scribe_mapping')->fields([
      'book_node_id' => 100,
      'node_id' => 200,
      'media_bundle' => 'file',
      'term_id' => 5,
      'derivative_media_id' => NULL,
      'derivative_file_id' => 0,
    ])->condition('operation_id', $this->mapping['operation_id'])->execute();
    $event = $this->event('first-book-completion', 3);
    $event['type'] = 'dev.scribe.transcription.completed';
    $event['data']['revision'] = 3;
    unset($event['data']['publishedRevision']);
    $this->export(3);
    $this->integration->accept($event);
    $this->integration->apply($event['id']);
    $mapping = $this->integration->mapping($this->mapping['operation_id']);
    self::assertSame(1, $this->writes);
    self::assertSame(10, (int) $mapping['derivative_media_id']);
    self::assertSame(21, (int) $mapping['derivative_file_id']);
    self::assertSame(3, (int) $mapping['last_revision']);
    $this->integration->apply($event['id']);
    self::assertSame(1, $this->writes);
  }

}
