#!/usr/bin/env bash
# Replaces the production database with a backup. Everything that is newer than the backup is gone from the shop.
#
#   scripts/restore-db.sh                              shows the backups
#   scripts/restore-db.sh <file>                       asks for the name of the database, then restores the file
#   scripts/restore-db.sh --confirm <database> <file>  the same without the question, for use without a terminal
#
# What it does:
#   1. Checks the file and loads it into a second database. The shop still runs.
#   2. Stops php, the queue worker and the scheduler, so that nothing changes the data any more.
#   3. Saves the present database with backup-db.sh.
#   4. Makes the gift card codes void that were used after the backup, so that nobody buys them again.
#   5. Exchanges the tables of the two databases. MySQL does this in one step, so the real database is complete at every
#      moment: first it has the old data, then the data of the backup, and never a part of both.
#   6. Starts the three services again, also when a step has failed.
#
# Exit codes: 0 restored and the shop works, 1 failed (the message says what the database has now), 2 nothing was done.

set -euo pipefail

# shellcheck source=/dev/null
source "$(dirname -- "${BASH_SOURCE[0]}")/common.sh"

db=             # the real database
new=            # the second database, for the backup
old=            # gets the tables of the real database in step 5
saved=          # the backup of the present data
containers=()   # php, queue and scheduler
exchanging=false

usage() {
  fail 'Use: scripts/restore-db.sh [--confirm <database>] <file>' 2
}

show_backups() {
  [[ -d $BACKUP_DIR ]] || fail "There are no backups here: the folder $BACKUP_DIR does not exist." 2
  say "Backups in $BACKUP_DIR, newest first. The names have the time in Cambodia."
  find "$BACKUP_DIR" -maxdepth 1 -type f -name '*.sql.gz' -printf '  %p  %k KB\n' | sort -r
  say "To restore one of them: $(script_text restore-db.sh) <file>"
}

tables_of() {
  sql "SELECT table_name FROM information_schema.tables WHERE table_schema = '$1'"
}

# confirm <file> <tables> <name from --confirm>
confirm() {
  local answer=$3 made

  # The last line of the dump has the time in UTC.
  made=$(gzip -dc -- "$1" | tail -n 1 | sed 's/^-- Dump completed on //')
  made=$(TZ=ICT-7 date -d "$made UTC" '+%Y-%m-%d %H:%M' 2> /dev/null) || made='unknown time'

  say "
This replaces the whole database.

  Backup     $1
             made: $made (time in Cambodia), $2 tables, $(du -h -- "$1" | cut -f 1)
  Database   $db on the server $(uname -n)

Orders, payments and gift card codes that are newer than the backup will be gone from the shop.
The shop takes no orders for one or two minutes.
"
  if [[ -z $answer ]]; then
    read -r -p 'Type the name of the database to go on: ' answer || true
  fi
  [[ $answer == "$db" ]] || fail "The name of the database is $db, not '$answer'. Nothing was changed." 2
}

# load <file> <tables>
load() {
  local loaded special

  say 'Loading the backup into a second database. The shop does not change yet.'
  sql "DROP DATABASE IF EXISTS \`$new\`; DROP DATABASE IF EXISTS \`$old\`; CREATE DATABASE \`$new\`"
  gzip -dc -- "$1" | in_mysql mysql -u root "$new" || fail 'MySQL could not load the backup.'

  # The app has only tables. The exchange cannot move anything else, and it must not get lost without a word.
  special=$(sql "SELECT (SELECT COUNT(*) FROM information_schema.views WHERE table_schema = '$new')
    + (SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema = '$new')
    + (SELECT COUNT(*) FROM information_schema.routines WHERE routine_schema = '$new')
    + (SELECT COUNT(*) FROM information_schema.events WHERE event_schema = '$new')")
  ((special == 0)) || fail 'The backup has views, triggers, procedures or events. This script can only move tables.'
  loaded=$(tables_of "$new" | wc -l)
  ((loaded == $2)) || fail "Only $loaded of $2 tables arrived in the second database."
}

stop_services() {
  local names

  # "dc run" can leave containers behind, and to start one of them again would repeat an old command. A container that was
  # only created is left from an interrupted deploy, and its old version may still run.
  names=$(dc ps --all --format '{{.Service}} {{.State}} {{.Name}}' < /dev/null \
    | awk '$1 ~ /^(php|queue|scheduler)$/ && $2 != "created" && $3 !~ /-run-/ { print $3 }')
  [[ -n $names ]] || return 0
  mapfile -t containers <<< "$names"

  say 'Stopping php, the queue worker and the scheduler. This can take 70 seconds, because a running delivery may finish.'
  docker stop "${containers[@]}" > /dev/null
}

# Not "dc up", because that could also start another version. "restart" instead of "start", because a container that is
# still stopping counts as running, and "start" would leave it alone.
start_services() {
  ((${#containers[@]} > 0)) || return 0
  say 'Starting php, the queue worker and the scheduler ...'
  docker restart "${containers[@]}" > /dev/null \
    || say 'ERROR: They did not start, so the shop does not work. See Docs/RUNBOOK.md.'
}

# A customer who bought a code after the backup already has it. In the backup this code is still for sale, and the oldest
# code is sold first, so the very next customer would pay for a used one. Codes that are missing in the backup are added
# as void too. Then the shop refuses them when somebody enters the same list again.
void_used_pins() {
  local both count

  both=$(sql "SELECT COUNT(*) FROM information_schema.tables
    WHERE table_name = 'pin_codes' AND table_schema IN ('$db', '$new')")
  ((both == 2)) || return 0
  if ! count=$(sql "SELECT COUNT(*) FROM \`$db\`.pin_codes AS present LEFT JOIN \`$new\`.pin_codes AS restored USING (code_hash)
      WHERE present.status <> 'available' AND COALESCE(restored.status, 'available') = 'available';
    INSERT INTO \`$new\`.pin_codes (code, code_hash, value_usd, status, used_at, created_at, updated_at)
      SELECT code, code_hash, value_usd, 'void', used_at, created_at, updated_at
      FROM \`$db\`.pin_codes AS present WHERE present.status <> 'available'
      ON DUPLICATE KEY UPDATE status = IF(\`$new\`.pin_codes.status = 'available', 'void', \`$new\`.pin_codes.status)"); then
    say 'WARNING: The gift card codes that were used after this backup are for sale again. Switch off the Roblox packages in
the admin panel until somebody has sorted them out.'
  elif ((count > 0)); then
    say "Gift card codes that were used after this backup: $count. They are void now, so that nobody buys them again."
  fi
}

exchange() {
  local present backup name moves=''

  present=$(tables_of "$db")
  backup=$(tables_of "$new")
  while read -r name; do
    [[ -z $name ]] || moves+="\`$db\`.\`$name\` TO \`$old\`.\`$name\`, "
  done <<< "$present"
  while read -r name; do
    moves+="\`$new\`.\`$name\` TO \`$db\`.\`$name\`, "
  done <<< "$backup"

  exchanging=true
  # Without the timeout, MySQL waits up to a year for a forgotten session that still uses a table.
  sql "DO GET_LOCK('$new', 0); CREATE DATABASE \`$old\`; SET SESSION lock_wait_timeout = 30; RENAME TABLE ${moves%, }" \
    || fail 'MySQL could not exchange the tables. Is a console (tinker or mysql) still open somewhere?'
}

# Runs when a step fails or when somebody stops the script.
finish() {
  local left

  # Nothing may interrupt this: no second Ctrl+C, no closed terminal and no command that fails. Docker would still stop
  # at Ctrl+C, so from now on it runs in a session of its own.
  trap '' HUP INT TERM PIPE
  docker() { setsid --wait docker "$@"; }
  set +e
  if ! $exchanging; then
    say 'The database was not changed.'
  # Ctrl+C stops the command, but not the exchange inside MySQL. The lock waits until that is over.
  elif ! sql "DO GET_LOCK('$new', 60)" || ! left=$(tables_of "$new"); then
    say 'MySQL does not answer. The database is complete, but it can have the old data or the backup. Look at the newest order.'
  elif [[ -n $left ]]; then
    say 'The database was not changed.'
  else
    say 'The database has the data of the backup now, but the script did not get to its end.'
  fi
  [[ -z $saved ]] || say "The data from before is in $saved"
  start_services
  sql "DROP DATABASE IF EXISTS \`$new\`; DROP DATABASE IF EXISTS \`$old\`" 2> /dev/null
  exit 1
}

main() {
  local name='' file tables present

  if [[ ${1:-} == --confirm ]]; then
    (($# == 3)) && [[ -n $2 ]] || usage
    name=$2
    shift 2
  fi
  if (($# > 1)) || [[ ${1:-} == -* ]]; then
    usage
  fi
  file=${1:-}
  if [[ -z $file ]]; then
    show_backups
    exit 0
  fi
  [[ -f $file ]] || fail "$file does not exist. Without a file, this script shows the backups." 2
  [[ -n $name || -t 0 ]] || fail 'There is no terminal to ask in. If you are sure, use --confirm <database>.' 2

  check_setup
  lock_server
  tables=$(check_dump "$file") || fail "$file is not a complete backup. Nothing was changed." 2
  db=$(database_name) || fail 'MySQL does not run. Nothing was changed. See Docs/RUNBOOK.md.' 2
  new="${db}_restore_new"
  old="${db}_restore_old"
  confirm "$file" "$tables" "$name"

  trap finish EXIT
  trap 'exit 129' HUP
  trap 'exit 130' INT
  trap 'exit 143' TERM
  load "$file" "$tables"
  stop_services
  present=$(tables_of "$db")
  # On a new server there is nothing to save yet.
  if [[ -n $present ]]; then
    saved=$("$ROOT/scripts/backup-db.sh" --keep-all) || fail 'The present database could not be saved.'
  fi
  void_used_pins
  exchange
  start_services
  trap - EXIT HUP INT TERM

  sql "DROP DATABASE \`$new\`; DROP DATABASE \`$old\`"
  say "The database $db has the data of the backup now."
  [[ -z $saved ]] || say "The data from before is in $saved"

  if ((${#containers[@]} == 0)); then
    say 'The shop does not run on this server yet. The next steps are in Docs/RUNBOOK.md.'
    exit 0
  fi
  "$ROOT/scripts/healthcheck.sh" --wait 120 || fail 'The database is restored, but the shop does not work yet.'
  # Only a person knows whether the version of the shop goes back too, so this script does not change the tables.
  if dc exec -T php php artisan migrate:status --pending < /dev/null | grep ' Pending' >&2; then
    fail "The database is restored, but the shop is newer than this backup and needs the changes above. Do one of these:
  Keep the version of the shop:  $(dc_text) exec php php artisan migrate --force
  Go back to an older version:   $(script_text deploy.sh) <commit>, with a commit from deploys.log"
  fi
}

main "$@"
