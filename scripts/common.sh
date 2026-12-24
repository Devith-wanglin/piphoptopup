# shellcheck shell=bash
# Shared by the scripts in this folder. It is not a command of its own.

ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd)
ENV_FILE=${OPS_ENV_FILE:-$ROOT/.env.production}
COMPOSE_ARGS=(--env-file "$ENV_FILE" -f "${OPS_COMPOSE_FILE:-$ROOT/docker/docker-compose.prod.yml}")
export BACKUP_DIR=${BACKUP_DIR:-$HOME/backups}

# The same as the short name dc in Docs/DEPLOYMENT.md, but it works in every folder.
dc() {
  docker compose "${COMPOSE_ARGS[@]}" "$@"
}

# The next two are for commands in messages. Somebody can copy them, and they work in every folder.
dc_text() {
  printf 'docker compose'
  printf ' %q' "${COMPOSE_ARGS[@]}"
}

script_text() {
  printf '%q' "$ROOT/scripts/$1"
}

say() {
  printf '%s\n' "$*" >&2
}

# fail <message> [exit code]
fail() {
  say "ERROR: $1"
  exit "${2:-1}"
}

# Exit code 2 always means: nothing was done, because the command or the server is not ready.
check_setup() {
  command -v docker > /dev/null || fail 'Docker is not installed. See Docs/DEPLOYMENT.md, section 2.' 2
  [[ -r $ENV_FILE ]] || fail "$ENV_FILE is missing or cannot be read. See Docs/DEPLOYMENT.md, section 4." 2
  docker info > /dev/null 2>&1 || fail "Docker does not answer. Does it run, and is $(id -un) in the group docker?" 2
}

# A deploy and a restore must not stop and start the same containers at the same time.
lock_server() {
  exec {SERVER_LOCK}< "$ROOT/scripts"
  flock -n "$SERVER_LOCK" || fail 'Another deploy or restore is running.' 2
}

# Runs a MySQL program as root in the container of the database. The password stays in there: it is in no process list,
# no log and no output. That is why the shell in the container has to read it, and not this one.
in_mysql() {
  # shellcheck disable=SC2016
  dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" exec "$@"' sh "$@"
}

sql() {
  in_mysql mysql -u root --batch --skip-column-names -e "$1" < /dev/null
}

# The name goes into SQL and into file names, so it must not contain anything special.
database_name() {
  local name
  name=$(dc exec -T mysql printenv MYSQL_DATABASE < /dev/null) || return 1
  [[ $name =~ ^[A-Za-z0-9_-]+$ ]] && printf '%s\n' "$name"
}

# Prints how many tables a backup has. Fails when the file is damaged, not complete or not made for one database.
check_dump() {
  local count
  gzip -t -- "$1" || return 1
  # mysqldump writes this line at the very end, and only when nothing went wrong.
  if ! gzip -dc -- "$1" | tail -n 1 | grep -q '^-- Dump completed'; then
    say 'The end of the dump is missing.'
    return 1
  fi
  # Such a dump chooses the database itself, so it could overwrite another one than expected.
  if gzip -dc -- "$1" | grep -E '^(CREATE DATABASE|USE) ' >&2; then
    say 'The dump was made with --databases.'
    return 1
  fi
  if ! count=$(gzip -dc -- "$1" | grep -c '^CREATE TABLE '); then
    say 'There are no tables in the dump.'
    return 1
  fi
  printf '%s\n' "$count"
}
