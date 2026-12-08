<?php

namespace Drupal\lehigh_islandora\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Database\Connection;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountSwitcher;
use Drupal\Core\Session\UserSession;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Define a queue worker to emit events on Drupal cron.
 *
 * @QueueWorker(
 *   id = "lehigh_islandora_events",
 *   title = @Translation("Lehigh Islandora Events Processing (cron)"),
 *   cron = {"time" = 60}
 * )
 */
class IslandoraEventsCron extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  const QUEUENAME = 'lehigh_islandora_events';

  /**
   * A connection to Drupal's database.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $db;

  /**
   * The logger channel.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The account switcher service.
   *
   * @var \Drupal\Core\Session\AccountSwitcher
   */
  protected $accountSwitcher;

  /**
   * Constructs a new IslandoraEventsCron object.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin ID for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\Core\Database\Connection $db
   *   A connection to the database.
   * @param \Drupal\Core\Logger\LoggerChannelInterface $logger
   *   The logger channel.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $accountSwitcher
   *   The account switcher service.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, Connection $db, LoggerChannelInterface $logger, EntityTypeManagerInterface $entityTypeManager, AccountSwitcher $accountSwitcher) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->db = $db;
    $this->logger = $logger;
    $this->entityTypeManager = $entityTypeManager;
    $this->accountSwitcher = $accountSwitcher;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('database'),
      $container->get('logger.factory')->get('lehigh_islandora'),
      $container->get('entity_type.manager'),
      $container->get('account_switcher')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {

    $action_id = $data['action'];
    $entity_type = $data['entity_type'];
    $entity_id = $data['entity_id'];

    // Match the enqueue lock so a claimed PDF job cannot read stale hOCR
    // while a media update is still committing.
    $transaction = NULL;
    if ($entity_type === 'node' && $action_id === 'paged_content_created_aggregated_pdf') {
      $transaction = $this->db->startTransaction();
      $this->db->select('node', 'n')->fields('n', ['nid'])->condition('nid', $entity_id)->forUpdate()->execute()->fetchField();
    }
    try {
      $entity_storage = $this->entityTypeManager->getStorage($entity_type);
      $entity = $entity_storage->load($entity_id);
      if (!$entity) {
        $this->logger->error('Entity of type @entity_type with ID @id not found.', [
          '@entity_type' => $entity_type,
          '@id' => $entity_id,
        ]);
        return;
      }

      $action_storage = $this->entityTypeManager->getStorage('action');
      $action = $action_storage->load($action_id);
      if (!$action) {
        $this->logger->error('Unknown action: @action', ['@action' => $action_id]);
        return;
      }

      $account = $this->entityTypeManager->getStorage('user')->load($entity->getOwnerId());
      $userSession = new UserSession([
        'uid'   => $account->id(),
        'name'  => $account->getDisplayName(),
        'roles' => $account->getRoles(),
      ]);
      $this->accountSwitcher->switchTo($userSession);
      try {
        $action->execute([$entity]);
      }
      finally {
        $this->accountSwitcher->switchBack();
      }
    }
    catch (\Throwable $e) {
      $transaction?->rollBack();
      throw $e;
    }
  }

  /**
   * Insert an item into the event queue.
   */
  public static function insertItem($entity_type, $entity_id, $action, $unique = FALSE) {
    $event = [
      'action' => $action,
      'entity_type' => $entity_type,
      'entity_id' => $entity_id,
    ];
    if (!$unique) {
      \Drupal::queue(self::QUEUENAME)->createItem($event);
      return;
    }

    // Hold the parent row lock through the surrounding media transaction so
    // concurrent page updates cannot enqueue duplicate pending actions. A leased
    // item needs a successor because it may have read older content already.
    $database = \Drupal::database();
    $transaction = $database->startTransaction();
    try {
      if ($entity_type === 'node' && !$database->select('node', 'n')->fields('n', ['nid'])->condition('nid', $entity_id)->forUpdate()->execute()->fetchField()) {
        return;
      }
      $eventExists = $database->query("SELECT item_id FROM {queue}
        WHERE name = :name AND data = :data AND expire <= :now", [
          ':data' => serialize($event),
          ':name' => self::QUEUENAME,
          ':now' => \Drupal::time()->getCurrentTime(),
        ])->fetchField();
      if (!$eventExists && !\Drupal::queue(self::QUEUENAME)->createItem($event)) {
        throw new \RuntimeException('Unable to queue the Islandora action.');
      }
    }
    catch (\Throwable $e) {
      $transaction->rollBack();
      throw $e;
    }
  }

}
