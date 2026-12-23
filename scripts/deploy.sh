#!/usr/bin/env bash
# Puts the newest version of the branch main on this server. The very first start is in Docs/DEPLOYMENT.md, section 6.
#
#   scripts/deploy.sh              deploys the newest version
#   scripts/deploy.sh <commit>     goes back to an older version. deploys.log has the ones that worked
#   scripts/deploy.sh --dry-run    checks the server and prints the steps, but changes nothing
#
# It stops at the first error, and then says what the server runs now and how to go back. Every deploy adds one line to
# deploys.log in the project folder.
#
# Exit codes: 0 the version works, 1 a step failed, 2 the deploy did not start.

set -euo pipefail

# shellcheck source=/dev/null
source "$(dirname -- "${BASH_SOURCE[0]}")/common.sh"

HISTORY="$ROOT/deploys.log"
dry_run=false
version=    # empty for the newest one
problems=()
step=0
previous=   # the last version that worked
saved=      # the backup of this deploy

# title <text of the next step>
title() {
  step=$((step + 1))
  say "
[$step/6] $1"
}

run() {
  if $dry_run; then
    say "      $*"
  else
    "$@" < /dev/null
  fi
}

project() {
  git -C "$ROOT" "$@"
}

problem() {
  problems+=("$1")
}

check_server() {
  local answer

  # In a subshell, so that a dry run can go on.
  answer=$(check_setup 2>&1) || problem "${answer#ERROR: }"
  if answer=$(project status --porcelain 2>&1); then
    [[ -z $answer ]] || problem "The project folder has local changes. Undo them, or bring them to main first:
$answer"
  else
    problem "$answer"
  fi
  if [[ -n $version ]]; then
    if ! project merge-base --is-ancestor "$version" origin/main 2> /dev/null; then
      problem "'$version' is not a version of main."
    elif ! project cat-file -e "$version:scripts/healthcheck.sh" 2> /dev/null; then
      # Step 1 would delete the scripts that the later steps need.
      problem "'$version' is older than these scripts. Start it by hand: git checkout $version, then dc build and dc up -d."
    fi
  else
    answer=$(project branch --show-current 2>&1) || true
    [[ $answer == main ]] || problem "The project folder is on '${answer:-an older version}', not on main. Run: git checkout main"
  fi

  ((${#problems[@]} == 0)) || return 0
  if ! answer=$(dc config --quiet 2>&1); then
    problem "$answer"
    return 0
  fi
  answer=$(dc ps --services --status running 2>&1) || true
  grep -qx mysql <<< "$answer" \
    || problem 'MySQL does not run. For a new server see Docs/DEPLOYMENT.md, section 6, otherwise Docs/RUNBOOK.md.'
}

# remember <ok or failed>
remember() {
  printf '%s  %-6s  %s\n' "$(TZ=ICT-7 date '+%Y-%m-%d %H:%M')" "$1" "$(project log -1 --format='%h  %s')" >> "$HISTORY"
}

# After a failed deploy, the folder has another version than the one that worked. So the history counts, not the folder.
find_previous() {
  # The first line is the version from before the first deploy. It was started by hand, see Docs/DEPLOYMENT.md, section 6.
  [[ -s $HISTORY ]] || remember ok
  previous=$(awk '$3 == "ok" { commit = $4 } END { print commit }' "$HISTORY")
  previous=${previous:-$(project rev-parse --short HEAD)}
}

# Runs when a step fails or when somebody stops the script.
explain() {
  trap '' HUP INT TERM PIPE
  set +e
  say "
The deploy stopped at step $step."
  if ((step <= 1)); then
    say 'Nothing was changed. The shop runs the same version as before.'
    exit 1
  fi
  remember failed

  case $step in
    2 | 3)
      say 'The shop still runs the same version as before, and the database was not changed.
Solve the problem above and run the same command again.'
      ;;
    4)
      say "The shop still runs the same version as before, but a part of the tables can be new already.
Does it still work? Run this command, and open an order in the admin panel:
  $(script_text healthcheck.sh)
Yes: solve the problem above and run the deploy again. No: put the database back:
  $(script_text restore-db.sh) ${saved@Q}"
      ;;
    *)
      say "The tables are new, and the new version is started, maybe only in part. Look for the reason:
  $(dc_text) ps
  $(dc_text) logs --tail 50 php queue scheduler nginx"
      ;;
  esac

  if [[ $(project rev-parse HEAD) == "$(project rev-parse "$previous")" ]]; then
    say '
This version has worked before, so the reason is a setting or the server itself.'
  elif ((step < 5)); then
    say "
If this has to wait, go back to the last version that worked. Otherwise the next \"dc up -d\" starts the new one by accident:
  $(script_text deploy.sh) $previous"
  else
    say "
Back to the last version that worked:
  $(script_text deploy.sh) $previous
Only if that version has errors with the new tables, put the database back too. Orders from after the deploy are lost then:
  $(script_text restore-db.sh) ${saved@Q}"
  fi
  exit 1
}

main() {
  local argument text workers

  for argument in "$@"; do
    case $argument in
      --dry-run) dry_run=true ;;
      -*) fail "Unknown option $argument. Use: scripts/deploy.sh [--dry-run] [<commit>]" 2 ;;
      *) version=$argument ;;
    esac
  done

  check_server
  if ((${#problems[@]} > 0)); then
    for text in "${problems[@]}"; do say "PROBLEM: $text"; done
    $dry_run || fail 'The deploy did not start. Nothing was changed.' 2
  fi
  if $dry_run; then
    say "
Dry run: only the steps, nothing is changed. dc = $(dc_text)"
  else
    lock_server
    find_previous
    trap explain EXIT
    trap 'exit 129' HUP
    trap 'exit 130' INT
    trap 'exit 143' TERM
  fi

  if [[ -n $version ]]; then
    title "Get the version $version"
    run git -C "$ROOT" checkout --quiet --detach "$version"
  else
    title 'Get the newest version'
    run git -C "$ROOT" fetch --quiet origin main
    # A commit that exists only on this server was never reviewed.
    $dry_run || project merge-base --is-ancestor HEAD origin/main \
      || fail 'The branch main on this server has commits that are not on GitHub. To see them: git log origin/main..main'
    run git -C "$ROOT" merge --ff-only --quiet origin/main
  fi

  title 'Build the images. The one of nginx also builds the frontend'
  run dc build

  # As late as possible, because orders that are newer than the backup are lost when it is needed.
  title 'Save the database'
  if $dry_run; then
    run scripts/backup-db.sh
  else
    saved=$("$ROOT/scripts/backup-db.sh")
    say "$saved"
  fi

  # With the new code, while the old version still runs.
  title 'Change the tables'
  run dc run --rm -T php php artisan migrate --force

  # Each container makes its own config and route cache when it starts (docker/php/entrypoint.prod.sh). So all three start
  # again in any case. The queue worker is first, because the old one may not know the jobs of the new version. php is
  # alone, because the others need up to 70 seconds to stop, and without php the shop is closed. The last command is for
  # nginx. "--scale" keeps the number of queue workers, see Docs/DEPLOYMENT.md, section 8.
  title 'Start the new version'
  workers=$(dc ps --quiet queue 2> /dev/null | wc -l) || true
  ((workers > 0)) || workers=1
  # A start that was interrupted leaves unfinished containers behind, and the next start fails because of them. This
  # command only removes containers that do not run.
  run dc rm --force php queue scheduler nginx
  run dc up -d --wait --force-recreate --scale "queue=$workers" queue scheduler
  run dc up -d --wait --force-recreate php
  run dc up -d --wait --scale "queue=$workers"

  title 'Check the shop'
  run "$ROOT/scripts/healthcheck.sh" --wait 120

  if $dry_run; then
    ((${#problems[@]} == 0)) || fail 'A real deploy would not start, because of the problems at the top.' 2
    exit 0
  fi
  trap - EXIT HUP INT TERM
  remember ok
  say "
Done. The shop runs $(project log -1 --format='%h: %s')"
  [[ -z $version ]] || say 'For the next newer version, run first: git checkout main'
}

# Bash has read this whole file before main starts, so step 1 can replace it.
main "$@"
