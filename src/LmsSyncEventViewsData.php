<?php

namespace Drupal\group_lms_user_sync;

use Drupal\group_lms_user_sync\Entity\LmsSyncEvent;
use Drupal\views\EntityViewsData;

/**
 * Views data for the lms_sync_event entity.
 *
 * Views only gives list fields a select-list filter when they are
 * configurable fields, so set one here for the two base list fields.
 */
class LmsSyncEventViewsData extends EntityViewsData {

  /**
   * {@inheritdoc}
   */
  public function getViewsData() {
    $data = parent::getViewsData();

    $data['lms_sync_event']['event_type']['filter']['id'] = 'in_operator';
    $data['lms_sync_event']['event_type']['filter']['options callback'] = [static::class, 'eventTypeOptions'];
    $data['lms_sync_event']['severity']['filter']['id'] = 'in_operator';
    $data['lms_sync_event']['severity']['filter']['options callback'] = [static::class, 'severityOptions'];

    return $data;
  }

  /**
   * Options for the event type filter.
   */
  public static function eventTypeOptions(): array {
    return LmsSyncEvent::EVENT_TYPES;
  }

  /**
   * Options for the severity filter.
   */
  public static function severityOptions(): array {
    return LmsSyncEvent::SEVERITIES;
  }

}
