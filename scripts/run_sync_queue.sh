#!/bin/sh
# Process one batch of the Group LMS sync queue in its own drush process.
#
# Run from ydahi's crontab every 2 minutes:
#   */2 * * * * /var/www/prod/hive/web/modules/custom/group_lms_sync/scripts/run_sync_queue.sh
#
# Drupal cron (hook_cron) fills the queue hourly; this script empties it, one
# batch of groups per run, so memory never builds up across batches.

SITE=/var/www/prod/hive
LOG=/var/www/prod/logs/group_lms_sync.log
LOCK=/tmp/group_lms_sync.lock

# Skip this run if the previous batch is still going.
exec 9>"$LOCK"
flock -n 9 || exit 0

cd "$SITE" || exit 1
out=$(vendor/bin/drush queue:run group_lms_user_sync_batch -v --items-limit=1 --lease-time=900 2>&1)
status=$?

# An empty queue is the normal state between passes: don't log it.
if [ "$status" -eq 0 ] && printf '%s' "$out" | grep -q 'Processed 0 items'; then
  exit 0
fi

# Timestamp every line (drush only prints time since start).
now=$(date '+%Y-%m-%d %H:%M:%S')
printf '%s\n' "$out" | sed "s/^/$now /" >> "$LOG"
exit "$status"
