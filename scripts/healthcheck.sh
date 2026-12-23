#!/usr/bin/env bash
# Checks on the server whether the shop works. Docs/RUNBOOK.md says what to do when a part fails.
#
#   scripts/healthcheck.sh               shows every part
#   scripts/healthcheck.sh --quiet       shows only the parts that fail, for cron
#   scripts/healthcheck.sh --wait 120    tries again for up to 120 seconds, for example after a start
#
# Exit codes for cron and for a monitor. When more than one part fails, the first one of this list counts, because it is
# usually the reason for the others:
#   0   everything works
#   2   nothing was checked: a wrong option, no Docker, or no .env.production
#   3   MySQL does not answer
#   4   Redis does not answer
#   1   the site does not answer, or its answer is not 200
#   5   the queue worker or the scheduler does not work, so paid orders are not delivered or payments are not found
#
# Setting (environment variable):
#   HEALTHCHECK_URL   the address to ask, https://<DOMAIN of .env.production>/healthz by default

set -euo pipefail

# shellcheck source=/dev/null
source "$(dirname -- "${BASH_SOURCE[0]}")/common.sh"

# A part that hangs has failed. Without this limit, cron would start more and more checks.
ask() {
  timeout 20 docker compose "${COMPOSE_ARGS[@]}" "$@" < /dev/null 2>&1
}

ok() {
  printf 'ok    %-10s %s\n' "$1" "$2"
}

# The last line of an answer says what went wrong.
failed() {
  printf 'FAIL  %-10s %s\n' "$1" "$(tail -n 1 <<< "$2")"
}

check_all() {
  local url=$1 code=0 answer status running log searches failures

  # As the user of the app and not as root, so that a wrong password is found too.
  # shellcheck disable=SC2016
  if answer=$(ask exec -T mysql sh -c \
    'MYSQL_PWD="$MYSQL_PASSWORD" exec mysql -h 127.0.0.1 -u "$MYSQL_USER" -e "SELECT 1" "$MYSQL_DATABASE"'); then
    ok mysql 'answers'
  else
    failed mysql "${answer:-no answer}"
    code=3
  fi

  answer=$(ask exec -T redis redis-cli ping) || true
  if [[ $answer == PONG ]]; then
    ok redis 'answers'
  else
    failed redis "${answer:-no answer}"
    ((code)) || code=4
  fi

  # The same address as the customers use, so this also checks the name of the site, the certificate, Nginx and PHP. The
  # last line is the HTTP code. It is 000 when there was no answer, and then the reason is behind it.
  answer=$(curl -s --max-time 15 -w '\n%{http_code} %{errormsg}' "$url") || true
  status=${answer##*$'\n'}
  if [[ $status == '200 ' ]]; then
    ok site "$url"
  else
    # /healthz names the part that fails, in JSON. An error page of Nginx says nothing new.
    [[ $answer != '{'* ]] || status+=${answer%$'\n'*}
    failed site "$url: HTTP $status"
    ((code)) || code=1
  fi

  # /healthz does not know these two. In the log, every search for payments is DONE, and one that failed has a second line.
  running=$(ask ps --services --status running) || true
  log=$(ask logs --since 2m scheduler) || true
  searches=$(grep -c 'payments:poll-pending.* DONE' <<< "$log") || true
  failures=$(grep -c 'payments:poll-pending.* failed with' <<< "$log") || true
  if grep -qx queue <<< "$running"; then
    ok queue 'runs'
  else
    failed queue 'does not run: paid orders are not delivered'
    ((code)) || code=5
  fi
  if ! grep -qx scheduler <<< "$running"; then
    failed scheduler 'does not run: payments are not found'
    ((code)) || code=5
  elif ((searches <= failures)); then
    failed scheduler 'runs, but no search for payments has worked in the last 2 minutes'
    ((code)) || code=5
  else
    ok scheduler 'looks for payments'
  fi

  return "$code"
}

main() {
  local quiet=false seconds=0 url domain report code

  while (($# > 0)); do
    case $1 in
      --quiet) quiet=true ;;
      --wait)
        [[ ${2:-} =~ ^[0-9]{1,4}$ ]] || fail '--wait needs a number of seconds.' 2
        seconds=$2
        shift
        ;;
      *) fail "Unknown option $1. Use: scripts/healthcheck.sh [--quiet] [--wait <seconds>]" 2 ;;
    esac
    shift
  done
  check_setup

  # The file is only read and never executed, because a value can contain $ or spaces.
  domain=$(sed -n 's/^DOMAIN=//p' "$ENV_FILE" | tr -d "\"'\r")
  url=${HEALTHCHECK_URL:-https://$domain/healthz}
  [[ $url != https:///* ]] || fail "DOMAIN is empty in $ENV_FILE." 2

  while true; do
    code=0
    report=$(check_all "$url") || code=$?
    ((code == 0 || SECONDS >= seconds)) && break
    sleep 5
  done

  if $quiet; then
    report=$(grep '^FAIL' <<< "$report") || true
  fi
  [[ -z $report ]] || printf '%s\n' "$report"
  ((code == 0)) || say 'What to do: Docs/RUNBOOK.md'
  exit "$code"
}

main "$@"
