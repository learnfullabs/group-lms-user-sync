<?php

namespace Drupal\group_lms_user_sync\Entity;

use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\BaseFieldDefinition;

/**
 * One entry in the LMS sync activity report.
 *
 * Records what the sync did to an OU or a group (enrollments, unenrollments,
 * skipped or failed accounts) and problems with whole runs. Individual
 * enrollments are in the group_log entity instead. Written by
 * \Drupal\group_lms_user_sync\SyncActivityRecorder, read by the
 * lms_sync_activity view.
 *
 * @ContentEntityType(
 *   id = "lms_sync_event",
 *   label = @Translation("LMS sync event"),
 *   label_collection = @Translation("LMS sync activity"),
 *   handlers = {
 *     "views_data" = "Drupal\group_lms_user_sync\LmsSyncEventViewsData",
 *     "access" = "Drupal\group_lms_user_sync\LmsSyncEventAccessControlHandler",
 *   },
 *   base_table = "lms_sync_event",
 *   admin_permission = "administer group",
 *   entity_keys = {
 *     "id" = "id",
 *     "uuid" = "uuid",
 *   },
 * )
 */
class LmsSyncEvent extends ContentEntityBase {

  /**
   * Event types, with the labels the report shows.
   */
  public const EVENT_TYPES = [
    'ou_synced' => 'OU synced',
    'ou_skipped' => 'OU skipped',
    'ou_failed' => 'OU failed',
    'ou_removed' => 'OU removed from group',
    'run_stopped' => 'Sync stopped early',
    'run_not_started' => 'Sync could not start',
    'pass_finished' => 'Sync pass finished',
  ];

  /**
   * Severities, with the labels the report shows.
   */
  public const SEVERITIES = [
    'info' => 'OK',
    'warning' => 'Warning',
    'error' => 'Error',
  ];

  /**
   * {@inheritdoc}
   */
  public static function baseFieldDefinitions(EntityTypeInterface $entity_type) {
    $fields = parent::baseFieldDefinitions($entity_type);

    $fields['created'] = BaseFieldDefinition::create('created')
      ->setLabel(t('Date'));

    $fields['event_type'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Event'))
      ->setRequired(TRUE)
      ->setSetting('allowed_values', self::EVENT_TYPES);

    $fields['severity'] = BaseFieldDefinition::create('list_string')
      ->setLabel(t('Status'))
      ->setRequired(TRUE)
      ->setDefaultValue('info')
      ->setSetting('allowed_values', self::SEVERITIES);

    $fields['group_id'] = BaseFieldDefinition::create('entity_reference')
      ->setLabel(t('Group'))
      ->setSetting('target_type', 'group');

    // Kept so the report still names a group after it is deleted.
    $fields['group_name'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Group name'))
      ->setSetting('max_length', 255);

    $fields['ou'] = BaseFieldDefinition::create('string')
      ->setLabel(t('OU'))
      ->setSetting('max_length', 64);

    $fields['message'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Summary'));

    // One line per account-level issue (ignored, skipped or failed account).
    $fields['details'] = BaseFieldDefinition::create('string_long')
      ->setLabel(t('Details'));

    // Hash of what the event says, so a recurring issue is not recorded on
    // every hourly pass. See SyncActivityRecorder::save().
    $fields['signature'] = BaseFieldDefinition::create('string')
      ->setLabel(t('Signature'))
      ->setSetting('max_length', 64);

    return $fields;
  }

}
