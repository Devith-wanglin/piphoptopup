#!/usr/bin/env bash
# Saves the production database into one compressed file, then deletes the files that are too old.
#
#   scripts/backup-db.sh               makes a backup and deletes the old ones
#   scripts/backup-db.sh --keep-all    makes a backup and deletes nothing
#
# Every night at 02:00 in Cambodia (crontab -e). Cambodia is always 7 hours ahead of UTC, so on a server whose clock runs
# in UTC this is 19:00:
#   0 19 * * * $HOME/piphoptopup/scripts/backup-db.sh >> $HOME/backups/backup.log 2>&1
#
# Settings (environment variables):
#   BACKUP_DIR         the folder for the files, ~/backups by default
#   BACKUP_KEEP_DAYS   the age in days after which a file is deleted, 7 by default
#
# The messages go to stderr. stdout only gets the path of the new file.
# Exit code 0 means that the new backup is complete. Old ones are only deleted after that, so a failed backup deletes nothing.

set -euo pipefail
umask 077

# shellcheck source=/dev/null
source "$(dirname -- "${BASH_SOURCE[0]}")/common.sh"

part=

main() {
  local keep_all=false days=${BACKUP_KEEP_DAYS:-7} db lock file names tables

  case ${1:-} in
    '') ;;
    --keep-all) keep_all=true ;;
    *) fail "Unknown option $1. Use: scripts/backup-db.sh [--keep-all]" 2 ;;
  esac
  [[ $days =~ ^[1-9][0-9]{0,3}$ ]] || fail "BACKUP_KEEP_DAYS must be a number of days, 1 or more, not '$days'." 2
  check_setup

  db=$(database_name) || fail 'MySQL does not run, so nothing can be saved. See Docs/RUNBOOK.md.'
  mkdir -p -- "$BACKUP_DIR"

  # The cron job and a deploy can start at the same time. Then the second one waits here.
  exec {lock}< "$BACKUP_DIR"
  flock -w 900 "$lock" || fail 'Another backup has been running for more than 15 minutes.'

  # The name has the time in Cambodia. This way to write the time zone also works on a server without time zone data.
  file="$BACKUP_DIR/$db-$(TZ=ICT-7 date +%Y-%m-%d-%H%M%S).sql.gz"
  part="$file.part"
  trap 'rm -f -- "$part"' EXIT

  say "Saving the database $db ..."
  in_mysql mysqldump -u root --single-transaction --routines --events "$db" < /dev/null | gzip > "$part" \
    || fail 'The dump failed. The old backups are still there.'
  tables=$(check_dump "$part") || fail 'The new file is not a good backup, so it was thrown away. The old ones are still there.'
  mv -- "$part" "$file"
  say "The backup is complete: $tables tables, $(du -h -- "$file" | cut -f 1)."

  if ! $keep_all; then
    # Exactly the names that this script gives, and only in this folder.
    names="$db-[0-9][0-9][0-9][0-9]-[0-9][0-9]-[0-9][0-9]-[0-9][0-9][0-9][0-9][0-9][0-9].sql.gz"
    find "$BACKUP_DIR" -maxdepth 1 -type f -name "$names" -mmin "+$((days * 1440))" -printf 'Deleted the old %p\n' -delete >&2
    # A backup that was killed leaves its unfinished file behind. No other backup is running now.
    find "$BACKUP_DIR" -maxdepth 1 -type f -name "$names.part" -delete
  fi

  printf '%s\n' "$file"
}

main "$@"
