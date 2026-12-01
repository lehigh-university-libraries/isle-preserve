<?php

declare(strict_types=1);

namespace Drupal\Tests\lehigh_islandora\Unit;

use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection as DatabaseConnection;
use Drupal\Core\Database\Log;
use Drupal\Core\Database\Event\StatementEvent;
use Drupal\Core\Database\Event\StatementExecutionEndEvent;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\lehigh_islandora\Commands\SourceBrowserCache;
use Drupal\lehigh_islandora\JournalBrowser\BrowserAccess;
use Drupal\lehigh_islandora\JournalBrowser\JournalBrowserRepository;
use Drupal\node\NodeInterface;
use Drupal\node\NodeStorageInterface;
use Drupal\sqlite\Driver\Database\sqlite\Connection;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\EventDispatcher\EventDispatcher;

/**
 * Exercises durable cache SQL and index merging without a deployed site.
 */
#[Group('lehigh_islandora')]
final class SourceBrowserCacheTest extends UnitTestCase {

  /**
   * Isolated database.
   */
  private DatabaseConnection $database;

  /**
   * Production repository using the test database.
   */
  private JournalBrowserRepository $repository;

  /**
   * Response dependency collector.
   */
  private BrowserAccess $access;

  /**
   * Cache tags invalidated during the test.
   */
  private array $invalidated = [];

  /**
   * Creates an isolated SQLite database using the production cache schema.
   */
  protected function setUp(): void {
    parent::setUp();
    $options = [
      'database' => ':memory:',
      'prefix' => '',
      'driver' => 'sqlite',
      'namespace' => 'Drupal\\sqlite\\Driver\\Database\\sqlite',
    ];
    $this->database = new Connection(Connection::open($options), $options);
    $this->database->setKey('default');
    $this->database->setTarget('default');
    require_once dirname(__DIR__, 3) . '/lehigh_islandora.install';
    $this->database->schema()->createTable(JournalBrowserRepository::CACHE_TABLE, _lehigh_islandora_source_browser_cache_schema());
    $container = new ContainerBuilder();
    $invalidator = $this->createMock(CacheTagsInvalidatorInterface::class);
    $invalidator->method('invalidateTags')->willReturnCallback(function (array $tags): void {
      $this->invalidated = array_merge($this->invalidated, $tags);
    });
    $container->set('cache_tags.invalidator', $invalidator);
    \Drupal::setContainer($container);
    $this->access = new BrowserAccess();
    $this->repository = (new \ReflectionClass(JournalBrowserRepository::class))->newInstanceWithoutConstructor();
    foreach (['database' => $this->database, 'access' => $this->access] as $property => $value) {
      (new \ReflectionProperty($this->repository, $property))->setValue($this->repository, $value);
    }
  }

  /**
   * Calls cache internals while retaining their actual SQL implementation.
   */
  private function call(string $method, mixed ...$arguments): mixed {
    return (new \ReflectionMethod($this->repository, $method))->invoke($this->repository, ...$arguments);
  }

  /**
   * A stale writer cannot undo either source or global invalidation.
   */
  public function testInvalidationDuringBuild(): void {
    foreach ([[1], NULL] as $sources) {
      $this->repository->invalidate();
      $result = $this->call('cached', 'issues:1', 1, function (array $generation) use ($sources): array {
        $this->repository->invalidate($sources);
        // Letter rows must also retain the generation from before the build.
        $this->call('store', 'index:1:A', 1, ['old letter'], $generation);
        return ['old issues'];
      });
      $this->assertSame(['old issues'], $result);
      $this->assertSame(['new issues'], $this->call('cached', 'issues:1', 1, static fn() => ['new issues']));
      $this->assertSame(['new letter'], $this->call('cached', 'index:1:A', 1, static fn() => ['new letter']));
    }
  }

  /**
   * Warm rows reuse data, retain response tags, and isolate source clears.
   */
  public function testWarmHitsAndTargetedInvalidation(): void {
    $builds = 0;
    $build = static function () use (&$builds): array {
      return [++$builds];
    };
    $this->assertSame([1], $this->call('cached', 'issues:1', 1, $build));
    $this->access->reset();
    $this->assertSame([1], $this->call('cached', 'issues:1', 1, $build));
    $this->assertContains('lehigh_source_browser:1', $this->access->getCacheability()->getCacheTags());
    $this->assertContains('lehigh_source_index_entry_list', $this->access->getCacheability()->getCacheTags());
    $this->assertSame([2], $this->call('cached', 'issues:2', 2, $build));
    $this->repository->invalidate([1]);
    $this->assertSame([2], $this->call('cached', 'issues:2', 2, $build));
    $this->assertSame([3], $this->call('cached', 'issues:1', 1, $build));
    $this->assertSame(['lehigh_source_browser:1'], $this->invalidated);
  }

  /**
   * Duplicate labels preserve distinct pages and every contributing term ID.
   */
  public function testMergedIndex(): void {
    $this->createIndexTables();
    $this->seed('node_field_data', [
      ['nid' => 10, 'title' => 'Volume', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 101, 'title' => 'First page', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 102, 'title' => 'Second page', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 103, 'title' => 'Unpublished page', 'status' => 0, 'default_langcode' => 1, 'langcode' => 'en'],
    ]);
    $this->seed('node__field_member_of', [
      ['entity_id' => 10, 'field_member_of_target_id' => 1, 'deleted' => 0],
      ['entity_id' => 101, 'field_member_of_target_id' => 10, 'deleted' => 0],
      ['entity_id' => 102, 'field_member_of_target_id' => 10, 'deleted' => 0],
      ['entity_id' => 103, 'field_member_of_target_id' => 10, 'deleted' => 0],
    ]);
    $this->seed('node__field_subject', [
      ['entity_id' => 101, 'field_subject_target_id' => 2, 'deleted' => 0],
      ['entity_id' => 102, 'field_subject_target_id' => 1, 'deleted' => 0],
      ['entity_id' => 103, 'field_subject_target_id' => 3, 'deleted' => 0],
    ]);
    $this->seed('node__field_part_detail', [
      ['entity_id' => 101, 'field_part_detail_type' => 'page', 'field_part_detail_number' => '1', 'deleted' => 0],
      ['entity_id' => 102, 'field_part_detail_type' => 'page', 'field_part_detail_number' => '1', 'deleted' => 0],
    ]);
    $this->seed('taxonomy_term_field_data', [
      ['tid' => 1, 'name' => "O'Brien", 'status' => 1, 'default_langcode' => 1],
      ['tid' => 2, 'name' => 'O’Brien.', 'status' => 1, 'default_langcode' => 1],
      ['tid' => 3, 'name' => 'Private subject', 'status' => 1, 'default_langcode' => 1],
    ]);
    $this->seed('lehigh_source_index_entry', [
      ['source' => 1, 'issue' => 10, 'page' => 101, 'subject' => 1, 'volume' => 4, 'start_page' => 1, 'end_page' => 3],
    ]);
    $this->call('cached', 'issues:1', 1, static fn() => [10 => ['label' => 'Volume']]);
    $source = $this->createMock(NodeInterface::class);
    $source->method('id')->willReturn(1);
    $this->assertSame(['O'], $this->repository->getSubjectIndexLetters($source));
    $entry = $this->repository->getSubjectIndexEntries($source, 'O')[0];
    $this->assertSame([1, 2], $entry['tids']);
    $this->assertSame('vol. 4', $entry['groups'][0]['label']);
    $this->assertSame(['1', '1–3'], array_column($entry['groups'][0]['hits'], 'label'));
    $this->assertSame([102, 101], array_column($entry['groups'][0]['hits'], 'nid'));
    // Two pages with exactly the same label still have separate links.
    $this->database->update('lehigh_source_index_entry')->fields(['end_page' => 1])->execute();
    $index = $this->call('buildSubjectIndex', $source);
    $this->assertCount(2, $index['O'][0]['groups'][0]['hits']);
  }

  /**
   * Warming seeds ordered IDs and subsequent requests only read cache rows.
   */
  public function testItemOrderingAndWarmQueries(): void {
    $this->createIndexTables();
    $this->seed('node_field_data', [
      ['nid' => 10, 'title' => 'Volume', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 101, 'title' => 'First page', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 102, 'title' => 'Second page', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
      ['nid' => 103, 'title' => 'Entry', 'status' => 1, 'default_langcode' => 1, 'langcode' => 'en'],
    ]);
    $this->seed('node__field_member_of', [
      ['entity_id' => 10, 'field_member_of_target_id' => 1, 'deleted' => 0],
      ['entity_id' => 101, 'field_member_of_target_id' => 10, 'deleted' => 0],
      ['entity_id' => 102, 'field_member_of_target_id' => 10, 'deleted' => 0],
      ['entity_id' => 103, 'field_member_of_target_id' => 10, 'deleted' => 0],
    ]);
    $this->seed('taxonomy_term_field_data', [
      ['tid' => 20, 'name' => 'Page', 'status' => 1, 'default_langcode' => 1],
    ]);
    $this->seed('node__field_model', [
      ['entity_id' => 101, 'field_model_target_id' => 20],
      ['entity_id' => 102, 'field_model_target_id' => 20],
    ]);
    $this->seed('node__field_weight', [
      ['entity_id' => 101, 'field_weight_value' => 2, 'langcode' => 'en', 'deleted' => 0],
      ['entity_id' => 102, 'field_weight_value' => 1, 'langcode' => 'en', 'deleted' => 0],
    ]);
    $this->seed('node__field_part_detail', [
      [
        'entity_id' => 101,
        'field_part_detail_type' => 'page',
        'field_part_detail_number' => '1',
        'langcode' => 'en',
        'delta' => 0,
        'deleted' => 0,
      ],
      [
        'entity_id' => 102,
        'field_part_detail_type' => 'page',
        'field_part_detail_number' => '2',
        'langcode' => 'en',
        'delta' => 0,
        'deleted' => 0,
      ],
    ]);
    $this->call('cached', 'issues:1', 1, static fn() => [10 => ['label' => 'Volume']]);
    $source = $this->createMock(NodeInterface::class);
    $source->method('id')->willReturn(1);
    $cold = $this->repository->warmCache($source);
    $this->assertSame(1, $cold['issues']);
    $this->assertSame(0, $cold['subjects']);
    $labels = $this->repository->getIssuePageSummaries(10);
    $this->assertSame([102, 101], array_keys($labels));
    $this->assertSame('Second page', $labels[102]['title']);
    $this->assertSame('2', $labels[102]['page_label']);
    $this->assertGreaterThan(0, $cold['bytes']);
    $log = $this->logQueries();
    $this->assertSame(['pages' => [102, 101], 'entries' => [103]], $this->repository->getIssueItemIds(10));
    $warm = $this->repository->warmCache($source);
    $this->assertSame($cold['bytes'], $warm['bytes']);
    $queries = $log->get('warm');
    $this->assertCount(6, $queries);
    foreach ($queries as $query) {
      $this->assertStringContainsString('lehigh_source_browser_cache', $query['query']);
      $this->assertStringNotContainsString('node_field_data', $query['query']);
      $this->assertStringNotContainsString('node__', $query['query']);
    }
  }

  /**
   * Large volumes load one batch and recheck access on every loaded node.
   */
  public function testBoundedPageLoading(): void {
    $ids = range(1, 100);
    $nodes = [];
    foreach (range(51, 75) as $id) {
      $node = $this->createMock(NodeInterface::class);
      $node->method('id')->willReturn($id);
      $node->method('label')->willReturn('Page ' . $id);
      $node->method('isPublished')->willReturn($id !== 53);
      $node->method('access')->willReturn(AccessResult::allowed());
      $node->method('getCacheContexts')->willReturn([]);
      $node->method('getCacheTags')->willReturn(['node:' . $id]);
      $node->method('getCacheMaxAge')->willReturn(-1);
      $nodes[$id] = $node;
    }
    $storage = $this->createMock(NodeStorageInterface::class);
    $storage->expects($this->once())->method('loadMultiple')->with(range(51, 75))->willReturn($nodes);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('node')->willReturn($storage);
    (new \ReflectionProperty($this->repository, 'entityTypeManager'))->setValue($this->repository, $manager);
    $pages = $this->repository->loadPageBatch($ids, 52);
    $this->assertCount(24, $pages);
    $this->assertSame(array_values(array_diff(range(51, 75), [53])), array_keys($pages));
  }

  /**
   * A Gunn-sized subject catalog needs just two cache reads for one letter.
   */
  public function testLargeIndexWarmReads(): void {
    $this->createIndexTables();
    $this->seed('node_field_data', [
      ['nid' => 10, 'title' => 'Volume', 'status' => 1, 'default_langcode' => 1],
      ['nid' => 101, 'title' => 'Page', 'status' => 1, 'default_langcode' => 1],
    ]);
    $this->seed('node__field_member_of', [
      ['entity_id' => 10, 'field_member_of_target_id' => 1, 'deleted' => 0],
      ['entity_id' => 101, 'field_member_of_target_id' => 10, 'deleted' => 0],
    ]);
    $terms = $this->database->insert('taxonomy_term_field_data')
      ->fields(['tid', 'name', 'status', 'default_langcode']);
    $subjects = $this->database->insert('node__field_subject')
      ->fields(['entity_id', 'field_subject_target_id', 'deleted']);
    for ($tid = 1; $tid <= 4700; $tid++) {
      $terms->values([$tid, sprintf('Subject %04d', $tid), 1, 1]);
      $subjects->values([101, $tid, 0]);
    }
    $terms->execute();
    $subjects->execute();
    $this->call('cached', 'issues:1', 1, static fn() => [10 => ['label' => 'Volume']]);
    $source = $this->createMock(NodeInterface::class);
    $source->method('id')->willReturn(1);
    $this->assertSame(['S'], $this->repository->getSubjectIndexLetters($source));
    $log = $this->logQueries();
    $entries = $this->repository->getSubjectIndexEntries($source, 'S');
    $this->assertCount(4700, $entries);
    $this->assertCount(2, $log->get('warm'));
    foreach ($log->get('warm') as $query) {
      $this->assertStringContainsString('lehigh_source_browser_cache', $query['query']);
      $this->assertStringNotContainsString('taxonomy_term_field_data', $query['query']);
    }
  }

  /**
   * Changing a curated entry's source invalidates its old and new responses.
   */
  public function testMovingCuratedEntry(): void {
    require_once dirname(__DIR__, 3) . '/lehigh_islandora.module';
    \Drupal::getContainer()->set('lehigh_islandora.journal_browser.repository', $this->repository);
    $original = $this->createMock(NodeInterface::class);
    $updated = $this->createMock(NodeInterface::class);
    foreach ([1 => $original, 2 => $updated] as $source_id => $entity) {
      $field = $this->getMockBuilder(FieldItemList::class)->disableOriginalConstructor()
        ->onlyMethods(['__get'])->getMock();
      $field->method('__get')->with('target_id')->willReturn($source_id);
      $entity->method('get')->with('source')->willReturn($field);
      $this->call('cached', 'issues:' . $source_id, $source_id, static fn() => ['old']);
    }
    $updated->method('getOriginal')->willReturn($original);
    lehigh_islandora_lehigh_source_index_entry_update($updated);
    $this->assertEqualsCanonicalizing(['lehigh_source_browser:1', 'lehigh_source_browser:2'], $this->invalidated);
    foreach ([1, 2] as $source_id) {
      $this->assertSame(['new'], $this->call('cached', 'issues:' . $source_id, $source_id, static fn() => ['new']));
    }
  }

  /**
   * Drush discovers both commands with optional source and rebuild arguments.
   */
  public function testCommandDefinitions(): void {
    $commands = new SourceBrowserCache($this->repository, $this->createMock(EntityTypeManagerInterface::class));
    $factory = new AnnotatedCommandFactory();
    $factory->setIncludeAllPublicMethods(FALSE);
    $definitions = [];
    foreach ($factory->createCommandsFromClass($commands) as $command) {
      $definitions[$command->getName()] = $command->getDefinition();
    }
    $this->assertArrayHasKey('source-browser:cache-warm', $definitions);
    $this->assertArrayHasKey('source-browser:cache-clear', $definitions);
    $this->assertFalse($definitions['source-browser:cache-warm']->getArgument('source')->isRequired());
    $this->assertFalse($definitions['source-browser:cache-clear']->getArgument('source')->isRequired());
    $this->assertTrue($definitions['source-browser:cache-warm']->hasOption('rebuild'));
  }

  /**
   * Starts logging actual SQL executed by the isolated connection.
   */
  private function logQueries(): Log {
    $log = new Log();
    $dispatcher = new EventDispatcher();
    $dispatcher->addListener(StatementExecutionEndEvent::class, [$log, 'logFromEvent']);
    \Drupal::getContainer()->set('event_dispatcher', $dispatcher);
    $this->database->enableEvents(StatementEvent::all());
    $log->start('warm');
    return $log;
  }

  /**
   * SQL fixtures need only the columns read by the subject index.
   */
  private function createIndexTables(): void {
    foreach ([
      'node_field_data' => 'nid INTEGER, title TEXT, status INTEGER, default_langcode INTEGER, langcode TEXT',
      'node__field_member_of' => 'entity_id INTEGER, field_member_of_target_id INTEGER, deleted INTEGER',
      'node__field_subject' => 'entity_id INTEGER, field_subject_target_id INTEGER, deleted INTEGER',
      'node__field_part_detail' => 'entity_id INTEGER, field_part_detail_type TEXT, field_part_detail_number TEXT, field_part_detail_title TEXT, langcode TEXT, delta INTEGER, deleted INTEGER',
      'node__field_model' => 'entity_id INTEGER, field_model_target_id INTEGER',
      'node__field_weight' => 'entity_id INTEGER, field_weight_value REAL, langcode TEXT, deleted INTEGER',
      'taxonomy_term_field_data' => 'tid INTEGER, name TEXT, status INTEGER, default_langcode INTEGER',
      'lehigh_source_index_entry' => 'source INTEGER, issue INTEGER, page INTEGER, subject INTEGER, volume INTEGER, start_page INTEGER, end_page INTEGER',
    ] as $table => $columns) {
      $this->database->query('CREATE TABLE {' . $table . '} (' . $columns . ')');
    }
  }

  /**
   * Inserts small, explicit database fixtures.
   */
  private function seed(string $table, array $rows): void {
    foreach ($rows as $row) {
      $this->database->insert($table)->fields($row)->execute();
    }
  }

}
