<?php

namespace Drupal\group_lms_user_sync;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\State\StateInterface;

/**
 * Records the LMS sync activity report (lms_sync_event entities).
 *
 * The report shows what the sync did, not each enrollment: one entry per OU
 * when something changed or went wrong, entries for problems with a whole
 * run, and one entry per finished sync pass. Watchdog logging is unchanged;
 * this is an easier-to-read summary of it.
 *
 * How the sync uses it:
 * - startRun() at the start of each syncUsersToGroups() call.
 * - startOu(), then count() and accountIssue() while the roster is
 *   processed, then finishOu(). The OU gets an entry only if someone was
 *   enrolled or unenrolled, or an account was skipped for an unknown role
 *   or failed. Ignored accounts (roles the sync leaves out on purpose) are
 *   listed on that entry but never create one by themselves, since they are
 *   in the roster on every pass.
 * - record() for anything else (an OU or a run that was skipped or failed).
 * - startPass(), addRunToPass() and finishPass() around a queued pass, which
 *   records one "pass finished" entry with the totals.
 *
 * A recurring issue (the same entry for the same group and OU) is recorded
 * at most once every DEDUPE_WINDOW seconds, so a problem that lasts for days
 * does not add an entry on every hourly pass, or every 2 minutes while a
 * failed batch is retried.
 */
class SyncActivityRecorder {

  /**
   * Seconds within which an identical entry is not recorded again.
   */
  public const DEDUPE_WINDOW = 86400;

  /**
   * Entries older than this are deleted on cron (strtotime() format).
   */
  public const RETENTION = '-6 months';

  /**
   * Most detail lines kept on one entry; the rest are summarized.
   */
  protected const MAX_DETAIL_LINES = 50;

  /**
   * State key holding the pass in progress.
   */
  protected const PASS_STATE_KEY = 'group_lms_user_sync.sync_pass';

  /**
   * Severity order, for keeping the worst one seen.
   */
  protected const SEVERITY_RANK = ['info' => 0, 'warning' => 1, 'error' => 2];

  /**
   * The OU being processed, or NULL outside startOu()/finishOu().
   *
   * @var array|null
   */
  protected $ou = NULL;

  /**
   * Totals for the current syncUsersToGroups() call.
   *
   * @var array
   */
  protected $runTotals = [];

  /**
   * The logger.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected StateInterface $state,
    protected TimeInterface $time,
    protected DateFormatterInterface $dateFormatter,
    LoggerChannelFactoryInterface $logger_factory,
  ) {
    $this->logger = $logger_factory->get('group_lms_user_sync');
    $this->runTotals = $this->emptyTotals();
  }

  /**
   * Start a sync run (one syncUsersToGroups() call).
   */
  public function startRun(): void {
    $this->ou = NULL;
    $this->runTotals = $this->emptyTotals();
  }

  /**
   * Totals for the current run.
   *
   * @return array
   *   Counts keyed as in emptyTotals(), plus 'worst' (the worst severity).
   */
  public function getRunTotals(): array {
    return $this->runTotals;
  }

  /**
   * Start collecting activity for one OU of a group.
   */
  public function startOu(int $group_id, string $group_name, string $ou): void {
    $this->ou = [
      'group_id' => $group_id,
      'group_name' => $group_name,
      'ou' => $ou,
      'enrolled' => 0,
      'unenrolled' => 0,
      'ignored' => 0,
      'unknown_role' => 0,
      'failed' => 0,
      'details' => [],
    ];
  }

  /**
   * Count something that happened in the current OU.
   *
   * Does nothing outside startOu()/finishOu(), so the methods that call it
   * can also be used on their own.
   *
   * @param string $key
   *   One of: enrolled, unenrolled.
   */
  public function count(string $key, int $n = 1): void {
    if ($this->ou !== NULL && isset($this->ou[$key])) {
      $this->ou[$key] += $n;
    }
  }

  /**
   * Note an account-level issue in the current OU.
   *
   * @param string $key
   *   One of: ignored (role not synced on purpose), unknown_role, failed.
   * @param string $line
   *   One line for the report, e.g. "Account abc123 failed: ...".
   */
  public function accountIssue(string $key, string $line): void {
    if ($this->ou === NULL || !isset($this->ou[$key])) {
      return;
    }
    $this->ou[$key]++;
    $this->ou['details'][] = $line;
  }

  /**
   * Finish the current OU, recording an entry if there is anything to report.
   */
  public function finishOu(): void {
    if ($this->ou === NULL) {
      return;
    }
    $ou = $this->ou;
    $this->ou = NULL;

    foreach (['enrolled', 'unenrolled', 'ignored', 'unknown_role', 'failed'] as $key) {
      $this->runTotals[$key] += $ou[$key];
    }

    // Ignored accounts alone never make an entry: see the class comment.
    if ($ou['enrolled'] + $ou['unenrolled'] + $ou['unknown_role'] + $ou['failed'] === 0) {
      return;
    }

    $severity = 'info';
    if ($ou['failed'] > 0) {
      $severity = 'error';
    }
    elseif ($ou['unknown_role'] > 0) {
      $severity = 'warning';
    }

    $parts = $this->countParts([
      'enrolled' => [$ou['enrolled'], '@count enrolled', '@count enrolled'],
      'unenrolled' => [$ou['unenrolled'], '@count unenrolled', '@count unenrolled'],
      'failed' => [$ou['failed'], '1 account failed', '@count accounts failed'],
      'unknown_role' => [$ou['unknown_role'], '1 account skipped (unknown LMS role)', '@count accounts skipped (unknown LMS role)'],
      'ignored' => [$ou['ignored'], '1 account ignored (role not synced)', '@count accounts ignored (role not synced)'],
    ]);

    $this->record('ou_synced', $severity, implode(', ', $parts) . '.', $ou['details'], $ou['group_id'], $ou['group_name'], $ou['ou']);
  }

  /**
   * Record members unenrolled because their OU was removed from the group.
   */
  public function recordOuRemoved(int $group_id, string $group_name, string $ou, int $count): void {
    $this->runTotals['unenrolled'] += $count;
    $message = $count === 1
      ? '1 member unenrolled: this OU is no longer on the group.'
      : "$count members unenrolled: this OU is no longer on the group.";
    $this->record('ou_removed', 'info', $message, [], $group_id, $group_name, $ou);
  }

  /**
   * Record an entry in the activity report.
   *
   * @param string $event_type
   *   A key of LmsSyncEvent::EVENT_TYPES.
   * @param string $severity
   *   A key of LmsSyncEvent::SEVERITIES.
   * @param string $message
   *   The summary, one or two sentences.
   * @param string[] $details
   *   Lines listed under the summary.
   * @param int|null $group_id
   *   The group, if the entry is about one.
   * @param string|null $group_name
   *   The group's label.
   * @param string|null $ou
   *   The OU, if the entry is about one.
   * @param bool $dedupe
   *   Skip the entry if an identical one was recorded within DEDUPE_WINDOW.
   */
  public function record(string $event_type, string $severity, string $message, array $details = [], ?int $group_id = NULL, ?string $group_name = NULL, ?string $ou = NULL, bool $dedupe = TRUE): void {
    // Count issues for the pass totals even when the entry is deduped.
    if ($event_type === 'ou_skipped' || $event_type === 'ou_failed') {
      $this->runTotals[$event_type]++;
    }
    if (self::SEVERITY_RANK[$severity] > self::SEVERITY_RANK[$this->runTotals['worst']]) {
      $this->runTotals['worst'] = $severity;
    }

    if (count($details) > self::MAX_DETAIL_LINES) {
      $more = count($details) - self::MAX_DETAIL_LINES;
      $details = array_slice($details, 0, self::MAX_DETAIL_LINES);
      $details[] = "... and $more more.";
    }
    $details_text = implode("\n", $details);

    // A report entry must never break the sync: log and carry on.
    try {
      $storage = $this->entityTypeManager->getStorage('lms_sync_event');
      $signature = hash('sha256', json_encode([$event_type, $severity, $group_id, $ou, $message, $details_text]));

      if ($dedupe) {
        $recent = $storage->getQuery()
          ->accessCheck(FALSE)
          ->condition('signature', $signature)
          ->condition('created', $this->time->getRequestTime() - self::DEDUPE_WINDOW, '>=')
          ->range(0, 1)
          ->execute();
        if ($recent) {
          return;
        }
      }

      $storage->create([
        'event_type' => $event_type,
        'severity' => $severity,
        'group_id' => $group_id,
        'group_name' => $group_name,
        'ou' => $ou,
        'message' => $message,
        'details' => $details_text,
        'signature' => $signature,
      ])->save();
    }
    catch (\Throwable $e) {
      $this->logger->error('Could not record an LMS sync activity entry (@type): @class: @message', [
        '@type' => $event_type,
        '@class' => get_class($e),
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Start tracking a queued sync pass.
   *
   * @param int $groups
   *   The number of groups queued.
   * @param int $batches
   *   The number of queue items (batches) they were split into.
   */
  public function startPass(int $groups, int $batches): void {
    $this->state->set(self::PASS_STATE_KEY, [
      'started' => $this->time->getRequestTime(),
      'groups_queued' => $groups,
      'batches' => $batches,
      'totals' => $this->emptyTotals(),
    ]);
  }

  /**
   * Add the current run's totals to the pass in progress.
   */
  public function addRunToPass(): void {
    $pass = $this->state->get(self::PASS_STATE_KEY) ?? [
      // A batch queued before this code was deployed: no start time known.
      'started' => NULL,
      'groups_queued' => NULL,
      'batches' => NULL,
      'totals' => $this->emptyTotals(),
    ];
    foreach ($this->runTotals as $key => $value) {
      if ($key === 'worst') {
        if (self::SEVERITY_RANK[$value] > self::SEVERITY_RANK[$pass['totals']['worst']]) {
          $pass['totals']['worst'] = $value;
        }
      }
      else {
        $pass['totals'][$key] += $value;
      }
    }
    $this->state->set(self::PASS_STATE_KEY, $pass);
  }

  /**
   * Record the "pass finished" entry for the pass in progress, and end it.
   */
  public function finishPass(): void {
    $pass = $this->state->get(self::PASS_STATE_KEY);
    if (!$pass) {
      return;
    }
    $this->state->delete(self::PASS_STATE_KEY);
    $this->recordPass($pass['totals'], $pass['started']);
  }

  /**
   * Record a "pass finished" entry for a run of all groups at once.
   *
   * For syncs started from drush or the "Run Sync Process" form, which sync
   * every group in one run instead of through the queue.
   *
   * @param int $started
   *   When the run started (Unix timestamp).
   */
  public function recordFullRun(int $started): void {
    $this->recordPass($this->runTotals, $started, 'Manual sync of all groups finished');
  }

  /**
   * Delete entries older than RETENTION.
   *
   * @param int $limit
   *   The most entries to delete in one call.
   *
   * @return int
   *   The number deleted.
   */
  public function prune(int $limit = 1000): int {
    $storage = $this->entityTypeManager->getStorage('lms_sync_event');
    $cutoff = strtotime(self::RETENTION, $this->time->getRequestTime());
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('created', $cutoff, '<')
      ->sort('id')
      ->range(0, $limit)
      ->execute();
    foreach (array_chunk($ids, 100) as $chunk) {
      $storage->delete($storage->loadMultiple($chunk));
    }
    return count($ids);
  }

  /**
   * Record a "pass finished" entry.
   */
  protected function recordPass(array $totals, ?int $started, string $label = 'Sync pass finished'): void {
    $now = $this->time->getCurrentTime();
    $message = $label;
    if ($started) {
      $message .= ' in ' . $this->dateFormatter->formatInterval(max(0, $now - $started), 2);
    }
    $message .= sprintf(': %d group(s), %d OU(s). ', $totals['groups'], $totals['ous']);

    $parts = $this->countParts([
      'enrolled' => [$totals['enrolled'], '@count enrolled', '@count enrolled'],
      'unenrolled' => [$totals['unenrolled'], '@count unenrolled', '@count unenrolled'],
      'failed' => [$totals['failed'], '1 account failed', '@count accounts failed'],
      'unknown_role' => [$totals['unknown_role'], '1 account skipped (unknown LMS role)', '@count accounts skipped (unknown LMS role)'],
      'ignored' => [$totals['ignored'], '1 account ignored (role not synced)', '@count accounts ignored (role not synced)'],
      'ou_skipped' => [$totals['ou_skipped'], '1 OU skipped', '@count OUs skipped'],
      'ou_failed' => [$totals['ou_failed'], '1 OU failed', '@count OUs failed'],
    ]);
    $message .= $parts ? ucfirst(implode(', ', $parts)) . '.' : 'No changes.';

    $this->record('pass_finished', $totals['worst'], $message, [], NULL, NULL, NULL, FALSE);
  }

  /**
   * Called by the sync once a run's groups and OUs are counted.
   */
  public function setRunCounts(int $groups, int $ous): void {
    $this->runTotals['groups'] = $groups;
    $this->runTotals['ous'] = $ous;
  }

  /**
   * Turn counts into phrases, leaving out zeros.
   *
   * @param array $counts
   *   Keyed arrays of [count, singular, plural], where the plural may use
   *   @count.
   *
   * @return string[]
   *   The phrases.
   */
  protected function countParts(array $counts): array {
    $parts = [];
    foreach ($counts as [$n, $singular, $plural]) {
      if ($n > 0) {
        $parts[] = str_replace('@count', (string) $n, $n === 1 ? $singular : $plural);
      }
    }
    return $parts;
  }

  /**
   * Totals with every count at zero.
   */
  protected function emptyTotals(): array {
    return [
      'groups' => 0,
      'ous' => 0,
      'enrolled' => 0,
      'unenrolled' => 0,
      'ignored' => 0,
      'unknown_role' => 0,
      'failed' => 0,
      'ou_skipped' => 0,
      'ou_failed' => 0,
      'worst' => 'info',
    ];
  }

}
