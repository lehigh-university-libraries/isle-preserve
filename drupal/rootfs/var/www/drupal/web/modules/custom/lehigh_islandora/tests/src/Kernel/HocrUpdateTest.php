<?php

namespace Drupal\Tests\lehigh_islandora\Kernel;

use Drupal\Core\Action\ActionInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Plugin\DataType\EntityAdapter;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountSwitcher;
use Drupal\file\FileInterface;
use Drupal\islandora\MediaSource\MediaSourceService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\lehigh_islandora\Plugin\QueueWorker\IslandoraEventsCron;
use Drupal\media\MediaInterface;
use Drupal\node\NodeInterface;
use Drupal\search_api\Datasource\DatasourceInterface;
use Drupal\search_api\IndexInterface;
use Drupal\taxonomy\TermInterface;
use Drupal\user\UserInterface;

/**
 * Tests search tracking and parent PDF scheduling for hOCR updates.
 *
 * @group lehigh_islandora
 */
final class HocrUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/lehigh_islandora.module';
    require_once dirname(__DIR__, 3) . '/src/Plugin/QueueWorker/IslandoraEventsCron.php';
    $queue = $this->container->get('queue')->get(IslandoraEventsCron::QUEUENAME, TRUE);
    $this->container->get('database')->schema()->createTable('queue', $queue->schemaDefinition());
    $this->container->get('database')->schema()->createTable('node', [
      'fields' => ['nid' => ['type' => 'int', 'not null' => TRUE]],
      'primary key' => ['nid'],
    ]);
    $this->container->get('database')->insert('node')->fields(['nid' => 99])->execute();
  }

  /**
   * Builds a reference field containing the supplied entities.
   */
  private function references(array $entities): EntityReferenceFieldItemListInterface {
    $field = $this->createMock(EntityReferenceFieldItemListInterface::class);
    $field->method('referencedEntities')->willReturn($entities);
    return $field;
  }

  /**
   * Builds a media-use or model term.
   */
  private function term(string $uri): TermInterface {
    $field = $this->getMockBuilder(FieldItemList::class)->disableOriginalConstructor()->onlyMethods(['__get'])->getMock();
    $field->method('__get')->with('uri')->willReturn($uri);
    $term = $this->createMock(TermInterface::class);
    $term->method('hasField')->with('field_external_uri')->willReturn(TRUE);
    $term->method('get')->with('field_external_uri')->willReturn($field);
    return $term;
  }

  /**
   * Tests pending deduplication and updates during an active job.
   */
  public function testChangedHocrQueuesOneParentAndLeasedWorkGetsSuccessor(): void {
    $parent = $this->createMock(NodeInterface::class);
    $parent->method('id')->willReturn('99');
    $page = $this->createMock(NodeInterface::class);
    $page->method('hasField')->willReturnMap([['field_model', TRUE], ['field_member_of', TRUE]]);
    $page->method('get')->willReturnMap([
      ['field_model', $this->references([$this->term('http://id.loc.gov/ontologies/bibframe/part')])],
      ['field_member_of', $this->references([$parent])],
    ]);
    $media = $this->createMock(MediaInterface::class);
    $media->method('hasField')->willReturn(TRUE);
    $media->method('get')->willReturnMap([
      ['field_media_use', $this->references([$this->term('https://discoverygarden.ca/use#hocr')])],
      ['field_media_of', $this->references([$page])],
    ]);
    $original = $this->createMock(MediaInterface::class);
    $new = $this->createMock(FileInterface::class);
    $new->method('id')->willReturn('21');
    $old = $this->createMock(FileInterface::class);
    $old->method('id')->willReturn('20');
    $source = $this->createMock(MediaSourceService::class);
    $source->method('getSourceFile')->willReturnMap([[$media, $new], [$original, $old]]);
    $this->container->set('islandora.media_source_service', $source);
    $queue = $this->container->get('queue')->get(IslandoraEventsCron::QUEUENAME, TRUE);

    lehigh_islandora_queue_hocr_pdf($media, $original);
    lehigh_islandora_queue_hocr_pdf($media, $original);
    self::assertSame(1, (int) $queue->numberOfItems());
    $claimed = $queue->claimItem();
    self::assertSame(['action' => 'paged_content_created_aggregated_pdf', 'entity_type' => 'node', 'entity_id' => '99'], $claimed->data);
    lehigh_islandora_queue_hocr_pdf($media, $original);
    lehigh_islandora_queue_hocr_pdf($media, $original);
    self::assertSame(2, (int) $queue->numberOfItems());

    $source = $this->createMock(MediaSourceService::class);
    $source->method('getSourceFile')->willReturn($new);
    $this->container->set('islandora.media_source_service', $source);
    lehigh_islandora_queue_hocr_pdf($media, $original);
    self::assertSame(2, (int) $queue->numberOfItems());
  }

  /**
   * The delayed worker emits the configured action for the parent node.
   */
  public function testQueuedPdfActionRuns(): void {
    $node = $this->createMock(NodeInterface::class);
    $node->method('getOwnerId')->willReturn('1');
    $account = $this->createMock(UserInterface::class);
    $account->method('id')->willReturn('1');
    $account->method('getDisplayName')->willReturn('Owner');
    $account->method('getRoles')->willReturn(['authenticated']);
    $action = $this->createMock(ActionInterface::class);
    $action->expects(self::once())->method('execute')->with([$node]);
    $nodes = $this->createMock(EntityStorageInterface::class);
    $nodes->method('load')->with('99')->willReturn($node);
    $users = $this->createMock(EntityStorageInterface::class);
    $users->method('load')->with('1')->willReturn($account);
    $actions = $this->createMock(EntityStorageInterface::class);
    $actions->method('load')->with('paged_content_created_aggregated_pdf')->willReturn($action);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([
      ['node', $nodes],
      ['user', $users],
      ['action', $actions],
    ]);
    $switcher = $this->createMock(AccountSwitcher::class);
    $switcher->expects(self::once())->method('switchTo');
    $switcher->expects(self::once())->method('switchBack');
    $worker = new IslandoraEventsCron([], 'lehigh_islandora_events', [], $this->container->get('database'), $this->createMock(LoggerChannelInterface::class), $manager, $switcher);
    $worker->processItem([
      'entity_type' => 'node',
      'entity_id' => '99',
      'action' => 'paged_content_created_aggregated_pdf',
    ]);
  }

  /**
   * Tests tracking for both the hOCR and discovery indexes.
   */
  public function testPageAndParentAreTrackedInBothIndexes(): void {
    $language = $this->createMock(LanguageInterface::class);
    $language->method('getId')->willReturn('en');
    $page = $this->createMock(NodeInterface::class);
    $parent = $this->createMock(NodeInterface::class);
    $page->method('hasField')->with('field_member_of')->willReturn(TRUE);
    $page->method('get')->with('field_member_of')->willReturn($this->references([$parent]));
    $pageData = $this->createMock(EntityAdapter::class);
    $parentData = $this->createMock(EntityAdapter::class);
    foreach ([[$page, $pageData], [$parent, $parentData]] as [$node, $data]) {
      $node->method('getTranslationLanguages')->willReturn(['en' => $language]);
      $node->method('getTranslation')->with('en')->willReturn($node);
      $node->method('getTypedData')->willReturn($data);
    }
    $datasource = $this->createMock(DatasourceInterface::class);
    $datasource->method('getItemId')->willReturnMap([[$pageData, '10:en'], [$parentData, '99:en']]);
    $indexes = [];
    foreach (['default_solr_index', 'hocr'] as $id) {
      $index = $this->createMock(IndexInterface::class);
      $index->method('status')->willReturn(TRUE);
      $index->method('hasValidTracker')->willReturn(TRUE);
      $index->method('isValidDatasource')->with('entity:node')->willReturn(TRUE);
      $index->method('getDatasource')->with('entity:node')->willReturn($datasource);
      $index->expects(self::once())->method('trackItemsUpdated')->with('entity:node', ['10:en', '99:en']);
      $indexes[$id] = $index;
    }
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnMap([
      ['default_solr_index', $indexes['default_solr_index']],
      ['hocr', $indexes['hocr']],
    ]);
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->with('search_api_index')->willReturn($storage);
    $this->container->set('entity_type.manager', $manager);
    lehigh_islandora_track_hocr_nodes($page);
  }

}
