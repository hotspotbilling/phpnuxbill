#!/bin/sh
# The scheduled jobs, in the cron container. Times are in the container's time zone (TZ in .env).
#   every 5 minutes   system/cron.php           expires and renews customers
#   daily, REMINDER_TIME  system/cron_reminder.php  expiry reminders
#   every 6 hours     system/cron/marketplace_sync.php
#   daily, BACKUP_TIME    a compressed dump of the database into /backups, kept BACKUP_DAYS days
cd /var/www/html || exit 1

BACKUP_DAYS=${BACKUP_DAYS:-14}

say() { echo "$(date '+%Y-%m-%d %H:%M:%S') $*"; }

# a daily time is HH:MM, 24-hour (the checks below compare it as text, so 7:00 is made 07:00); anything else gets the default
hhmm() {
    case "$1" in
        [0-9]:[0-5][0-9]) echo "0$1" ;;
        [01][0-9]:[0-5][0-9] | 2[0-3]:[0-5][0-9]) echo "$1" ;;
        *) return 1 ;;
    esac
}
for v in REMINDER_TIME:07:00 BACKUP_TIME:02:30; do
    name=${v%%:*}
    default=${v#*:}
    eval "given=\${$name:-$default}"
    if ! t=$(hhmm "$given"); then
        say "$name=$given is not a time (HH:MM, 24-hour): $default is used"
        t=$default
    fi
    eval "$name=\$t"
done

# php_job SCRIPT SECONDS: PHP runs as www-data, as the web server does, so the files it writes stay writable by the site. Its
# output is shown only when it fails (the last lines), so the log stays short. A run is stopped after SECONDS (exit 124): one
# that hangs (a plugin, a mail server that never answers) would otherwise hold up its later runs for good
php_job() {
    say "run $1"
    out=$(timeout -k 60 "$2" setpriv --reuid=www-data --regid=www-data --init-groups php "$1" 2>&1)
    code=$?
    if [ "$code" -eq 124 ]; then
        say "$1 was stopped: it ran longer than $2 seconds"
    elif [ "$code" -ne 0 ]; then
        say "$1 ended with an error (exit $code):"
        printf '%s\n' "$out" | tail -n 15
    fi
    return "$code"
}

# (a subshell: its umask stays in it)
backup() (
    # the dumps hold every customer's password: readable by their owner only (root here; on the server, sudo reads them)
    mkdir -p /backups && chmod 700 /backups
    umask 077
    file="/backups/${DB_NAME}-$(date +%Y%m%d-%H%M).sql.gz"
    # (sh has no pipefail: a failed dump is told by the mark file, a failed gzip by the pipeline's own status)
    rm -f "$file.dumpfail"
    if { MYSQL_PWD="$DB_PASS" timeout -k 60 7200 mysqldump -h db -u "$DB_USER" --single-transaction --quick --routines "$DB_NAME" || : > "$file.dumpfail"; } \
        | gzip > "$file.part" && [ ! -e "$file.dumpfail" ]; then
        if mv "$file.part" "$file"; then
            say "backup written: $file"
            # old backups go only once a new one is in, so failing dumps never leave none
            find /backups -name "${DB_NAME}-*.sql.gz" -mtime +"$BACKUP_DAYS" -delete
        else
            rm -f "$file.part"
            say "backup FAILED (it could not be put in place)"
        fi
    else
        rm -f "$file.part" "$file.dumpfail"
        say "backup FAILED"
    fi
)

# due DAILY_TIME LAST_DAY: true once a day, at or after the given time. ($today and $hm are the loop's one reading of the clock:
# read twice, a pass at midnight could take the time from one day and the date from the next)
due() {
    [ "$hm" \> "$1" ] || [ "$hm" = "$1" ] || return 1
    [ "$2" != "$today" ]
}

# The Marketplace sync, the reminders and the backup run beside the 5-minute job, so a long one never holds it up. One of
# each at a time: JOB.run is there while it runs, and JOB.done gets its exit code when it ends.
jobs=/tmp/cron-jobs
rm -rf "$jobs" && mkdir -p "$jobs"
# side JOB COMMAND...: starts COMMAND as JOB unless JOB is still running (false then)
side() {
    job=$1
    shift
    [ -e "$jobs/$job.run" ] && return 1
    rm -f "$jobs/$job.done"
    : > "$jobs/$job.run"
    # (the code is written whole, then put in place: ended() never reads a part of it)
    ( "$@"; echo $? > "$jobs/$job.done.part"; mv "$jobs/$job.done.part" "$jobs/$job.done"; rm -f "$jobs/$job.run" ) &
}
# ended JOB: true once JOB has ended, with its exit code in $code
ended() {
    [ -e "$jobs/$1.done" ] || return 1
    code=$(cat "$jobs/$1.done")
    rm -f "$jobs/$1.done"
}

# a run that ends with an error (the database down, a crash) is tried again, at most 3 times, 30 minutes apart; a message
# that fails is not an error (cron_reminder.php reports it and goes on), and it keeps no record of who was sent one, so a
# run that failed part way sends its reminders again to those it had reached. (Called in the loop, and once more at a stop)
reminders_ended() {
    ended reminders || return 0
    if [ "$code" -eq 0 ]; then
        done_reminders=1
    else
        reminder_tries=$((reminder_tries + 1))
        if [ "$reminder_tries" -ge 3 ]; then
            say "expiry reminders failed 3 times: not tried again today"
            done_reminders=1
        else
            reminder_retry=$(($(date +%s) + 1800))
            say "expiry reminders are tried again in 30 minutes"
            done_reminders=""
        fi
    fi
    if [ -n "$done_reminders" ]; then
        # recorded once the run has ended (the reminders it sent are not sent again after a restart)
        last_reminder=$reminder_day
        reminder_tries=0
        reminder_retry=0
        setpriv --reuid=www-data --regid=www-data --init-groups sh -c 'echo "$1" > "$2"' sh "$last_reminder" "$reminder_file" \
            || say "the reminder day could not be saved in $reminder_file"
    fi
}

# docker stop sends TERM: the loop ends at its next pause, and the jobs that are running are let finish (compose.yml gives
# them time)
stopping=""
trap 'stopping=1' TERM INT

say "cron started (reminders at $REMINDER_TIME, backup at $BACKUP_TIME, kept $BACKUP_DAYS days)"
next_main=0
next_sync=0
# the day reminders last ran, kept in the site's cache folder so a restart neither sends them twice nor skips a day
reminder_file=system/cache/cron_reminder_day
last_reminder=$(cat "$reminder_file" 2>/dev/null)
reminder_tries=0
reminder_retry=0
last_backup=""
waiting=""
while [ -z "$stopping" ]; do
    if [ ! -f config.php ] || [ ! -f index.php ]; then
        if [ -z "$waiting" ]; then
            waiting=1
            if [ -f index.php ]; then
                say "waiting for PHPNuxBill to be installed (no config.php yet)"
            else
                say "PHPNuxBill's files are not in the mounted folder (APP_DIR in .env): restart this container once they are"
            fi
        fi
        sleep 60 &
        wait $!
        continue
    fi
    if [ -n "$waiting" ]; then
        waiting=""
        say "PHPNuxBill is installed: the jobs start now"
    fi
    # (one reading of the clock for the whole pass)
    set -- $(date '+%s %F %H:%M')
    now=$1
    today=$2
    hm=$3
    if [ "$now" -ge "$next_main" ]; then
        next_main=$((now + 300))
        php_job system/cron.php 1800
    fi
    # (each job is started only while the container is not stopping: one that starts after TERM could be cut off)
    if [ -z "$stopping" ] && [ "$now" -ge "$next_sync" ] && side sync php_job system/cron/marketplace_sync.php 1800; then
        next_sync=$((now + 21600))
    fi
    ended sync # (its output is in the log already)
    if [ -z "$stopping" ] && due "$REMINDER_TIME" "$last_reminder" && [ "$now" -ge "$reminder_retry" ] \
        && [ ! -e "$jobs/reminders.run" ] && [ ! -e "$jobs/reminders.done" ]; then
        # (a day's tries are that day's: ones left over from yesterday start again)
        if [ "$reminder_tries" -eq 0 ] || [ "$reminder_day" != "$today" ]; then
            reminder_day=$today
            reminder_tries=0
        fi
        side reminders php_job system/cron_reminder.php 3600
    fi
    reminders_ended
    if [ -z "$stopping" ] && due "$BACKUP_TIME" "$last_backup" && side backup backup; then
        last_backup=$today
    fi
    ended backup
    # (in the background: the trap runs at once, not when the sleep ends)
    sleep 30 &
    wait $!
done
if [ -n "$(ls "$jobs"/*.run 2>/dev/null)" ]; then
    say "stopping: waiting for the jobs that are running"
    while [ -n "$(ls "$jobs"/*.run 2>/dev/null)" ]; do
        sleep 1
    done
fi
# reminders that ended meanwhile are recorded, so a restart does not send them again
reminders_ended
say "cron stopped"
