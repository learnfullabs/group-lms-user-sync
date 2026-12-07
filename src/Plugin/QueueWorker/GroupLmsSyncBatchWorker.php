<?php

namespace Drupal\group_lms_user_sync\Plugin\QueueWorker;

use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Queue\SuspendQueueException;
use Drupal\group_lms_user_sync\GroupLMSUserSyncAPI;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Processes group LMS sync batches.
 *
 * Not run by Drupal cron (no "cron" key): Drupal cron runs inside a web
 * request, where memory builds up across batches. A system crontab runs
 * one batch per drush process instead, every 2 minutes, under flock:
 *
 * @code
 * drush queue:run group_lms_user_sync_batch -v --items-limit=1 --lease-time=900
 * @endcode
 *
 * hook_cron() still fills the queue.
 *
 * @QueueWorker(
 *   id = "group_lms_user_sync_batch",
 *   title = @Translation("Group LMS User Sync Batch")
 * )
 */
class GroupLmsSyncBatchWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * The sync API service.
   *
   * @var \Drupal\group_lms_user_sync\GroupLMSUserSyncAPI
   */
  protected $syncApi;

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  /**
   * Constructs a new GroupLmsSyncBatchWorker.
   *
   * @param array $configuration
   *   A configuration array containing information about the plugin instance.
   * @param string $plugin_id
   *   The plugin_id for the plugin instance.
   * @param mixed $plugin_definition
   *   The plugin implementation definition.
   * @param \Drupal\group_lms_user_sync\GroupLMSUserSyncAPI $sync_api
   *   The sync API service.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   */
  public function __construct(array $configuration, $plugin_id, $plugin_definition, GroupLMSUserSyncAPI $sync_api, LoggerInterface $logger) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->syncApi = $sync_api;
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('group_lms_user_sync.api'),
      $container->get('logger.factory')->get('group_lms_user_sync')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    if (empty($data['gids']) || !is_array($data['gids'])) {
      // An item in the old offset/limit format, queued before this version.
      // Drop it: the next pass queues the groups by ID.
      $this->logger->warning('Dropped an LMS sync queue item without group IDs (old offset format). The next pass queues groups by ID.');
      return;
    }
    $gids = array_map('intval', $data['gids']);
    $label = implode(', ', $gids);

    $this->logger->info('Processing batch: gids @gids', [
      '@gids' => $label,
    ]);

    $result = $this->syncApi->syncUsersToGroups($gids);

    if (!$result) {
      // The run stopped early (LMS API down or rejecting the key) or could not
      // start (missing keys or endpoint). Put the batch back and stop
      // processing the queue; it is retried on the next run. Core cron logs
      // a suspended queue only at debug level, so log it here.
      $message = sprintf('LMS sync batch for gids %s did not complete, so the queue was paused. The batch stays in the queue and is retried on the next run. The error above says why.', $label);
      $this->logger->warning($message);
      throw new SuspendQueueException($message);
    }

    $this->logger->info('Batch completed: gids @gids. Result: @result', [
      '@gids' => $label,
      '@result' => $result,
    ]);
  }

}
