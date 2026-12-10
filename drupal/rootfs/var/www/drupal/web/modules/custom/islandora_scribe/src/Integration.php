<?php

namespace Drupal\islandora_scribe;

use Drupal\Core\File\FileExists;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\file\FileInterface;
use Drupal\Core\Queue\DatabaseQueue;
use Drupal\islandora\IslandoraUtils;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileRepositoryInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\islandora\MediaSource\MediaSourceService;
use Drupal\media\MediaInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

/**
 * Coordinates Scribe ingestion and publication updates.
 */
final class Integration {

  public function __construct(
    private Connection $database,
    private QueueFactory $queues,
    private LockBackendInterface $lock,
    private EntityTypeManagerInterface $entities,
    private MediaSourceService $mediaSource,
    private ClientInterface $http,
    private RuntimeSettings $settings,
    private FileRepositoryInterface $files,
    private FileSystemInterface $fileSystem,
    private LoggerInterface $logger,
    private IslandoraUtils $utils,
  ) {}

  /**
   * Loads the mapping for an operation.
   */
  public function mapping(string $operation): array|false {
    return $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('operation_id', $operation)->execute()->fetchAssoc();
  }

  /**
   * Returns bounded catalog signals for Scribe's per-page context rules.
   */
  public function catalogMetadata(NodeInterface $node): array {
    $metadata = ['external_identifier' => (string) $node->id(), 'title' => (string) $node->label()];
    $fields = [
      'field_genre' => 'catalog.genre',
      'field_model' => 'catalog.model',
      'field_resource_type' => 'catalog.resource_type',
    ];
    foreach ($fields as $field => $key) {
      if (!$node->hasField($field)) {
        continue;
      }
      $uris = [];
      $references = $node->get($field);
      if (!$references instanceof EntityReferenceFieldItemListInterface) {
        continue;
      }
      foreach ($references->referencedEntities() as $term) {
        if ($term->hasField('field_external_uri') && !$term->get('field_external_uri')->isEmpty()) {
          $uri = (string) $term->get('field_external_uri')->uri;
          if ($uri !== '' && strlen($uri) <= 1000) {
            $uris[$uri] = $uri;
          }
        }
        if ($term->hasField('field_authority_link')) {
          foreach ($term->get('field_authority_link')->getValue() as $link) {
            $uri = (string) ($link['uri'] ?? '');
            if ($uri !== '' && strlen($uri) <= 1000) {
              $uris[$uri] = $uri;
            }
          }
        }
      }
      if ($uris) {
        $value = '';
        foreach ($uris as $uri) {
          $candidate = $value === '' ? $uri : $value . ' ' . $uri;
          if (strlen($candidate) > 2000) {
            break;
          }
          $value = $candidate;
        }
        $metadata[$key] = $value;
      }
    }
    if ($node->hasField('field_language') && $node->get('field_language') instanceof EntityReferenceFieldItemListInterface) {
      $languages = [];
      foreach ($node->get('field_language')->referencedEntities() as $term) {
        if (!$term->hasField('field_authority_link')) {
          continue;
        }
        foreach ($term->get('field_authority_link')->getValue() as $link) {
          if (($link['source'] ?? '') !== 'iso639-2') {
            continue;
          }
          $uri = (string) ($link['uri'] ?? '');
          if (preg_match('~(?:^|/)([a-z]{3})/?$~D', strtolower($uri), $matches)) {
            $languages[$matches[1]] = TRUE;
          }
        }
      }
      if ($languages) {
        $metadata['catalog.language'] = count($languages) === 1 ? array_key_first($languages) : 'mixed';
      }
    }
    return $metadata;
  }

  /**
   * Loads the mapping for a derivative media entity.
   */
  public function forMedia(int $id): array|false {
    return $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('derivative_media_id', $id)->execute()->fetchAssoc();
  }

  /**
   * Lists mapped images the current user may update for a page or book.
   */
  public function pullOptionsForNode(NodeInterface $node): array {
    $query = $this->database->select('islandora_scribe_mapping', 'm')
      ->fields('m', ['item_image_id', 'node_id', 'derivative_media_id'])
      ->condition('workspace_id', $this->settings->get()['workspace_id'])
      ->condition('ingest_complete', 1)
      ->isNotNull('item_image_id')
      ->condition('item_id', '', '<>')
      ->orderBy('node_id')
      ->range(0, 1000);
    $or = $query->orConditionGroup()->condition('node_id', $node->id())->condition('book_node_id', $node->id());
    $query->condition($or);
    $options = [];
    foreach ($query->execute() as $row) {
      $page = $this->entities->getStorage('node')->load($row->node_id);
      $media = $row->derivative_media_id ? $this->entities->getStorage('media')->load($row->derivative_media_id) : NULL;
      if (!$page || !$page->access('update') || ($row->derivative_media_id && (!$media || !$media->access('update')))) {
        continue;
      }
      $options[(int) $row->item_image_id] = $page->label() . ' (Scribe image ' . $row->item_image_id . ')';
    }
    return $options;
  }

  /**
   * Finds an editor target for a node or its mapped pages.
   */
  public function editorForNode(NodeInterface $node): array|false {
    $settings = $this->settings->get();
    $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m', ['item_id', 'item_image_id'])
      ->condition('workspace_id', $settings['workspace_id'])->condition('node_id', $node->id())
      ->condition('term_id', $term->id())->condition('item_id', '', '<>')
      ->isNotNull('item_image_id')->execute()->fetchAssoc();
    if ($mapping && (int) $mapping['item_image_id'] > 0) {
      return $mapping;
    }
    $options = $this->pullOptionsForNode($node);
    if ($options) {
      $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m', ['item_id', 'item_image_id'])
        ->condition('workspace_id', $settings['workspace_id'])->condition('item_image_id', array_key_first($options))->execute()->fetchAssoc();
      if ($mapping && $mapping['item_id']) {
        return $mapping;
      }
    }
    return FALSE;
  }

  /**
   * Checks access to every existing hOCR derivative before a web pull.
   */
  public function canPullNode(NodeInterface $node): bool {
    if (!$node->access('update')) {
      return FALSE;
    }
    $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
    $storage = $this->entities->getStorage('media');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition(IslandoraUtils::MEDIA_OF_FIELD, $node->id())
      ->condition(IslandoraUtils::MEDIA_USAGE_FIELD, $term->id())
      ->range(0, 2)->execute();
    if (count($ids) > 1) {
      return FALSE;
    }
    foreach ($ids as $id) {
      $media = $storage->load($id);
      if (!$media || !$media->access('update')) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Reserve the destination before emitting a derivative request.
   */
  public function reserve(MediaInterface $source, string $uri, int $nodeId, string $bundle, int $termId, int $contextId = 0): array {
    if ($contextId < 0) {
      throw new \InvalidArgumentException('Invalid Scribe processing context ID.');
    }
    $settings = $this->settings->get();
    $file = $this->mediaSource->getSourceFile($source);
    $transaction = $this->database->startTransaction();
    try {
      $existing = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
        ->condition('node_id', $nodeId)->condition('term_id', $termId)->forUpdate()->execute()->fetchAssoc();
      if ($existing && !$existing['ingest_complete']) {
        if ((int) $existing['source_media_id'] !== (int) $source->id() || (int) $existing['source_file_id'] !== (int) $file->id() || (int) $existing['workspace_id'] !== $settings['workspace_id'] || $existing['media_bundle'] !== $bundle || (int) $existing['context_id'] !== $contextId || $existing['file_uri'] !== $uri) {
          throw new \RuntimeException('A different Scribe ingest is pending for this derivative.');
        }
        return $existing;
      }
      $record = [
        'operation_id' => bin2hex(random_bytes(16)),
        'source_media_id' => (int) $source->id(),
        'node_id' => $nodeId,
        'book_node_id' => 0,
        'media_bundle' => $bundle,
        'term_id' => $termId,
        'context_id' => $contextId,
        'source_file_id' => (int) $file->id(),
        'workspace_id' => $settings['workspace_id'],
        'external_reference_id' => $source->uuid(),
        'file_uri' => $uri,
        'uri_hash' => hash('sha256', $uri),
        'item_id' => '',
        'item_image_id' => NULL,
        'last_revision' => 0,
        'ingest_complete' => 0,
      ];
      if ($existing) {
        // Supersede the tuple; late events retain the old operation ID.
        $this->database->update('islandora_scribe_mapping')->fields($record)
          ->condition('operation_id', $existing['operation_id'])->execute();
      }
      else {
        $this->database->insert('islandora_scribe_mapping')->fields($record)->execute();
      }
      return $record;
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
    }
  }

  /**
   * Reserve an initial ingest or a retry-safe reprocess of its existing item.
   */
  public function reserveSingle(MediaInterface $source, string $uri, int $nodeId, string $bundle, int $termId, int $contextId): array {
    $key = 'islandora_scribe:single:' . $nodeId . ':' . $termId;
    if (!$this->lock->acquire($key, 120)) {
      throw new \RuntimeException('Scribe reservation busy.');
    }
    try {
      return $this->reserveSingleLocked($source, $uri, $nodeId, $bundle, $termId, $contextId);
    }
    finally {
      $this->lock->release($key);
    }
  }

  /**
   * Reserves reprocessing while the source mapping is locked.
   */
  private function reserveSingleLocked(MediaInterface $source, string $uri, int $nodeId, string $bundle, int $termId, int $contextId): array {
    $existing = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
      ->condition('node_id', $nodeId)->condition('term_id', $termId)->execute()->fetchAssoc();
    if (!$existing || !$existing['ingest_complete']) {
      return $this->reserve($source, $uri, $nodeId, $bundle, $termId, $contextId) + ['reprocess' => FALSE];
    }
    $transaction = $this->database->startTransaction();
    try {
      $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
        ->condition('operation_id', $existing['operation_id'])->forUpdate()->execute()->fetchAssoc();
      $file = $this->mediaSource->getSourceFile($source);
      if (!$mapping || !$mapping['ingest_complete'] || !$mapping['item_id'] || !$mapping['item_image_id'] ||
          (int) $mapping['workspace_id'] !== $this->settings->get()['workspace_id'] ||
          (int) $mapping['source_media_id'] !== (int) $source->id() || (int) $mapping['source_file_id'] !== (int) $file->id() ||
          $mapping['media_bundle'] !== $bundle) {
        throw new \RuntimeException('Existing Scribe mapping does not match the source.');
      }
      $pending = $this->database->select('islandora_scribe_reprocess', 'r')->fields('r')
        ->condition('mapping_operation_id', $mapping['operation_id'])->forUpdate()->execute()->fetchAssoc();
      if ($pending && !$pending['complete']) {
        if ((int) $pending['context_id'] !== $contextId) {
          throw new \RuntimeException('A different Scribe reprocess is pending for this image.');
        }
      }
      else {
        $pending = [
          'operation_id' => bin2hex(random_bytes(16)),
          'context_id' => $contextId,
          'resolved_context_id' => 0,
          'expected_revision' => 0,
          'complete' => 0,
        ];
        $this->database->merge('islandora_scribe_reprocess')->keys(['mapping_operation_id' => $mapping['operation_id']])->fields($pending)->execute();
      }
      return $pending + [
        'reprocess' => TRUE,
        'external_reference_id' => $mapping['external_reference_id'],
        'file_uri' => $mapping['file_uri'],
      ];
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
    }
  }

  /**
   * Plans, fences, and completes a single-image reprocess from the worker.
   */
  public function reprocessCallback(array $data): array {
    $operation = $data['operationId'] ?? '';
    if (!is_string($operation) || !preg_match('/^[a-f0-9]{32}$/D', $operation)) {
      throw new \InvalidArgumentException('Invalid operation.');
    }
    $key = 'islandora_scribe:reprocess:' . $operation;
    if (!$this->lock->acquire($key, 180)) {
      throw new \RuntimeException('Reprocess busy.');
    }
    try {
      $row = $this->database->select('islandora_scribe_reprocess', 'r')->fields('r')
        ->condition('operation_id', $operation)->execute()->fetchAssoc();
      $mapping = $row ? $this->mapping($row['mapping_operation_id']) : FALSE;
      if (!$mapping || (string) ($data['workspaceId'] ?? '') !== (string) $mapping['workspace_id'] ||
          ($data['externalReferenceId'] ?? '') !== $mapping['external_reference_id'] ||
          (string) ($data['contextId'] ?? '') !== (string) $row['context_id'] ||
          (string) ($data['nodeId'] ?? '') !== (string) $mapping['node_id']) {
        throw new \InvalidArgumentException('Invalid correlation tuple.');
      }
      $phase = $data['phase'] ?? '';
      if ($phase === 'prepare' && !$row['complete']) {
        $revision = $data['revision'] ?? 0;
        $context = $data['resolvedContextId'] ?? 0;
        if (!is_int($revision) || $revision < 1 || !is_int($context) || $context < 0 ||
            ((int) $row['context_id'] > 0 && (int) $row['context_id'] !== $context)) {
          throw new \InvalidArgumentException('Invalid reprocess revision or context.');
        }
        if (!(int) $row['expected_revision']) {
          $this->database->update('islandora_scribe_reprocess')->fields([
            'expected_revision' => $revision,
            'resolved_context_id' => $context,
          ])->condition('operation_id', $operation)->condition('expected_revision', 0)->execute();
          $row['expected_revision'] = $revision;
          $row['resolved_context_id'] = $context;
        }
      }
      elseif ($phase === 'finish' && !$row['complete']) {
        $noop = $data['noop'] ?? NULL;
        if (!is_bool($noop) || (!$noop && !(int) $row['expected_revision'])) {
          throw new \InvalidArgumentException('Invalid reprocess completion.');
        }
        if (!$noop) {
          $this->pull((int) $mapping['item_image_id']);
        }
        $this->database->update('islandora_scribe_reprocess')->fields(['complete' => 1])->condition('operation_id', $operation)->execute();
        $row['complete'] = 1;
      }
      elseif (!in_array($phase, ['plan', 'prepare', 'finish'], TRUE)) {
        throw new \InvalidArgumentException('Invalid reprocess phase.');
      }
      return [
        'itemId' => $mapping['item_id'],
        'itemImageId' => (int) $mapping['item_image_id'],
        'expectedRevision' => (int) $row['expected_revision'],
        'resolvedContextId' => (int) $row['resolved_context_id'],
        'complete' => (bool) $row['complete'],
      ];
    }
    finally {
      $this->lock->release($key);
    }
  }

  /**
   * Called only by the separately signed Scyllaridae callback.
   */
  public function correlate(array $data): void {
    $operation = $data['operationId'] ?? '';
    if (!is_string($operation) || !preg_match('/^[a-f0-9]{32}$/D', $operation)) {
      throw new \InvalidArgumentException('Invalid operation.');
    }
    $key = 'islandora_scribe:' . $operation;
    if (!$this->lock->acquire($key, 120)) {
      throw new \RuntimeException('Operation busy.');
    }
    $transaction = NULL;
    try {
      $transaction = $this->database->startTransaction();
      $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('operation_id', $operation)->forUpdate()->execute()->fetchAssoc();
      if (!$mapping || (string) ($data['workspaceId'] ?? '') !== (string) $mapping['workspace_id'] || ($data['externalReferenceId'] ?? '') !== $mapping['external_reference_id'] || (string) ($data['contextId'] ?? 0) !== (string) $mapping['context_id'] || !is_string($data['itemId'] ?? NULL) || !$data['itemId'] || strlen($data['itemId']) > 255 || !is_int($data['itemImageId'] ?? NULL) || $data['itemImageId'] < 1) {
        throw new \InvalidArgumentException('Invalid correlation tuple.');
      }
      if ($mapping['item_id'] && ($mapping['item_id'] !== $data['itemId'] || (int) $mapping['item_image_id'] !== $data['itemImageId'])) {
        throw new \InvalidArgumentException('Operation already associated.');
      }
      $other = $this->database->select('islandora_scribe_mapping', 'm')->fields('m', [
        'operation_id',
      ])->condition('workspace_id', $mapping['workspace_id'])->condition('item_image_id', $data['itemImageId'])->condition('operation_id', $operation, '<>')->execute()->fetchField();
      if ($other) {
        throw new \InvalidArgumentException('Resource already associated.');
      }
      $this->database->update('islandora_scribe_mapping')->fields([
        'item_id' => $data['itemId'],
        'item_image_id' => $data['itemImageId'],
      ])->condition('operation_id', $operation)->execute();
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
      $this->lock->release($key);
    }
  }

  /**
   * Bind the reserved file destination on media creation/update.
   */
  public function bind(MediaInterface $media): void {
    $file = $this->mediaSource->getSourceFile($media);
    if (!$file) {
      return;
    }
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('file_uri', $file->getFileUri())->execute()->fetchAssoc();
    if (!$mapping || !$mapping['item_id']) {
      return;
    }
    if ($mapping['derivative_media_id'] && (int) $mapping['derivative_media_id'] !== (int) $media->id()) {
      throw new \RuntimeException('Scribe destination belongs to another derivative.');
    }
    if ($media->bundle() !== $mapping['media_bundle'] || !$media->hasField(IslandoraUtils::MEDIA_OF_FIELD) || (int) $media->get(IslandoraUtils::MEDIA_OF_FIELD)->target_id !== (int) $mapping['node_id'] || !$media->hasField(IslandoraUtils::MEDIA_USAGE_FIELD)) {
      throw new \RuntimeException('Scribe derivative entity association mismatch.');
    }
    $terms = array_column($media->get(IslandoraUtils::MEDIA_USAGE_FIELD)->getValue(), 'target_id');
    if (!in_array((string) $mapping['term_id'], array_map('strval', $terms), TRUE)) {
      throw new \RuntimeException('Scribe derivative media-use mismatch.');
    }
    if ((int) $mapping['source_media_id'] === (int) $media->id()) {
      throw new \RuntimeException('Scribe source cannot be its derivative.');
    }
    $this->database->update('islandora_scribe_mapping')->fields([
      'derivative_media_id' => (int) $media->id(),
      'derivative_file_id' => (int) $file->id(),
    ])->condition('operation_id', $mapping['operation_id'])->execute();
  }

  /**
   * Serialize initial delivery with later publication writes.
   */
  public function initialDerivative(string $operation, $node, $mediaType, $term, $stream, string $uri, int $revision = 0): void {
    $key = 'islandora_scribe:' . $operation;
    if (!$this->lock->acquire($key, 180)) {
      throw new \RuntimeException('Derivative busy.');
    }
    $transaction = NULL;
    try {
      $transaction = $this->database->startTransaction();
      $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
        ->condition('operation_id', $operation)->forUpdate()->execute()->fetchAssoc();
      if (!$mapping) {
        $reservation = $this->database->select('islandora_scribe_reprocess', 'r')->fields('r')
          ->condition('operation_id', $operation)->forUpdate()->execute()->fetchAssoc();
        $mapping = $reservation ? $this->mapping($reservation['mapping_operation_id']) : FALSE;
        if (!$reservation || !$reservation['complete'] || !$mapping ||
            (int) $mapping['node_id'] !== (int) $node->id() || $mapping['media_bundle'] !== $mediaType->id() ||
            (int) $mapping['term_id'] !== (int) $term->id() || $mapping['file_uri'] !== $uri) {
          throw new \InvalidArgumentException('Derivative operation mismatch.');
        }
        return;
      }
      if (!$mapping || !$mapping['item_id'] || (int) $mapping['node_id'] !== (int) $node->id() || $mapping['media_bundle'] !== $mediaType->id() || (int) $mapping['term_id'] !== (int) $term->id() || $mapping['file_uri'] !== $uri) {
        throw new \InvalidArgumentException('Derivative operation mismatch.');
      }
      if ($mapping['ingest_complete']) {
        return;
      }
      [$media, $file] = $this->writeHocrTarget($mapping, $node, $mediaType, $term, $stream, $uri);
      $this->database->update('islandora_scribe_mapping')->fields([
        'derivative_media_id' => (int) $media->id(),
        'derivative_file_id' => (int) $file->id(),
        'ingest_complete' => 1,
        'last_revision' => $revision,
      ])->condition('operation_id', $operation)->execute();
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
      $this->lock->release($key);
    }
  }

  /**
   * Queues a verified publication event for its mapped derivative.
   */
  public function accept(array $event): ?int {
    // The controller verifies signatures first. Only publication events update
    // derivatives; acknowledge unrelated events so Scribe does not retry them.
    if (!in_array($event['type'] ?? '', [
      'dev.scribe.annotations.published',
      'dev.scribe.transcription.completed',
    ], TRUE)) {
      return NULL;
    }
    $data = $event['data'] ?? [];
    if (!is_array($data) || !is_int($data['workspaceId'] ?? NULL) || $data['workspaceId'] !== $this->settings->get()['workspace_id'] || !is_int($data['itemImageId'] ?? NULL)) {
      throw new \InvalidArgumentException('Invalid workspace or image.');
    }
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('workspace_id', $data['workspaceId'])->condition('item_image_id', $data['itemImageId'])->execute()->fetchAssoc();
    if (!$mapping) {
      return NULL;
    }
    if ((!$mapping['derivative_media_id'] && empty($mapping['book_node_id'])) || !$mapping['ingest_complete']) {
      throw new \InvalidArgumentException('Unknown derivative.');
    }
    $revision = SignedEvent::publication($event, $mapping);
    $key = 'islandora_scribe:event:' . hash('sha256', $event['id']);
    if (!$this->lock->acquire($key, 30)) {
      throw new \RuntimeException('Delivery busy.');
    }
    try {
      $transaction = $this->database->startTransaction();
      try {
        $existing = $this->database->select('islandora_scribe_event', 'e')->fields('e')->condition('event_id', $event['id'])->execute()->fetchAssoc();
        if ($existing) {
          if ($existing['operation_id'] !== $mapping['operation_id'] || (int) $existing['revision'] !== $revision) {
            throw new \InvalidArgumentException('Event ID conflict.');
          }
          $queued = $this->database->select('queue', 'q')->fields('q', ['item_id'])
            ->condition('name', 'islandora_scribe_publication')
            ->condition('data', serialize(['event_id' => $event['id']]))
            ->execute()->fetchField();
          return $queued ? (int) $queued : 0;
        }
        $this->database->insert('islandora_scribe_event')->fields([
          'event_id' => $event['id'],
          'operation_id' => $mapping['operation_id'],
          'revision' => $revision,
        ])->execute();
        // Use the database queue so event and queue item commit together.
        $queue = $this->queues->get('islandora_scribe_publication', TRUE);
        if (!$queue instanceof DatabaseQueue || !($queueId = $queue->createItem(['event_id' => $event['id']]))) {
          throw new \RuntimeException('Scribe requires the durable database queue.');
        }
        return (int) $queueId;
      }
      catch (\Throwable $e) {
        $transaction->rollBack();
        throw $e;
      }
      finally {
        unset($transaction);
      }
    }
    finally {
      $this->lock->release($key);
    }
  }

  /**
   * Applies an accepted event immediately, retaining its queue item on failure.
   */
  public function applyNow(string $eventId, int $queueId): void {
    $this->apply($eventId);
    if ($queueId > 0) {
      $this->queues->get('islandora_scribe_publication', TRUE)->deleteItem((object) ['item_id' => $queueId]);
    }
  }

  /**
   * Checks whether a node already has a successfully imported revision.
   */
  public function hasPulledRevision(int $nodeId, ?int $imageId = NULL): bool {
    $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
    $query = $this->database->select('islandora_scribe_mapping', 'm')
      ->fields('m', ['node_id'])
      ->condition('workspace_id', $this->settings->get()['workspace_id'])
      ->condition('node_id', $nodeId)
      ->condition('term_id', $term->id())
      ->condition('ingest_complete', 1)
      ->condition('derivative_media_id', 0, '>')
      ->condition('derivative_file_id', 0, '>')
      ->condition('last_revision', 0, '>');
    if ($imageId !== NULL) {
      $query->condition('item_image_id', $imageId);
    }
    return (bool) $query->range(0, 1)->execute()->fetchField();
  }

  /**
   * Finds mapped nodes and nodes whose source media occurs in Scribe.
   *
   * @return int[]
   *   Unique Drupal node IDs.
   */
  public function pullCandidateNodeIds(): array {
    $settings = $this->settings->get();
    $rows = $this->database->select('islandora_scribe_mapping', 'm')->fields('m', ['node_id'])
      ->condition('workspace_id', $settings['workspace_id'])->condition('node_id', 0, '>')->execute()->fetchCol();
    $ids = array_fill_keys(array_map('intval', $rows), TRUE);
    $storage = $this->entities->getStorage('media');
    $token = '';
    $seenTokens = [];
    do {
      $list = $this->itemRequest('ListItems', ['pageSize' => 100, 'pageToken' => $token]);
      foreach ($list['items'] ?? [] as $item) {
        $reference = $item['externalReferenceId'] ?? '';
        if (!is_string($reference) || $reference === '') {
          continue;
        }
        foreach ($storage->loadByProperties(['uuid' => $reference]) as $media) {
          if ($media->hasField(IslandoraUtils::MEDIA_OF_FIELD)) {
            foreach ($media->get(IslandoraUtils::MEDIA_OF_FIELD)->getValue() as $value) {
              if ((int) ($value['target_id'] ?? 0) > 0) {
                $ids[(int) $value['target_id']] = TRUE;
              }
            }
          }
        }
      }
      $token = $list['nextPageToken'] ?? '';
      if (!is_string($token) || ($token !== '' && isset($seenTokens[$token]))) {
        throw new \RuntimeException('Scribe returned an invalid item-list continuation.');
      }
      $seenTokens[$token] = TRUE;
    } while ($token !== '');
    $result = array_keys($ids);
    sort($result, SORT_NUMERIC);
    return $result;
  }

  /**
   * Finds pull targets for a node or for the pages of a paged object.
   */
  public function pullTargets(int $nodeId): array {
    $book = $this->entities->getStorage('node')->load($nodeId);
    if (!$book) {
      throw new \RuntimeException('Drupal node not found.');
    }
    if (!$this->isPagedContent($book)) {
      return ['paged' => FALSE, 'targets' => [['node_id' => $nodeId]]];
    }
    $children = $this->entities->getStorage('node')->getQuery()->accessCheck(FALSE)
      ->condition(IslandoraUtils::MEMBER_OF_FIELD, $nodeId)->execute();
    $children = array_fill_keys(array_map('intval', array_values($children)), TRUE);
    if (!$children) {
      return ['paged' => TRUE, 'targets' => []];
    }
    $targets = [];
    $errors = [];
    foreach ($this->pullCandidateNodeIds() as $candidate) {
      if (isset($children[$candidate])) {
        $targets[$candidate] = ['node_id' => $candidate];
      }
    }
    $ids = [];
    $token = '';
    $seen = [];
    do {
      $list = $this->itemRequest('ListItems', [
        'query' => $book->uuid(),
        'pageSize' => 100,
        'pageToken' => $token,
      ]);
      foreach ($list['items'] ?? [] as $item) {
        if (($item['externalReferenceId'] ?? '') === $book->uuid() && !empty($item['id'])) {
          $ids[] = $item['id'];
        }
      }
      $token = $list['nextPageToken'] ?? '';
      if (!is_string($token) || ($token !== '' && isset($seen[$token]))) {
        throw new \RuntimeException('Scribe returned an invalid item-list continuation.');
      }
      $seen[$token] = TRUE;
    } while ($token !== '');
    if (count($ids) > 1) {
      throw new \RuntimeException('Multiple Scribe items match this paged object.');
    }
    if ($ids) {
      $response = $this->itemRequest('GetItem', ['itemId' => $ids[0]]);
      $item = $response['item'] ?? [];
      $manifest = $item['sourceUrl'] ?? '';
      $parts = is_string($manifest) ? parse_url($manifest) : FALSE;
      if (($item['id'] ?? '') !== $ids[0] || ($item['externalReferenceId'] ?? '') !== $book->uuid() || !$parts || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || ($parts['path'] ?? '') !== '/node/' . $nodeId . '/book-manifest' || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
        throw new \RuntimeException('The Scribe paged item does not match this object manifest.');
      }
      $revisions = [];
      foreach ($response['annotationRevisions'] ?? [] as $entry) {
        if (preg_match('/^[1-9][0-9]*$/D', (string) ($entry['itemImageId'] ?? '')) && preg_match('/^[1-9][0-9]*$/D', (string) ($entry['revision'] ?? ''))) {
          $revisions[(string) $entry['itemImageId']] = TRUE;
        }
      }
      $seenPages = [];
      foreach ($item['images'] ?? [] as $image) {
        $imageId = (string) ($image['id'] ?? '');
        if (!isset($revisions[$imageId])) {
          continue;
        }
        if ((string) (int) $imageId !== $imageId || !is_string($image['canvasUri'] ?? NULL)) {
          $errors[] = 'Scribe returned an invalid page image.';
          continue;
        }
        try {
          $source = $this->sourceForCanvas($book, $manifest, $image['canvasUri']);
        }
        catch (\InvalidArgumentException $e) {
          $errors[] = $e->getMessage();
          continue;
        }
        $pageId = (int) $source->get(IslandoraUtils::MEDIA_OF_FIELD)->target_id;
        if (!isset($children[$pageId])) {
          $errors[] = 'Scribe returned an unrelated page.';
          continue;
        }
        if (isset($seenPages[$pageId])) {
          unset($targets[$pageId]);
          $errors[] = 'Scribe returned a duplicate page: ' . $pageId . '.';
          continue;
        }
        $seenPages[$pageId] = TRUE;
        $targets[$pageId] = [
          'node_id' => $pageId,
          'book_id' => $nodeId,
          'manifest' => $manifest,
          'canvas' => $image['canvasUri'],
          'item_id' => $ids[0],
          'image_id' => (int) $imageId,
        ];
      }
    }
    ksort($targets, SORT_NUMERIC);
    return ['paged' => TRUE, 'targets' => array_values($targets), 'errors' => $errors];
  }

  /**
   * Binds a validated book Canvas to its page before importing the revision.
   */
  public function pullTarget(array $target): int {
    if (empty($target['book_id'])) {
      return $this->pullNode((int) $target['node_id']);
    }
    $book = $this->entities->getStorage('node')->load($target['book_id']);
    if (!$book || !$this->isPagedContent($book)) {
      throw new \RuntimeException('Paged object no longer exists.');
    }
    $source = $this->sourceForCanvas($book, $target['manifest'], $target['canvas']);
    $pageId = (int) $source->get(IslandoraUtils::MEDIA_OF_FIELD)->target_id;
    if ($pageId !== (int) $target['node_id']) {
      throw new \RuntimeException('Page source changed; retry.');
    }
    $settings = $this->settings->get();
    $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
      ->condition('node_id', $pageId)->condition('term_id', $term->id())->execute()->fetchAssoc();
    if ($mapping && $mapping['item_id']) {
      if ((int) $mapping['workspace_id'] !== $settings['workspace_id'] || (int) $mapping['source_media_id'] !== (int) $source->id() || $mapping['item_id'] !== $target['item_id'] || (int) $mapping['item_image_id'] !== $target['image_id'] || $mapping['external_reference_id'] !== $book->uuid() || (!empty($mapping['book_node_id']) && (int) $mapping['book_node_id'] !== (int) $target['book_id'])) {
        throw new \RuntimeException('The page already has a different Scribe mapping.');
      }
      return $this->pullNode($pageId);
    }
    if ($mapping && ($mapping['ingest_complete'] || (!empty($mapping['item_image_id']) && (int) $mapping['item_image_id'] !== $target['image_id']) || (!empty($mapping['book_node_id']) && (int) $mapping['book_node_id'] !== (int) $target['book_id']))) {
      throw new \RuntimeException('The page has an inconsistent Scribe mapping; resolve it before retrying.');
    }
    $uri = $mapping ? $mapping['file_uri'] : 'private://derivatives/hocr/' . $pageId . '/' . $pageId . '-scribe.hocr';
    $mapping = $this->reserve($source, $uri, $pageId, $mapping['media_bundle'] ?? 'file', (int) $term->id(), (int) ($mapping['context_id'] ?? 0));
    $key = 'islandora_scribe:' . $mapping['operation_id'];
    if (!$this->lock->acquire($key, 120)) {
      throw new \RuntimeException('Page mapping is busy.');
    }
    $transaction = NULL;
    try {
      $transaction = $this->database->startTransaction();
      $current = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
        ->condition('operation_id', $mapping['operation_id'])->forUpdate()->execute()->fetchAssoc();
      if (!$current || (int) $current['workspace_id'] !== $settings['workspace_id'] || (int) $current['source_media_id'] !== (int) $source->id() || $current['item_id']) {
        throw new \RuntimeException('Page mapping changed; retry.');
      }
      $this->database->update('islandora_scribe_mapping')->fields([
        'book_node_id' => (int) $target['book_id'],
        'external_reference_id' => $book->uuid(),
        'item_id' => $target['item_id'],
        'item_image_id' => $target['image_id'],
        'ingest_complete' => 1,
      ])->condition('operation_id', $mapping['operation_id'])->execute();
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
      $this->lock->release($key);
    }
    return $this->pullNode($pageId);
  }

  /**
   * Recovers a node's Scribe mapping and imports its current revision.
   */
  public function pullNode(int $nodeId, ?int $selectedImageId = NULL): int {
    $settings = $this->settings->get();
    $node = $this->entities->getStorage('node')->load($nodeId);
    if (!$node) {
      throw new \RuntimeException('Drupal node not found.');
    }
    $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
      ->condition('node_id', $nodeId)->condition('term_id', $term->id())
      ->condition('workspace_id', $settings['workspace_id'])->execute()->fetchAssoc();
    if ($selectedImageId !== NULL && $selectedImageId < 1) {
      throw new \InvalidArgumentException('A positive Scribe image ID is required.');
    }
    if ($mapping && $mapping['item_image_id'] && $selectedImageId !== NULL && (int) $mapping['item_image_id'] !== $selectedImageId) {
      throw new \RuntimeException('The selected image conflicts with the existing mapping.');
    }
    $source = NULL;
    if (!$mapping) {
      $sourceTerm = $this->termForUri('http://pcdm.org/use#ServiceFile');
      $source = $this->utils->getMediaWithTerm($node, $sourceTerm);
      if (!$source) {
        throw new \RuntimeException('No service file exists for this node.');
      }
      $uri = 'private://derivatives/hocr/' . $nodeId . '/' . $nodeId . '-scribe.hocr';
      $mapping = ['external_reference_id' => $source->uuid()];
    }
    if (empty($mapping['item_id']) || empty($mapping['item_image_id'])) {
      $matches = [];
      $token = '';
      for ($page = 0; $page < 100; $page++) {
        $list = $this->itemRequest('ListItems', [
          'query' => $mapping['external_reference_id'],
          'pageSize' => 100,
          'pageToken' => $token,
        ]);
        foreach ($list['items'] ?? [] as $item) {
          if (($item['externalReferenceId'] ?? '') === $mapping['external_reference_id'] && !empty($item['id'])) {
            $matches[] = $item['id'];
          }
        }
        $token = $list['nextPageToken'] ?? '';
        if ($token === '') {
          break;
        }
      }
      if ($token !== '' || count($matches) !== 1) {
        throw new \RuntimeException('Expected exactly one Scribe item for the source media; found ' . count($matches) . ($token !== '' ? ' (search incomplete).' : '.'));
      }
      $item = $this->itemRequest('GetItem', ['itemId' => $matches[0]])['item'] ?? [];
      $images = $item['images'] ?? [];
      $matchedImages = array_values(array_filter($images, static fn($image) => $selectedImageId === NULL || (string) ($image['id'] ?? '') === (string) $selectedImageId));
      $imageId = $matchedImages[0]['id'] ?? '';
      if (($item['id'] ?? '') !== $matches[0] || ($item['externalReferenceId'] ?? '') !== $mapping['external_reference_id'] || count($matchedImages) !== 1 || !preg_match('/^[1-9][0-9]*$/D', (string) $imageId) || (string) (int) $imageId !== (string) $imageId) {
        throw new \RuntimeException('The matching Scribe item must contain exactly one selected image; use --image=ID to select one.');
      }
      if ($source) {
        $mapping = $this->reserve($source, $uri, $nodeId, 'file', (int) $term->id());
      }
      $this->correlate([
        'operationId' => $mapping['operation_id'],
        'workspaceId' => $settings['workspace_id'],
        'externalReferenceId' => $mapping['external_reference_id'],
        'contextId' => (int) $mapping['context_id'],
        'itemId' => $item['id'],
        'itemImageId' => (int) $imageId,
      ]);
      $mapping = $this->mapping($mapping['operation_id']);
    }
    if (!$mapping['ingest_complete']) {
      $page = $this->itemRequest('GetAnnotationPage', ['itemImageId' => (string) $mapping['item_image_id']], 'AnnotationService');
      $revision = $page['revision'] ?? '';
      if ((string) ($page['itemImageId'] ?? '') !== (string) $mapping['item_image_id'] || !preg_match('/^[1-9][0-9]*$/D', (string) $revision) || (string) (int) $revision !== (string) $revision) {
        throw new \RuntimeException('No valid Scribe annotation revision exists for this image.');
      }
      $bytes = $this->export($mapping, (int) $revision);
      $mediaType = $this->entities->getStorage('media_type')->load($mapping['media_bundle']);
      if (!$mediaType) {
        throw new \RuntimeException('The mapped derivative media type does not exist.');
      }
      $stream = fopen('php://temp', 'w+b');
      fwrite($stream, $bytes);
      rewind($stream);
      try {
        $this->initialDerivative($mapping['operation_id'], $node, $mediaType, $term, $stream, $mapping['file_uri'], (int) $revision);
      }
      finally {
        fclose($stream);
      }
    }
    return $this->pull((int) $mapping['item_image_id']);
  }

  /**
   * Retries rate-limited Scribe reads, respecting a bounded Retry-After.
   */
  private function requestWithRateLimitRetry(string $url, array $options): ResponseInterface {
    for ($attempt = 0;; $attempt++) {
      try {
        return $this->http->request('POST', $url, $options);
      }
      catch (RequestException $e) {
        $response = $e->getResponse();
        if (!$response || $response->getStatusCode() !== 429 || $attempt >= 3) {
          throw $e;
        }
        $retryAfter = trim($response->getHeaderLine('Retry-After'));
        if (ctype_digit($retryAfter)) {
          $delay = (float) $retryAfter;
        }
        elseif ($retryAfter !== '' && ($retryAt = strtotime($retryAfter)) !== FALSE) {
          $delay = max(0, $retryAt - time());
        }
        else {
          $delay = 1;
        }
        // Do not retry early when a server asks for a longer delay.
        if ($delay > 30) {
          throw $e;
        }
        $response->getBody()->close();
        if ($delay > 0) {
          sleep((int) $delay);
        }
      }
    }
  }

  /**
   * Makes a bounded authenticated Scribe lookup.
   */
  private function itemRequest(string $method, array $payload, string $service = 'ItemService'): array {
    $settings = $this->settings->get();
    $response = $this->requestWithRateLimitRetry($settings['base_url'] . '/scribe.v1.' . $service . '/' . $method, [
      'headers' => [
        'X-Scribe-API-Key' => $settings['api_key'],
        'X-Scribe-Workspace-ID' => (string) $settings['workspace_id'],
        'Connect-Protocol-Version' => '1',
      ],
      'json' => $payload,
      'connect_timeout' => 10,
      'timeout' => 100,
      'read_timeout' => 10,
      'allow_redirects' => FALSE,
      'stream' => TRUE,
    ]);
    $body = $response->getBody();
    $json = '';
    $deadline = microtime(TRUE) + 100;
    try {
      while (!$body->eof() && strlen($json) <= 46000000) {
        if (microtime(TRUE) >= $deadline || (($chunk = $body->read(65536)) === '' && !$body->eof())) {
          throw new \RuntimeException('Scribe lookup timed out or stalled.');
        }
        $json .= $chunk;
      }
    }
    finally {
      $body->close();
    }
    if (strlen($json) > 46000000) {
      throw new \RuntimeException('Scribe lookup response exceeds limit.');
    }
    $data = json_decode($json, TRUE, 64, JSON_THROW_ON_ERROR);
    if (!is_array($data)) {
      throw new \RuntimeException('Invalid Scribe lookup response.');
    }
    return $data;
  }

  /**
   * Pulls the current canonical revision for one mapped Scribe image.
   */
  public function pull(int $itemImageId): int {
    if ($itemImageId < 1) {
      throw new \InvalidArgumentException('A positive Scribe image ID is required.');
    }
    $settings = $this->settings->get();
    $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
      ->condition('workspace_id', $settings['workspace_id'])->condition('item_image_id', $itemImageId)->execute()->fetchAssoc();
    if (!$mapping || !$mapping['item_id'] || !$mapping['ingest_complete']) {
      throw new \RuntimeException('No completed Scribe mapping exists for this image.');
    }
    $response = $this->requestWithRateLimitRetry($settings['base_url'] . '/scribe.v1.AnnotationService/GetAnnotationPage', [
      'headers' => [
        'X-Scribe-API-Key' => $settings['api_key'],
        'X-Scribe-Workspace-ID' => (string) $settings['workspace_id'],
        'Connect-Protocol-Version' => '1',
      ],
      'json' => ['itemImageId' => (string) $itemImageId],
      'connect_timeout' => 10,
      'timeout' => 100,
      'read_timeout' => 10,
      'allow_redirects' => FALSE,
      'stream' => TRUE,
    ]);
    $body = $response->getBody();
    $json = '';
    $deadline = microtime(TRUE) + 100;
    try {
      while (!$body->eof() && strlen($json) <= 46000000) {
        if (microtime(TRUE) >= $deadline) {
          throw new \RuntimeException('Scribe annotation response timed out.');
        }
        $chunk = $body->read(65536);
        if ($chunk === '' && !$body->eof()) {
          throw new \RuntimeException('Scribe annotation response stalled.');
        }
        $json .= $chunk;
      }
    }
    finally {
      $body->close();
    }
    if (strlen($json) > 46000000) {
      throw new \RuntimeException('Scribe annotation response exceeds limit.');
    }
    $data = json_decode($json, TRUE, 16, JSON_THROW_ON_ERROR);
    $revision = $data['revision'] ?? '';
    if ((string) ($data['itemImageId'] ?? '') !== (string) $itemImageId || !is_scalar($revision) || !preg_match('/^[1-9][0-9]*$/D', (string) $revision) || (string) (int) $revision !== (string) $revision) {
      throw new \RuntimeException('Invalid Scribe annotation response.');
    }
    $revision = (int) $revision;
    $eventId = 'drush-' . hash('sha256', $mapping['operation_id'] . ':' . $revision);
    $event = [
      'specversion' => '1.0',
      'id' => $eventId,
      'type' => 'dev.scribe.annotations.published',
      'data' => [
        'workspaceId' => (int) $mapping['workspace_id'],
        'itemId' => $mapping['item_id'],
        'itemImageId' => $itemImageId,
        'externalReferenceId' => $mapping['external_reference_id'],
        'publishedRevision' => $revision,
      ],
    ];
    $queueId = $this->accept($event);
    if ($queueId === NULL) {
      throw new \RuntimeException('Scribe mapping is not eligible for import.');
    }
    $this->applyNow($eventId, $queueId);
    return $revision;
  }

  /**
   * Applies a queued revision to the mapped derivative.
   */
  public function apply(string $eventId): void {
    $event = $this->database->select('islandora_scribe_event', 'e')->fields('e')->condition('event_id', $eventId)->execute()->fetchAssoc();
    if (!$event || $event['applied']) {
      return;
    }
    $key = 'islandora_scribe:' . $event['operation_id'];
    if (!$this->lock->acquire($key, 180)) {
      throw new \RuntimeException('Derivative busy.');
    }
    $transaction = NULL;
    $stage = 'mapping';
    try {
      $transaction = $this->database->startTransaction();
      // Fence expired lock leases with a database row lock as well.
      $mapping = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')
        ->condition('operation_id', $event['operation_id'])->forUpdate()->execute()->fetchAssoc();
      if (!$mapping) {
        // This event belongs to a superseded run and must not write any file.
        $this->database->update('islandora_scribe_event')->fields(['applied' => 1])->condition('event_id', $eventId)->execute();
        return;
      }
      if (!$mapping['ingest_complete'] || (int) $mapping['workspace_id'] !== $this->settings->get()['workspace_id']) {
        throw new \RuntimeException('Scribe mapping unavailable.');
      }
      if ((int) $event['revision'] > (int) $mapping['last_revision']) {
        $stage = 'export';
        $bytes = $this->export($mapping, (int) $event['revision']);
        $stage = 'save derivative';
        if (!$mapping['derivative_media_id'] && !empty($mapping['book_node_id'])) {
          $node = $this->entities->getStorage('node')->load($mapping['node_id']);
          $type = $this->entities->getStorage('media_type')->load($mapping['media_bundle']);
          $term = $this->entities->getStorage('taxonomy_term')->load($mapping['term_id']);
          if (!$node || !$type || !$term) {
            throw new \RuntimeException('Page derivative target unavailable.');
          }
          $stream = fopen('php://temp', 'w+');
          fwrite($stream, $bytes);
          rewind($stream);
          try {
            [$media, $file] = $this->writeHocrTarget($mapping, $node, $type, $term, $stream, $mapping['file_uri']);
          }
          finally {
            fclose($stream);
          }
          $mapping['derivative_media_id'] = (int) $media->id();
          $mapping['derivative_file_id'] = (int) $file->id();
          $replacement = $file;
          $this->database->update('islandora_scribe_mapping')->fields([
            'derivative_media_id' => $mapping['derivative_media_id'],
            'derivative_file_id' => $mapping['derivative_file_id'],
          ])->condition('operation_id', $mapping['operation_id'])->execute();
        }
        else {
          $storage = $this->entities->getStorage('media');
          $storage->resetCache([$mapping['derivative_media_id']]);
          $media = $storage->load($mapping['derivative_media_id']);
          $file = $media ? $this->mediaSource->getSourceFile($media) : NULL;
          if (!$file || (int) $file->id() !== (int) $mapping['derivative_file_id']) {
            throw new \RuntimeException('Derivative file association changed.');
          }
          // Stage a managed file so failed storage preserves the live hOCR.
          $destination = $mapping['file_uri'] . '.' . $mapping['operation_id'] . '.revision-' . $event['revision'] . '.hocr';
          $replacement = $this->stage($bytes, $destination);
          $field = $this->mediaSource->getSourceFieldName($media->bundle());
          $media->set($field, ['target_id' => $replacement->id()]);
          $media->save();
        }
        $this->database->update('islandora_scribe_mapping')->fields([
          'last_revision' => (int) $event['revision'],
          'derivative_file_id' => (int) $replacement->id(),
        ])->condition('operation_id', $mapping['operation_id'])->execute();
      }
      $this->database->update('islandora_scribe_event')->fields(['applied' => 1])->condition('event_id', $eventId)->execute();
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      $this->logger->warning('Scribe publication failed at @stage for operation @operation, revision @revision; queued for retry.', [
        '@stage' => $stage,
        '@operation' => $event['operation_id'],
        '@revision' => $event['revision'],
      ]);
      throw new \RuntimeException('Scribe publication requires retry.');
    }
    finally {
      unset($transaction);
      $this->lock->release($key);
    }
  }

  /**
   * Finds or creates the page hOCR media and its managed file.
   */
  private function writeHocrTarget(array $mapping, $node, $mediaType, $term, $stream, string $uri): array {
    $storage = $this->entities->getStorage('media');
    $ids = $storage->getQuery()->accessCheck(FALSE)
      ->condition(IslandoraUtils::MEDIA_OF_FIELD, $node->id())
      ->condition(IslandoraUtils::MEDIA_USAGE_FIELD, $term->id())
      ->range(0, 2)->execute();
    if (count($ids) > 1) {
      throw new \RuntimeException('Multiple hOCR media exist for this node; resolve before ingest.');
    }
    if ($ids) {
      $storage->resetCache(array_values($ids));
      $media = $storage->load(reset($ids));
      if ($media->bundle() !== $mediaType->id() || (int) $media->id() === (int) $mapping['source_media_id']) {
        throw new \RuntimeException('Invalid hOCR derivative target.');
      }
      $bytes = stream_get_contents($stream, 33554433);
      if ($bytes === FALSE || $bytes === '' || strlen($bytes) > 33554432) {
        throw new \InvalidArgumentException('Invalid hOCR upload size.');
      }
      // Stage replacement bytes so failed ingest preserves the hOCR.
      $file = $this->stage($bytes, $uri . '.ingest-' . $mapping['operation_id'] . '.hocr');
      $media->set($this->mediaSource->getSourceFieldName($media->bundle()), [
        'target_id' => $file->id(),
      ]);
      $media->save();
    }
    else {
      $media = $this->mediaSource->putToNode($node, $mediaType, $term, $stream, 'text/vnd.hocr+html', $uri);
      if (!$media) {
        throw new \RuntimeException('hOCR target changed during ingest; retry.');
      }
      $file = $this->mediaSource->getSourceFile($media);
    }

    return [$media, $file];
  }

  /**
   * Checks the Islandora model before either book action runs.
   */
  public function isPagedContent(NodeInterface $node): bool {
    $term = $this->utils->getTermForUri('https://schema.org/Book');
    if (!$term || !$node->hasField(IslandoraUtils::MODEL_FIELD)) {
      return FALSE;
    }
    $ids = array_column($node->get(IslandoraUtils::MODEL_FIELD)->getValue(), 'target_id');
    return in_array((string) $term->id(), array_map('strval', $ids), TRUE);
  }

  /**
   * Reserves correlation metadata before emitting the node event to Alpaca.
   */
  public function reserveBook(NodeInterface $book, string $mode, int $contextId): string {
    if (!$this->isPagedContent($book) || !in_array($mode, ['transcribe', 'pdf'], TRUE) || $contextId < 0) {
      throw new \RuntimeException('Select paged content and a valid Scribe context.');
    }
    $settings = $this->settings->get();
    $operation = bin2hex(random_bytes(16));
    $this->database->merge('islandora_scribe_book')->keys([
      'book_node_id' => $book->id(),
      'workspace_id' => $settings['workspace_id'],
    ])->fields([
      'requested_operation_id' => $operation,
      'requested_context_id' => $contextId,
      'requested_mode' => $mode,
    ])->execute();
    return $operation;
  }

  /**
   * Returns metadata or records a separately signed microservice correlation.
   *
   * Drupal never submits Scribe work or prepares a PDF in this path.
   */
  public function bookCallback(array $data): array {
    $settings = $this->settings->get();
    $nodeId = $data['nodeId'] ?? 0;
    $operation = $data['operationId'] ?? '';
    if (!is_int($nodeId) || $nodeId < 1 || !is_string($operation) || !preg_match('/^[a-f0-9]{32}$/D', $operation) || ($data['workspaceId'] ?? 0) !== $settings['workspace_id']) {
      throw new \InvalidArgumentException('Invalid book operation.');
    }
    $key = 'islandora_scribe:book:' . $nodeId;
    if (!$this->lock->acquire($key, 120)) {
      throw new \RuntimeException('Book correlation busy.');
    }
    $transaction = NULL;
    try {
      $transaction = $this->database->startTransaction();
      $state = $this->database->select('islandora_scribe_book', 'b')->fields('b')->condition('book_node_id', $nodeId)->condition('workspace_id', $settings['workspace_id'])->forUpdate()->execute()->fetchAssoc();
      $book = $this->entities->getStorage('node')->load($nodeId);
      if (!$book || !$this->isPagedContent($book) || !$state || $state['requested_operation_id'] !== $operation || $state['requested_mode'] !== ($data['mode'] ?? '') || (int) $state['requested_context_id'] !== ($data['contextId'] ?? -1)) {
        throw new \InvalidArgumentException('Book operation superseded or invalid.');
      }
      $manifest = Url::fromUserInput('/node/' . $nodeId . '/book-manifest', ['absolute' => TRUE])->toString();
      if (($data['phase'] ?? '') === 'correlate') {
        if ($state['requested_mode'] !== 'transcribe' || !is_string($data['itemId'] ?? NULL) || !$data['itemId'] || strlen($data['itemId']) > 255 || ($data['externalReferenceId'] ?? '') !== $book->uuid() || !preg_match('/^[a-f0-9]{64}$/D', $data['sourceSignature'] ?? '') || !is_array($data['images'] ?? NULL) || !$data['images'] || count($data['images']) > 1000) {
          throw new \InvalidArgumentException('Invalid book correlation.');
        }
        if ($state['operation_id'] === $operation && $state['item_id'] !== $data['itemId']) {
          throw new \InvalidArgumentException('Book operation already associated.');
        }
        if ($state['operation_id'] !== $operation) {
          $term = $this->termForUri('https://discoverygarden.ca/use#hocr');
          $seen = [];
          foreach ($data['images'] as $image) {
            if (!is_int($image['id'] ?? NULL) || $image['id'] < 1 || !is_string($image['canvasUri'] ?? NULL) || !is_int($image['revision'] ?? NULL) || $image['revision'] < 0 || (isset($image['reprocess']) && !is_bool($image['reprocess']))) {
              throw new \InvalidArgumentException('Invalid book page.');
            }
            $media = $this->sourceForCanvas($book, $manifest, $image['canvasUri']);
            $pageId = (int) $media->get(IslandoraUtils::MEDIA_OF_FIELD)->target_id;
            if (isset($seen[$pageId])) {
              throw new \InvalidArgumentException('Duplicate book page.');
            }
            $seen[$pageId] = TRUE;
            $reuse = $state['item_id'] === $data['itemId'];
            if ($reuse && ($state['source_signature'] !== $data['sourceSignature'] || $image['revision'] < 1)) {
              throw new \InvalidArgumentException('Invalid reused book revision.');
            }
            $old = $this->database->select('islandora_scribe_mapping', 'm')->fields('m')->condition('node_id', $pageId)->condition('term_id', $term->id())->execute()->fetchAssoc();
            $uri = 'private://derivatives/hocr/' . $pageId . '/' . $pageId . '-scribe.hocr';
            $mapping = $this->reserve($media, $uri, $pageId, 'file', (int) $term->id(), $data['contextId']);
            $this->database->update('islandora_scribe_mapping')->fields([
              'operation_id' => substr(hash('sha256', $operation . ':' . $media->id()), 0, 32),
              'book_node_id' => $nodeId,
              'external_reference_id' => $book->uuid(),
              'item_id' => $data['itemId'],
              'item_image_id' => $image['id'],
              'ingest_complete' => 1,
              'reprocess_revision' => ($image['reprocess'] ?? TRUE) ? $image['revision'] : 0,
              'last_revision' => $reuse && $old ? (int) $old['last_revision'] : 0,
            ])->condition('operation_id', $mapping['operation_id'])->execute();
          }
          $this->database->delete('islandora_scribe_mapping')->condition('book_node_id', $nodeId)->condition('workspace_id', $settings['workspace_id'])->condition('node_id', array_keys($seen), 'NOT IN')->execute();
          $this->database->update('islandora_scribe_book')->fields([
            'item_id' => $data['itemId'],
            'source_signature' => $data['sourceSignature'],
            'operation_id' => $operation,
          ])->condition('book_node_id', $nodeId)->condition('workspace_id', $settings['workspace_id'])->execute();
          $state['item_id'] = $data['itemId'];
          $state['source_signature'] = $data['sourceSignature'];
          $state['operation_id'] = $operation;
        }
      }
      elseif (($data['phase'] ?? '') === 'reconcile') {
        if ($state['operation_id'] !== $operation || !is_array($data['pages'] ?? NULL) || count($data['pages']) > 1000) {
          throw new \InvalidArgumentException('Invalid book reconciliation.');
        }
        foreach ($data['pages'] as $page) {
          if (!is_int($page['id'] ?? NULL) || !is_int($page['revision'] ?? NULL) || $page['revision'] < 1) {
            throw new \InvalidArgumentException('Invalid completed book page.');
          }
          $this->accept([
            'specversion' => '1.0',
            'type' => 'dev.scribe.transcription.completed',
            'id' => 'book-' . $operation . '-' . $page['id'] . '-' . $page['revision'],
            'data' => [
              'workspaceId' => $settings['workspace_id'],
              'itemId' => $state['item_id'],
              'itemImageId' => $page['id'],
              'externalReferenceId' => $book->uuid(),
              'revision' => $page['revision'],
            ],
          ]);
        }
      }
      elseif (($data['phase'] ?? '') !== 'plan') {
        throw new \InvalidArgumentException('Invalid book callback phase.');
      }
      $mappings = $this->database->select('islandora_scribe_mapping', 'm')->fields('m', [
        'item_image_id',
        'reprocess_revision',
      ])->condition('book_node_id', $nodeId)->condition('workspace_id', $settings['workspace_id'])->execute()->fetchAll(\PDO::FETCH_ASSOC);
      $original = $this->termForUri('http://pcdm.org/use#OriginalFile');
      return [
        'name' => $book->label(),
        'metadata' => $this->catalogMetadata($book),
        'externalReferenceId' => $book->uuid(),
        'itemId' => $state['item_id'],
        'sourceSignature' => $state['source_signature'],
        'operationId' => $state['operation_id'],
        'reprocess' => array_map(fn($row) => [
          'id' => (int) $row['item_image_id'],
          'revision' => (int) $row['reprocess_revision'],
        ], $mappings),
        'uploadUrl' => Url::fromUserInput('/node/' . $nodeId . '/media/document/' . $original->id(), [
          'absolute' => TRUE,
        ])->toString(),
        'fileUri' => 'private://derivatives/' . gmdate('Y/m') . '/pc/' . $nodeId . '.pdf',
      ];
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
    finally {
      unset($transaction);
      $this->lock->release($key);
    }
  }

  /**
   * Validates a manifest Canvas against service-file and book membership.
   */
  public function sourceForCanvas(NodeInterface $book, string $manifest, string $canvas): MediaInterface {
    $base = preg_replace('~/book-manifest$~D', '', $manifest);
    if (!preg_match('~^' . preg_quote($base, '~') . '/canvas/([1-9][0-9]*)$~D', $canvas, $matches)) {
      throw new \InvalidArgumentException('Canvas is outside the book.');
    }
    $media = $this->entities->getStorage('media')->load($matches[1]);
    $page = $media && $media->hasField(IslandoraUtils::MEDIA_OF_FIELD) ? $this->entities->getStorage('node')->load($media->get(IslandoraUtils::MEDIA_OF_FIELD)->target_id) : NULL;
    $members = $page && $page->hasField(IslandoraUtils::MEMBER_OF_FIELD) ? array_column($page->get(IslandoraUtils::MEMBER_OF_FIELD)->getValue(), 'target_id') : [];
    $service = $this->termForUri('http://pcdm.org/use#ServiceFile');
    $uses = $media && $media->hasField(IslandoraUtils::MEDIA_USAGE_FIELD) ? array_column($media->get(IslandoraUtils::MEDIA_USAGE_FIELD)->getValue(), 'target_id') : [];
    if (!$page || !in_array((string) $book->id(), array_map('strval', $members), TRUE) || !in_array((string) $service->id(), array_map('strval', $uses), TRUE)) {
      throw new \InvalidArgumentException('Canvas source is not a service file on a page of this book.');
    }
    return $media;
  }

  /**
   * Resolves a required media-use term through Islandora utilities.
   */
  private function termForUri(string $uri) {
    $term = $this->utils->getTermForUri($uri);
    if (!$term) {
      throw new \InvalidArgumentException('Required media-use term unavailable.');
    }
    return $term;
  }

  /**
   * Writes a permanent hOCR file at the staging destination.
   */
  private function stage(string $bytes, string $destination): FileInterface {
    $directory = $this->fileSystem->dirname($destination);
    if (!$this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      throw new \RuntimeException('hOCR destination directory is unavailable.');
    }
    $file = $this->files->writeData($bytes, $destination, FileExists::Replace);
    $file->setMimeType('text/vnd.hocr+html');
    $file->setPermanent();
    $file->save();
    return $file;
  }

  /**
   * Exports the expected published revision from Scribe.
   */
  private function export(array $mapping, int $revision): string {
    $settings = $this->settings->get();
    $response = $this->requestWithRateLimitRetry($settings['base_url'] . '/scribe.v1.AnnotationService/ExportAnnotationPage', [
      'headers' => [
        'X-Scribe-API-Key' => $settings['api_key'],
        'X-Scribe-Workspace-ID' => (string) $settings['workspace_id'],
        'Connect-Protocol-Version' => '1',
      ],
      'json' => [
        'itemImageId' => (string) $mapping['item_image_id'],
        'expectedRevision' => (string) $revision,
        'format' => 'ANNOTATION_EXPORT_FORMAT_HOCR',
      ],
      'connect_timeout' => 10,
      'timeout' => 100,
      'read_timeout' => 10,
      'allow_redirects' => FALSE,
      'stream' => TRUE,
    ]);
    if ($response->getStatusCode() !== 200) {
      throw new \RuntimeException('Export failed.');
    }
    $deadline = microtime(TRUE) + 100;
    $body = $response->getBody();
    $json = '';
    while (!$body->eof() && strlen($json) <= 46000000) {
      if (microtime(TRUE) >= $deadline) {
        $body->close();
        throw new \RuntimeException('Export timed out.');
      }
      $chunk = $body->read(65536);
      if ($chunk === '' && !$body->eof()) {
        $body->close();
        throw new \RuntimeException('Export stream stalled.');
      }
      $json .= $chunk;
    }
    $body->close();
    if (strlen($json) > 46000000) {
      throw new \RuntimeException('Export exceeds limit.');
    }
    $data = json_decode($json, TRUE, 16, JSON_THROW_ON_ERROR);
    $bytes = base64_decode($data['content'] ?? '', TRUE);
    if ((string) ($data['revision'] ?? '') !== (string) $revision || (string) ($data['itemImageId'] ?? '') !== (string) $mapping['item_image_id'] || strtolower(trim(explode(';', $data['mediaType'] ?? '')[0])) !== 'text/vnd.hocr+html' || !$bytes || strlen($bytes) > 33554432) {
      throw new \RuntimeException('Export response mismatch.');
    }
    return $bytes;
  }

}
