<?php

namespace Drupal\group_lms_user_sync;

use Consolidation\Log\Logger;
use Drupal\user\Entity\User;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\key\KeyRepositoryInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\group\Entity\Group;
use Drupal\group\Entity\GroupInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\group_lms_user_sync\Entity\GroupLog;

/**
 * GroupLMSUserSyncAPI.
 *
 * Class that provides methods to parse/process the data (JSON) coming from the API
 */
class GroupLMSUserSyncAPI implements ContainerInjectionInterface
{

  /**
   * Endpoint ID.
   *
   * @var string
   */
  protected $endpoint_id;

  /**
   * LMS Rest Endpoint Data.
   *
   * @var string
   */
  protected $endpoint_data;

  /**
   * Endpoint Public Key.
   *
   * @var string
   */
  protected $endpoint_publickey;

  /**
   * Endpoint Private Key.
   *
   * @var string
   */
  protected $endpoint_privatekey;

  /**
   * Hashed Endpoint Private Key.
   *
   * @var string
   */
  protected $endpoint_hashed_privatekey;

  /**
   * URL of the LMS Endpoint.
   *
   * @var string
   */
  protected $endpoint_url;

  /**
   * API Version.
   *
   * @var string
   */
  protected $api_version = "v1";

  /**
   * The logger channel factory service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelInterface
   */
  protected $logger;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The messenger.
   *
   * @var \Drupal\Core\Messenger\MessengerInterface
   */
  protected $messenger;

  /**
   * Key repository object.
   *
   * @var \Drupal\key\KeyRepositoryInterface
   */
  protected $repository;

  /**
   * Records the LMS sync activity report.
   *
   * @var \Drupal\group_lms_user_sync\SyncActivityRecorder
   */
  protected $activity;

  /**
   * Why the last fetchClassListWithRetry() call failed, for the report.
   *
   * @var string
   */
  protected $lastFetchError = '';

  /**
   * Constructs a new GroupLMSUserSyncAPI object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The configuration object factory.
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerChannelFactory
   *   The logger channel factory service.
   * @param \Drupal\Core\Messenger\MessengerInterface $messenger
   *   The messenger.
   * @param \Drupal\key\KeyRepositoryInterface $repository
   *   Key Repository
   * @param \Drupal\group_lms_user_sync\SyncActivityRecorder $activity
   *   Records the LMS sync activity report.
   */
  public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelFactoryInterface $logger, MessengerInterface $messenger, KeyRepositoryInterface $repository, SyncActivityRecorder $activity)
  {
    $this->configFactory = $config_factory;
    $this->logger = $logger->get('group_lms_user_sync');
    $this->messenger = $messenger;
    $this->repository = $repository;
    $this->activity = $activity;

    $config = $this->configFactory->getEditable('group_lms_user_sync.settings');
    //$this->endpoint_id = $config->get('api_endpoint_info') ?? "";

    $this->endpoint_id = $config->get('api_base_url') ?? "";
    $this->endpoint_publickey = $config->get('api_public_key') ?? "";
    $this->endpoint_privatekey = $config->get('api_private_key') ?? "";
    $this->endpoint_url = $config->get('api_base_url') ?? "";
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container)
  {
    return new static(
      $container->get('config'),
      $container->get('logger'),
      $container->get('messenger'),
      $container->get('key.repository'),
      $container->get('group_lms_user_sync.activity')
    );
  }

  /**
   * Batch size for processing groups to prevent memory exhaustion.
   *
   * @var int
   */
  protected const BATCH_SIZE = 5;

  /**
   * Stop a run after this many OU requests in a row have failed.
   *
   * At that point the LMS API is most likely down or rejecting the key, and
   * every further request would fail the same way.
   */
  protected const MAX_CONSECUTIVE_FAILED_OUS = 3;

  /**
   * LMS role IDs that enrollUser() maps to a group role.
   *
   * Keep in step with the switch in enrollUser(). Roles 109, 116 and 129 are
   * ignored on purpose; any other ID is unknown and the account is skipped
   * before a Drupal user is created for it.
   *
   * @var int[]
   */
  protected const ENROLLABLE_ROLE_IDS = [102, 106, 107, 110, 111, 112, 113, 114, 115, 117, 124, 126];

  /**
   * Sync users/class groups from the LMI AP Endpoint to Drupal Groups.
   *
   * @param array|null $group_ids
   *   The group IDs to sync (one queue batch). Groups that are no longer
   *   eligible (see getGroupIds()) are skipped. NULL syncs all eligible
   *   groups.
   *
   * @return int
   *   TRUE on success or FALSE on error
   */
  public function syncUsersToGroups(?array $group_ids = NULL): int
  {
    $this->activity->startRun();
    $run_started = time();
    $full_run = $group_ids === NULL;

    if (isset($this->endpoint_id) && !empty($this->endpoint_id)) {

      // Get the key entities from Key module and check if they exist.
      $publickey_entity = $this->repository->getKey($this->endpoint_publickey);
      $privatekey_entity = $this->repository->getKey($this->endpoint_privatekey);

      if (!$publickey_entity || !$privatekey_entity) {
        $this->logger->error('API keys not found in Key module. Public key "@public" or private key "@private" does not exist.', [
          '@public' => $this->endpoint_publickey,
          '@private' => $this->endpoint_privatekey,
        ]);
        $this->activity->record('run_not_started', 'error', 'The sync could not start: the LMS API keys set in the module settings do not exist in the Key module.');
        return FALSE;
      }

      // Get the actual key values from Key module.
      $public_key_value = $publickey_entity->getKeyValue();
      $private_key_value = $privatekey_entity->getKeyValue();

      $this->endpoint_hashed_privatekey = hash('sha256', $private_key_value . 'json');

      if (!empty($public_key_value) && !empty($private_key_value)) {
        // Create an httpClient Object that will be used for all the requests.
        $client = \Drupal::httpClient();

        $request_url = $this->endpoint_url . $public_key_value . '/hash/' . $this->endpoint_hashed_privatekey . '/format/json/unit_id/';


        // Get a list of all the Groups in Drupal
        $eligible = $this->getGroupIds();
        if ($group_ids === NULL) {
          $batch_label = 'all groups';
          $group_ids = $eligible;
        }
        else {
          $batch_label = 'gids ' . implode(', ', $group_ids);
          // A queued batch can name a group that was unpublished or had sync
          // turned off after it was queued: skip those.
          $skipped = array_diff($group_ids, $eligible);
          if ($skipped) {
            $this->logger->info('Skipped gid(s) @gids: no longer published with LMS sync enabled.', [
              '@gids' => implode(', ', $skipped),
            ]);
          }
          $group_ids = array_values(array_intersect($group_ids, $eligible));
        }
    

        /* Loop through all the Group OUs, make an API call for each Group OU
         * add new members if any, don't add members to the Group if they are
         * members already */
        $groups_processed = 0;
        $ous_processed = 0;
        $ous_synced = 0;
        $ous_empty = 0;
        $ous_invalid = 0;
        $ous_failed = 0;
        $accounts_failed = 0;
        $accounts_unknown_role = 0;
        $consecutive_failed_ous = 0;
        $stopped_in = NULL;
        foreach ($group_ids as $group_id) {

          // Get Group metadata.
          $group = Group::load($group_id);
          $group_name = $group->label();

          $this->logger->debug('Syncing Group:: @group_name', ['@group_name' => $group_name]);

          // Get all OUs used in Group, if any.
          $group_ous = $this->getGroupOus($group_id);

          // Unenroll members whose OU values are no longer in the group's OU list.
          $this->unenrollMembersWithInvalidOUs($group_id, $group_ous, $group_name);

          if (is_array($group_ous) && (count($group_ous) > 0)) {

            foreach ($group_ous as $ou) {
              /**
               * Loop through all OUs for a Group, make the API call for each OU
               * value.
               * */
              $ous_processed++;
              $classList = $this->fetchClassListWithRetry($client, $request_url . $ou . '/', $ou, $group_name, $group_id);

              if ($classList === FALSE) {
                // fetchClassListWithRetry() has logged why. Skip this OU but
                // continue with the others, unless the API looks down.
                $ous_failed++;
                $consecutive_failed_ous++;
                $this->activity->record('ou_failed', 'error', 'The LMS API request failed: ' . $this->lastFetchError . '. No enrollments were added or removed for this OU.', [], (int) $group_id, $group_name, (string) $ou);
                if ($consecutive_failed_ous >= self::MAX_CONSECUTIVE_FAILED_OUS) {
                  // The LMS API looks down or is rejecting the key. Leave
                  // both the OU loop and the group loop; the summary below
                  // logs the stop.
                  $stopped_in = sprintf('"%s" (gid %d)', $group_name, $group_id);
                  $groups_processed++;
                  $this->activity->record('run_stopped', 'error', sprintf('The sync stopped at this group after %d LMS API requests in a row failed: the API is probably down or rejecting the key. The rest of this batch was not synced; it is retried every few minutes until it succeeds.', self::MAX_CONSECUTIVE_FAILED_OUS), [], (int) $group_id, $group_name);
                  break 2;
                }
                continue;
              }
              $consecutive_failed_ous = 0;

              // Never remove enrollments based on a roster we can't trust:
              // a malformed response skips the OU entirely, and an empty
              // roster skips removals (there is nobody to add either). Ending
              // an OU's enrollments is done by removing the OU from the group,
              // which unenrollMembersWithInvalidOUs() handles without the API.
              $roster_error = $this->validateClassList($classList);
              if ($roster_error !== NULL) {
                $ous_invalid++;
                $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): the LMS API returned an unexpected roster (@reason). No enrollments were added or removed for this OU.', [
                  '@ou' => $ou,
                  '@group_name' => $group_name,
                  '@gid' => $group_id,
                  '@reason' => $roster_error,
                ]);
                $this->activity->record('ou_skipped', 'error', 'The LMS API returned an unexpected roster (' . $roster_error . '). No enrollments were added or removed for this OU.', [], (int) $group_id, $group_name, (string) $ou);
                continue;
              }

              if ($this->countClassListAccounts($classList) === 0) {
                $ous_empty++;
                $at_risk = $this->countMembersWithOu($group_id, $ou);
                if ($at_risk > 0) {
                  $this->logger->warning('OU @ou in group "@group_name" (gid @gid): the LMS API returned an empty roster, but @count member(s) are enrolled through this OU. Their enrollments were kept. If the course has ended, remove the OU from the group.', [
                    '@ou' => $ou,
                    '@group_name' => $group_name,
                    '@gid' => $group_id,
                    '@count' => $at_risk,
                  ]);
                  $this->activity->record('ou_skipped', 'warning', sprintf('The LMS API returned an empty roster, so the %d member(s) enrolled through this OU were kept. If the course has ended, remove the OU from the group.', $at_risk), [], (int) $group_id, $group_name, (string) $ou);
                }
                else {
                  $this->logger->info('OU @ou in group "@group_name" (gid @gid): the LMS API returned an empty roster and no members are enrolled through this OU. Nothing to do.', [
                    '@ou' => $ou,
                    '@group_name' => $group_name,
                    '@gid' => $group_id,
                  ]);
                }
                continue;
              }

              $ous_synced++;

              if (is_array($classList) && (count($classList) > 0)) {

                $this->activity->startOu((int) $group_id, $group_name, (string) $ou);
                $this->unEnrollUser($group_id, $classList, $ou);
                foreach ($classList as $grouping) {
                  foreach ($grouping as $account) {
                    /**
                     * stdClass Object (
                     * [id] => 84774
                     * [user_id] => onlin001
                     * [username] => onlin001
                     * [display_name] => Guest Account
                     * [first_name] => Guest
                     * [last_name] => Account
                     * [role] => stdClass Object(
                     *   [id] => 129
                     * ))
                     */

                    /* First, check if the user (identified by Email or Username) exists, if not, create the user */
                    $id = $account->username;
                    $user_id = $account->user_id;
                    $username = $account->username;
                    $display_name = $account->display_name;
                    $first_name = $account->first_name;
                    $last_name = $account->last_name;
                    $role_id = $account->role->id;

                    


                    // \Drupal::logger('group_lms_user_sync')->info('Username @uname.', [
                    //   '@uname' => $role_id,
                    // ]);

                    /**
                     * ROLE_ID_ADMINISTRATOR                = 102;
                     * ROLE_ID_INSTRUCTOR                   = 106;
                     * ROLE_ID_STUDENT                      = 107;
                     * ROLE_ID_COURSE_MANAGER               = 110;
                     * ROLE_ID_CEL_COURSE_EDITOR            = 111;
                     * ROLE_ID_TA_LEVEL_4                   = 112;
                     * ROLE_ID_STAFF                        = 113;
                     * ROLE_ID_TA_LEVEL_1                   = 114;
                     * ROLE_ID_TA_LEVEL_3                   = 115;
                     * ROLE_ID_TA_LEVEL_2                   = 117;
                     * ROLE_ID_FUTURE_STUDENT               = 124;
                     * ROLE_ID_TA_LEVEL_15                  = 126;
                     * 
                     */

                    // Skip any accounts with roles we will ignore.
                    if ($role_id == '109' || $role_id == '116' || $role_id == '129') {
                      $this->activity->accountIssue('ignored', sprintf('Account %s ignored: LMS role %s is not synced.', $username, $role_id));
                      // \Drupal::logger('group_lms_user_sync')->info('Skipped: Did not sync @user from @ou to @groupname (@groupid) because LMS Role ID: @role_id.', [
                      //   '@user' => $username,
                      //   '@ou' => $ou,
                      //   '@groupname' => $group_name,
                      //   '@groupid' => $group_id,
                      //   '@role_id' => $role_id,
                      // ]);
                    } elseif (!in_array((int) $role_id, self::ENROLLABLE_ROLE_IDS, TRUE)) {
                      // Unknown role: skip before creating a Drupal user, so
                      // no account is left behind that is never enrolled.
                      $accounts_unknown_role++;
                      $this->activity->accountIssue('unknown_role', sprintf('Account %s skipped: unknown LMS role %s. No Drupal account was created.', $username, $role_id));
                      $this->logger->warning('Skipped @user in OU @ou, group "@group_name" (gid @gid): unknown LMS role id @role_id. No account was created and no enrollment was made.', [
                        '@user' => $username,
                        '@ou' => $ou,
                        '@group_name' => $group_name,
                        '@gid' => $group_id,
                        '@role_id' => $role_id,
                      ]);
                    } else {

                      // One account's failure must not stop the rest of the
                      // run (a \TypeError or \Error would end the whole cron
                      // run, not only this batch).
                      try {
                        $user_object = user_load_by_name($username);
                        if (!$user_object) {
                          $user_email = $username . '@uwaterloo.ca';
                          if (!$this->createNewUser($username, $user_email, $role_id)) {
                            // createNewUser() has logged the failure.
                            $accounts_failed++;
                            $this->activity->accountIssue('failed', sprintf('Account %s failed: the Drupal account could not be created.', $username));
                            continue;
                          }
                        } else {
                          // User exists - check if they have the appropriate Drupal system role.
                          $this->ensureUserHasSystemRole($user_object, $role_id);
                        }

                        $this->enrollUser($group_id, $username, $role_id, $ou);
                      }
                      catch (\Throwable $e) {
                        $accounts_failed++;
                        $this->activity->accountIssue('failed', sprintf('Account %s failed: %s: %s', $username, get_class($e), $this->sanitizeErrorMessage($e->getMessage())));
                        $this->logger->error('Failed to sync @user in OU @ou, group "@group_name" (gid @gid): @class: @message. Continuing with the next account.', [
                          '@user' => $username,
                          '@ou' => $ou,
                          '@group_name' => $group_name,
                          '@gid' => $group_id,
                          '@class' => get_class($e),
                          '@message' => $this->sanitizeErrorMessage($e->getMessage()),
                        ]);
                      }
                    } // end if role
                  } // end $account loop
                } // end classList loop
                $this->activity->finishOu();
              } // end if ClassList
            }
          }

          // Clear entity cache after each group to free memory.
          $groups_processed++;
          $this->clearEntityMemory();
        }

        $this->activity->setRunCounts($groups_processed, $ous_processed);

        // One summary entry per run (per queue batch when run from cron).
        $summary_args = [
          '@batch' => $batch_label,
          '@groups' => $groups_processed,
          '@ous' => $ous_processed,
          '@synced' => $ous_synced,
          '@empty' => $ous_empty,
          '@invalid' => $ous_invalid,
          '@failed' => $ous_failed,
          '@accounts_failed' => $accounts_failed,
          '@unknown_role' => $accounts_unknown_role,
        ];
        $summary = 'LMS sync finished (@batch): @groups group(s), @ous OU(s). Synced: @synced. Empty roster, removals skipped: @empty. Unexpected roster, OU skipped: @invalid. Request failed or response not JSON, OU skipped: @failed. Accounts failed: @accounts_failed. Accounts with unknown LMS role, skipped: @unknown_role.';
        if ($stopped_in !== NULL) {
          $summary = str_replace('LMS sync finished', 'LMS sync STOPPED EARLY', $summary) . ' Stopped in group @stopped_in after @max OU requests in a row failed: the LMS API is probably down or rejecting the key. Groups after it in this run were not synced.';
          $summary_args['@stopped_in'] = $stopped_in;
          $summary_args['@max'] = self::MAX_CONSECUTIVE_FAILED_OUS;
          $this->logger->error($summary, $summary_args);
          // Callers treat FALSE as a failed run; the queue worker suspends
          // the queue so the batch is retried later.
          return FALSE;
        }
        if ($ous_invalid > 0 || $ous_failed > 0 || $accounts_failed > 0 || $accounts_unknown_role > 0) {
          $this->logger->warning($summary, $summary_args);
        }
        else {
          $this->logger->info($summary, $summary_args);
        }
        // Queued batches are totalled into one entry by the queue worker.
        if ($full_run) {
          $this->activity->recordFullRun($run_started);
        }
      } else {
        // Endpoint URL was not set or is empty
        $this->logger->warning("Failed to set Endpoint URL");
        $this->activity->record('run_not_started', 'error', 'The sync could not start: an LMS API key in the Key module is empty.');
        return FALSE;
      }
    } else {
      // Endpoint ID was not set or is empty
      $this->logger->warning("Failed to set Endpoint URL - Have you set up the Key Authentication Endpoint?");
      $this->activity->record('run_not_started', 'error', 'The sync could not start: the LMS API base URL is not set in the module settings.');
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Clear entity memory caches to prevent memory exhaustion.
   *
   * This resets the entity memory cache and runs garbage collection
   * to free up memory during long-running sync operations.
   */
  protected function clearEntityMemory(): void
  {
    // Reset the entity memory cache for groups, users, and group_relationship.
    $entity_type_manager = \Drupal::entityTypeManager();
    $entity_type_manager->getStorage('group')->resetCache();
    $entity_type_manager->getStorage('user')->resetCache();
    $entity_type_manager->getStorage('group_relationship')->resetCache();
    
    // Also clear the group_log storage if it exists.
    if ($entity_type_manager->hasDefinition('group_log')) {
      $entity_type_manager->getStorage('group_log')->resetCache();
    }

    // Clear static caches.
    drupal_static_reset();

    // Force garbage collection.
    if (function_exists('gc_collect_cycles')) {
      gc_collect_cycles();
    }
  }

  /**
   * Get the total count of groups to sync.
   *
   * @return int
   *   The total number of groups with LMS sync enabled.
   */
  public function getGroupCount(): int
  {
    return count($this->getGroupIds());
  }

  /**
   * Get the batch size constant.
   *
   * @return int
   *   The batch size.
   */
  public function getBatchSize(): int
  {
    return self::BATCH_SIZE;
  }

/**
 * Unenroll members whose OU values are no longer in the group's OU list.
 *
 * @param int $group_id
 *   The group ID.
 * @param array $valid_ous
 *   The list of valid OU values for the group.
 * @param string $group_name
 *   The name of the group.
 */
  private function unenrollMembersWithInvalidOUs(int $group_id, array $valid_ous, string $group_name): void
  {

    $group = Group::load($group_id);
    if (!$group) {
      $this->logger->error("Failed to load group with ID @group_id", ['@group_id' => $group_id]);
      return;
    }

    $current_members = $group->getMembers();
    // Members removed, keyed by the OU they were enrolled through.
    $removed = [];

    foreach ($current_members as $member) {
      $user = $member->getUser();
      $membership = $group->getMember($user);

      if ($membership) {
        $ou_value = $membership->getGroupRelationship()->field_course_ou->value;

        // Skip members with an empty OU value
        if (empty($ou_value)) {
          continue;
        }

        // If group_ous is empty, remove all members with any OU value
        if (empty($valid_ous) || !in_array($ou_value, $valid_ous)) {
          $group->removeMember($user);
          $removed[$ou_value] = ($removed[$ou_value] ?? 0) + 1;

          // Log group activity.
          $group_log_event = GroupLog::create([
            'name' => $group_name . "-" . $group_id . "-" . $user->getAccountName(),
            'group_name' => $group_name,
            'group_ou' => $ou_value,
            'username' => $user->getAccountName(),
            'enroll_status' => 0,
          ]);
          $group_log_event->save();
        }
      }
    }

    foreach ($removed as $ou_value => $count) {
      $this->activity->recordOuRemoved($group_id, $group_name, (string) $ou_value, $count);
    }
  }

  /**
   * Return a list of all the OUs used by a Group stored in Drupal 
   * field field_course_ou.
   * 
   * @param string $gid
   * The Group ID to use when looking for OU values
   * 
   * @return array
   * Array of OUs or an empty array if empty
   */
  private function getGroupOus($gid): array
  {
    $group_ous = [];

    $group = Group::load($gid);
    $api_ou = $group->field_course_ou->getValue();

    foreach ($api_ou as $ou) {
      $group_ous[] = $ou["value"];
    }

    return $group_ous;

  }

  /**
   * Return a list of all the Group IDs.
   * Returns the Group ID for published groups
   * sorted by last modified.
   * 
   * @return array
   *   Array of Group IDs or an empty array if empty
   */
  public function getGroupIds(): array
  {
    $group_ids = [];

    $gids = \Drupal::entityQuery('group')
      ->accessCheck(FALSE)
      ->condition('status', 1)
      ->condition('type', 'course_synced')
      ->condition('field_enable_lms_cms_sync', 1)
      ->sort('changed', 'DESC')
      ->execute();

    if (count($gids) > 0) {
      foreach ($gids as $gid) {
        $group_ids[] = $gid;
      }
    }

    return $group_ids;
  }


  /**
   * Return a list of all the Group API IDs stored in the Drupal Group 
   * field field_course_ou.
   * 
   * @return array
   *   Array of Group API IDs or an empty array if empty
   */
  private function getAPIGroupIds(): array
  {
    $group_api_ids = [];

    $gids = \Drupal::entityQuery('group')
      ->exists('field_course_ou')
      ->accessCheck(FALSE)
      ->execute();

    if (count($gids) > 0) {
      foreach ($gids as $gid) {
        $group = Group::load($gid);
        $api_ou = $group->field_course_ou->getValue();

        foreach ($api_ou as $ou) {
          $group_api_ids[] = $ou["value"];
        }
      }
    }

    return $group_api_ids;
  }

  /**
   * Function that creates the Group Membership with
   * the proper role given a Group Id, Username and Role Id.
   * 
   * @param string $group_id
   * The (drupal) Group Id to add the user the user to.
   * 
   * @param string $username
   * The (drupal) username to search for.
   * 
   * @param string $role_id
   * The role id from the LMS to match againsts.
   * 
   * @param string $ou
   * The OU to sync with.
   * 
   */
  public function enrollUser($group_id, $username, $role_id, $ou)
  {

    // Get Group
    $group = Group::load($group_id);

    if (!$group) {
      // Check if Group exists
      $this->logger->error("Failed to load group using gid @gid", ['@gid' => $group_id]);
      $this->activity->accountIssue('failed', sprintf('Account %s failed: group %s could not be loaded.', $username, $group_id));
    } else {
      $group_name = $group->label();
      $user_obj = user_load_by_name($username);

      if (!$user_obj) {
        // getMember() requires an account; passing FALSE is a fatal TypeError.
        $this->logger->error('Could not enroll @username in group "@group_name" (gid @gid), OU @ou: no Drupal user with that username exists.', [
          '@username' => $username,
          '@group_name' => $group_name,
          '@gid' => $group_id,
          '@ou' => $ou,
        ]);
        $this->activity->accountIssue('failed', sprintf('Account %s failed: no Drupal user with that username exists.', $username));
        return;
      }

      // if (!$user_obj) {
      //   // if User does not exist in Drupal, create the user account first.
      //   $this->logger->debug('Role ID: <pre><code>' . print_r($role_id, true) . '</code></pre>');
      //   $user_email = $username . '@uwaterloo.ca';
      //   $this->createNewUser($username, $user_email, $role_id);
      // }
      // If User exists in Drupal, process their Group membership.

      /* Check if the user is already a Group Member, if so, continue with the next account */
      $membership = $group->getMember($user_obj);

      if ($membership) {
        /**
         * ToDo:
         * 1. Check Group Role against LMS Role.
         * 2. Sync to LMS Role if needed.
         */
        // $this->logger->info("User @username already a member of @group_name", [
        //   '@username' => $username,
        //   '@group_name' => $group_name
        // ]);


        /////////
        ///////////////////////
        ////////////////////////
        /////////////////////
        ////////////////////// start back here

        $roles = $membership->getRoles();
        // foreach ($roles as $role) {
        //   $this->logger->debug('<pre><code>' . print_r($role->label(), true) . '</code></pre>');
        // }

        // pass LMS role snd Group role to syncRole()
        $this->syncRole($username, $role_id, $roles);


      } else {
        switch ($role_id) {
          // CREATOR
          case 110: // ROLE_ID_COURSE_MANAGER
          case 111: // ROLE_ID_CEL_COURSE_EDITOR
            $group->addMember($user_obj, ['group_roles' => ['course_synced-creator']]);
            break;

          // STUDENT
          case 107: //ROLE_ID_STUDENT
            $group->addMember($user_obj);
            break;

          // VIEW
          case 102: // ROLE_ID_ADMINISTRATOR
          case 106: // ROLE_ID_INSTRUCTOR
          case 113: // ROLE_ID_STAFF
          case 114: // ROLE_ID_TA_LEVEL_1
          case 126: // ROLE_ID_TA_LEVEL_15
          case 117: // ROLE_ID_TA_LEVEL_2
          case 115: // ROLE_ID_TA_LEVEL_3
          case 112: // ROLE_ID_TA_LEVEL_4
          case 124: // ROLE_ID_FUTURE_STUDENT
            $group->addMember($user_obj, ['group_roles' => ['course_synced-member']]);
            break;

          default:
            $this->logger->error("Unknown Role ID @roleid for @user", [
              '@roleid' => $role_id,
              '@user' => $username
            ]);
            $this->activity->accountIssue('failed', sprintf('Account %s failed: LMS role %s has no group role mapping.', $username, $role_id));
            return;
        } //end switch

        $membership = $group->getMember($user_obj);
        if (!$membership) {
          $this->logger->error("Failed to load group membership for user @username in group @gid after enrollment.", [
            '@username' => $username,
            '@gid' => $group_id,
          ]);
          $this->activity->accountIssue('failed', sprintf('Account %s failed: added to the group, but the membership could not be loaded to set its OU.', $username));
          return;
        }

        $group_relationship = $membership->getGroupRelationship();
        $group_relationship->field_course_ou->value = $ou;
        $group_relationship->save();
        $this->activity->count('enrolled');



        // Logs Group Activity
        $group_log_event = GroupLog::create(
          array(
            'name' => $group_name . "-" . $group_id . "-" . $user_obj->getAccountName(),
            'group_name' => $group_name,
            'group_ou' => $ou,
            'username' => $user_obj->getAccountName(),
            'enroll_status' => 1,
          )
        );
        $group_log_event->save();

        //$this->logger->notice("Added @username to @groupname", ['@username' => $username, '@groupname' => $group_name]);



      }
    }
  }

  /**
   * Unenroll members from a Group if they are no longer in the LMS group.
   *
   * @param int $group_id
   *    The id for the group entity.
   * @param array $roster
   *    An array of LMS user IDs who should remain in the group.
   * @param string $ou
   *    The LEARN OU value.
   */
  public function unEnrollUser($group_id, array $roster, $ou)
  {

    // Get Group
    $group = Group::load($group_id);
    if (!$group) {
      $this->logger->error("Failed to load group with ID @group_id during unenrollment.", ['@group_id' => $group_id]);
      return;
    }
    $group_name = $group->label();

    // Get all current group members.
    $current_members = $group->getMembers();
    $members_of_roster = [];

    foreach ($roster as $grouping) {
      foreach ($grouping as $member) {
        $members_of_roster[] = [
          'user_id' => $member->user_id,
          'username' => $member->username,
        ];
      }
    }

    // the column to search for
    $search_column = array_column($members_of_roster, 'username');

    // iterate through each group member to find user who
    // is not matching the roster from the OU.
    foreach ($current_members as $member) {
      $user = $member->getUser();
      $username = $user->getAccountName();
      $membership = $group->getMember($user);
      if (!$membership) {
        $this->logger->warning("Skipping unenrollment check for user @username in group @gid because no membership could be loaded.", [
          '@username' => $username,
          '@gid' => $group_id,
        ]);
        continue;
      }

      $group_member_relationship = $membership->getGroupRelationship();
      $group_member_ou_field = $group_member_relationship->field_course_ou->value;

      if ($group_member_ou_field === $ou) {
        if (!in_array($username, $search_column)) {

          // Remove user as member from group
          $group->removeMember($user);
          $this->activity->count('unenrolled');

          

          // Logs Group Activity
          $group_log_event = GroupLog::create(
            array(
              'name' => $group_name . "-" . $group_id . "-" . $username,
              'group_name' => $group_name,
              'group_ou' => $ou,
              'username' => $username,
              'enroll_status' => 0,
            )
          );
          $group_log_event->save();
        }
        ;
      }
    }
  }


  public function syncRole($username, $role_id, $group_role)
  {
    // check if $group_role is correct based on $role_id.

    // if mismatched, change user's group role.
  }

  /**
   * Fetch class list from API with retry logic for timeouts.
   *
   * @param \GuzzleHttp\Client $client
   *   The HTTP client.
   * @param string $url
   *   The API URL to fetch.
   * @param string $ou
   *   The OU being fetched, for log messages.
   * @param string $group_name
   *   The group's label, for log messages.
   * @param int|string $group_id
   *   The group's ID, for log messages.
   * @param int $max_retries
   *   Maximum number of retry attempts.
   *
   * @return mixed
   *   The decoded JSON on success (callers must validate its structure with
   *   validateClassList()), or FALSE on failure. Every failure is logged here,
   *   once, with its reason.
   */
  private function fetchClassListWithRetry($client, $url, $ou, $group_name, $group_id, $max_retries = 3)
  {
    // Retry delays: 10 seconds after first failure, 30 seconds after second.
    $retry_delays = [10, 30];
    $attempt = 0;
    $last_error = '';
    $this->lastFetchError = '';
    $context = [
      '@ou' => $ou,
      '@group_name' => $group_name,
      '@gid' => $group_id,
    ];

    while ($attempt < $max_retries) {
      try {
        $request = $client->get($url, [
          'http_errors' => TRUE,
          // The endpoint's certificate is issued under GlobalSign's
          // non-public root, which is in this server's system CA store.
          'verify' => TRUE,
          // The largest class tested (641 accounts) took 3-5 s.
          'timeout' => 90,
          'connect_timeout' => 10,
          'headers' => [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
          ],
        ]);

        // An empty or non-JSON body (an HTML error page, a truncated
        // response, text that isn't valid UTF-8) is a failure, not an empty
        // roster. Not retried: a server that answers 200 with a bad body
        // usually keeps doing so.
        $body = (string) $request->getBody();
        $data = json_decode($body);
        if (json_last_error() !== JSON_ERROR_NONE) {
          $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): the LMS API returned HTTP @status but the body is not valid JSON (@json_error; @bytes bytes, Content-Type "@type"). No enrollments were added or removed for this OU.', $context + [
            '@status' => $request->getStatusCode(),
            '@json_error' => json_last_error_msg(),
            '@bytes' => strlen($body),
            '@type' => $request->getHeaderLine('Content-Type'),
          ]);
          $this->lastFetchError = sprintf('HTTP %d, but the response is not valid JSON (%s)', $request->getStatusCode(), json_last_error_msg());
          return FALSE;
        }
        if ($data === FALSE) {
          // A JSON "false" body would be indistinguishable from this method's
          // failure value, so log it here.
          $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): the LMS API returned HTTP @status with the JSON value false instead of a roster. No enrollments were added or removed for this OU.', $context + [
            '@status' => $request->getStatusCode(),
          ]);
          $this->lastFetchError = sprintf('HTTP %d with the JSON value false instead of a roster', $request->getStatusCode());
          return FALSE;
        }

        return $data;

      } catch (\GuzzleHttp\Exception\ConnectException $e) {
        // Could not connect (DNS, refused, timeout, TLS) - retry.
        $attempt++;
        $last_error = $this->sanitizeErrorMessage($e->getMessage());
        $this->logger->warning('LMS API connection failed for OU @ou in group "@group_name" (gid @gid), attempt @attempt/@max: @message', $context + [
          '@attempt' => $attempt,
          '@max' => $max_retries,
          '@message' => $last_error,
        ]);

        if ($attempt < $max_retries) {
          sleep($retry_delays[$attempt - 1]);
        }

      } catch (\GuzzleHttp\Exception\RequestException $e) {
        $code = $e->hasResponse() ? $e->getResponse()->getStatusCode() : 0;

        // A 4xx (bad key, wrong URL, bad request) gives the same answer on a
        // retry, so fail at once. 429 (rate limited) is worth retrying.
        if ($code >= 400 && $code < 500 && $code !== 429) {
          $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): the LMS API returned HTTP @code, which is not retried: @message. No enrollments were added or removed for this OU.', $context + [
            '@code' => $code,
            '@message' => $this->sanitizeErrorMessage($e->getMessage()),
          ]);
          $this->lastFetchError = sprintf('HTTP %d (not retried)', $code);
          return FALSE;
        }

        // 5xx, 429, or no response - retry.
        $attempt++;
        $status = $code ? 'HTTP status ' . $code : 'no HTTP response';
        $last_error = $status . ': ' . $this->sanitizeErrorMessage($e->getMessage());
        $this->logger->warning('LMS API request failed for OU @ou in group "@group_name" (gid @gid), attempt @attempt/@max: @message', $context + [
          '@attempt' => $attempt,
          '@max' => $max_retries,
          '@message' => $last_error,
        ]);

        if ($attempt < $max_retries) {
          sleep($retry_delays[$attempt - 1]);
        }

      } catch (\Exception $e) {
        // Unexpected error - log and fail immediately.
        $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): unexpected @class while fetching the roster: @message. No enrollments were added or removed for this OU.', $context + [
          '@class' => get_class($e),
          '@message' => $this->sanitizeErrorMessage($e->getMessage()),
        ]);
        $this->lastFetchError = 'unexpected ' . get_class($e) . ': ' . $this->sanitizeErrorMessage($e->getMessage());
        return FALSE;
      }
    }

    $this->logger->error('Skipped OU @ou in group "@group_name" (gid @gid): the LMS API request failed on all @max attempt(s). Last error: @message. No enrollments were added or removed for this OU.', $context + [
      '@max' => $max_retries,
      '@message' => $last_error,
    ]);
    $this->lastFetchError = sprintf('failed on all %d attempts. Last error: %s', $max_retries, $last_error);
    return FALSE;
  }

  /**
   * Check that a decoded API response has the structure the sync expects.
   *
   * Expected: a list of groupings, each a list or object of accounts, each
   * account an object with a non-empty username and a role id.
   *
   * @param mixed $classList
   *   The decoded JSON response.
   *
   * @return string|null
   *   NULL if the structure is valid (including an empty list), otherwise a
   *   short description of the first problem found, safe to log (it contains
   *   no personal data).
   */
  private function validateClassList($classList): ?string
  {
    if (!is_array($classList)) {
      return 'expected a list of groupings, got ' . gettype($classList);
    }

    $position = 0;
    foreach ($classList as $grouping) {
      $position++;
      if (!is_array($grouping) && !is_object($grouping)) {
        return 'grouping ' . $position . ' is ' . gettype($grouping) . ', not a list of accounts';
      }

      $account_position = 0;
      foreach ($grouping as $account) {
        $account_position++;
        $where = 'account ' . $account_position . ' in grouping ' . $position;
        if (!is_object($account)) {
          return $where . ' is ' . gettype($account) . ', not an object';
        }
        if (!isset($account->username) || !is_scalar($account->username) || trim((string) $account->username) === '') {
          return $where . ' has no username';
        }
        if (!isset($account->role) || !is_object($account->role) || !isset($account->role->id) || !is_scalar($account->role->id)) {
          return $where . ' has no role id';
        }
      }
    }

    return NULL;
  }

  /**
   * Count the accounts in a class list that passed validateClassList().
   *
   * @param array $classList
   *   The decoded, validated JSON response.
   *
   * @return int
   *   The number of accounts across all groupings.
   */
  private function countClassListAccounts(array $classList): int
  {
    $count = 0;
    foreach ($classList as $grouping) {
      $count += count((array) $grouping);
    }
    return $count;
  }

  /**
   * Count a group's members whose enrollment came from a given OU.
   *
   * @param int|string $group_id
   *   The group ID.
   * @param string $ou
   *   The OU value stored on the membership's field_course_ou.
   *
   * @return int
   *   The number of memberships tagged with this OU.
   */
  private function countMembersWithOu($group_id, $ou): int
  {
    return (int) \Drupal::entityTypeManager()->getStorage('group_relationship')->getQuery()
      ->accessCheck(FALSE)
      ->condition('gid', $group_id)
      ->condition('plugin_id', 'group_membership')
      ->condition('field_course_ou', $ou)
      ->count()
      ->execute();
  }

  /**
   * Make an exception message safe and readable for the log.
   *
   * Guzzle exception messages include the full URL, which carries the public
   * key and the hashed private key, and may include part of the response body
   * over several lines.
   *
   * @param string $text
   *   The message to clean.
   *
   * @return string
   *   The message on one line, with the key and hash replaced by "[redacted]".
   */
  private function sanitizeErrorMessage(string $text): string
  {
    $text = preg_replace('#/key/[^/\s]+/hash/[^/\s]+#', '/key/[redacted]/hash/[redacted]', $text);
    return trim(preg_replace('/\s+/', ' ', $text));
  }

  /**
   * Ensure an existing user has the appropriate Drupal system role.
   *
   * If the user has no roles (other than 'authenticated') and is a student,
   * assign the student role.
   *
   * @param \Drupal\user\Entity\User $user
   *   The user entity.
   * @param string $lms_role_id
   *   The LMS role ID to map.
   */
  private function ensureUserHasSystemRole($user, $lms_role_id)
  {
    // Only map student roles.
    $student_role_ids = [107, 114, 126, 117, 115, 112, 124];

    if (!in_array((int) $lms_role_id, $student_role_ids)) {
      return;
    }

    // Get the user's current roles (excluding 'authenticated' which all users have).
    $current_roles = $user->getRoles(TRUE);

    // If user has no custom roles, assign the student role.
    if (empty($current_roles)) {
      $user->addRole('student');
      $user->save();
    }
  }

  /**
   * Helper function that returns the API Endpoint URL, for debugging purposes
   * 
   * @return string
   *   API Endpoint URL
   */
  public function getAPIEndpoint(): string
  {
    return ($this->endpoint_url . '/' . $this->api_version);
  }

  /**
   * Create a new user with the paramaters given from the API.
   *
   * @param string $username_api
   *   Username from the API.
   * @param string $user_email_api
   *   User email from the API.
   * @param string $language
   *   Language of choice for the user.
   * @param string $group_api_role_id
   *   User Role from the API.
   * 
   * @return int
   *   Drupal\user\Entity\User on success or FALSE on error
   */
  private function createNewUser($username_api, $user_email_api, $group_api_role_id)
  {
    /* User doesn't exist, create it for now */
    $user_new = User::create();

    // This username must be unique and accept only a-Z,0-9, - _ @ .
    $user_new->setUsername($username_api);

    // Mandatory settings
    $user_new->setPassword(NULL);
    $user_new->enforceIsNew();
    $user_new->setEmail($user_email_api);

    // Optional settings
    $language = 'en';
    $user_new->set("langcode", $language);
    $user_new->set("preferred_langcode", $language);

    $user_new->activate();
    $drupal_role_id = $this->getRoleDrupalMapping($group_api_role_id);
    $user_new->addRole($drupal_role_id);

    $res = $user_new->save();

    if (!$res) {
      $this->logger->error("Failed to register user @username", ['@username' => $username_api]);
      return FALSE;
    } else {
      
      return $user_new;
    }
  }

  /**
   * Helper function that maps the Group User Role ID to Drupal Group ID
   *
   * @param int $group_api_role_id
   *   The Group User Role ID read from the API
   * @return drupal_id
   *   Drupal Role ID
   */
  private function getRoleDrupalMapping($group_api_role_id)
  {
    // This is a temporary mapping until we get the real
    // mappings
    // NOTE: "student" role must be created in the Drupal site for now.
    $drupal_role_id = "";

    //$this->logger->debug('<pre><code>' . print_r($group_api_role_id, true) . '</code></pre>');


    switch ($group_api_role_id) {
      case 107: // ROLE_ID_STUDENT
      case 114: // ROLE_ID_TA_LEVEL_1
      case 126: // ROLE_ID_TA_LEVEL_15
      case 117: // ROLE_ID_TA_LEVEL_2
      case 115: // ROLE_ID_TA_LEVEL_3
      case 112: // ROLE_ID_TA_LEVEL_4
      case 124: // ROLE_ID_FUTURE_STUDENT
        $drupal_role_id = "student";
        break;

      case 110: // ROLE_ID_COURSE_MANAGER
      case 111: // ROLE_ID_CEL_COURSE_EDITOR
      case 102: // ROLE_ID_ADMINISTRATOR
        $drupal_role_id = "cel_staff";
        break;

      case 106: // ROLE_ID_INSTRUCTOR
      case 113: // ROLE_ID_STAFF
        $drupal_role_id = "faculty";
        break;

      default:
        $drupal_role_id = "student";
        break;
    }

    return $drupal_role_id;
  }

}