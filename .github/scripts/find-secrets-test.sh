#!/usr/bin/env bash
# Checks find-secrets.sh: it must find every kind of secret, and leave ordinary documentation alone.
set -euo pipefail

script="$(cd "$(dirname "$0")" && pwd)/find-secrets.sh"
folder=$(mktemp -d)
trap 'rm -rf "$folder"' EXIT
cd "$folder"
git init --quiet

failed=0
# $1 = "found" or "clean", $2 = file name, $3 = text
expect() {
  rm -f a.md .env.example
  printf '%s\n' "$3" > "$2"
  git add --all 2> /dev/null
  result=clean
  output=$(bash "$script" 2>&1) || result=found
  if [ "$result" != "$1" ] || { [ "$1" = found ] && [[ "$output" != *"$2:1"* || "$output" == *"$3"* ]]; }; then
    echo "::error::find-secrets.sh: expected \"$1\" for: ${3:0:12}..."
    failed=1
  fi
}

# Invented values. They are put together here, because this file must not look like a secret itself.
x=Ab3dEf6hIj9kLm2nOp5qRs8tUv1wXy4zAb3dEf6hIj9
expect found a.md "-----BEGIN RSA ""PRIVATE KEY-----"
expect found a.md "APP_KEY=base64"":${x}="
expect found a.md "eyJ${x:0:12}.""eyJ${x:0:12}.${x}"
expect found a.md "bot 12345678"":${x:0:35}"
expect found a.md "ghp""_${x:0:36}"
expect found a.md "github""_pat_${x:0:22}"
expect found a.md "AKIA""ABCDEFGHIJKLMNOP"
expect found a.md "LIMBLOX_API_KEY=sk""_${x:0:32}"
expect found a.md "\`sk""_live_${x:0:24}\`"
expect found a.md "whsec""_${x:0:32}"
expect found .env.example "TOPIX_API_KEY=""abc"
expect found .env.example "ANAJAKPAY_SECRET_KEY=""abc"

expect clean a.md 'Live keys start with `sk_` and Sandbox keys with `lmbx_test_`.'
expect clean a.md 'Set LIMBLOX_API_KEY=sk_... or `sk_<your key>` in backend/.env.'
expect clean a.md 'The whole secret, whsec_ included, is the HMAC key. Tests use `whsec_test_limblox`.'
expect clean a.md "private const string LIMBLOX_KEY = 'sk_test_limblox_key';"
expect clean a.md 'SERVICE_MODE=live docker compose -f docker-compose.live.yml up -d'
expect clean a.md 'TOPIX_API_KEY=<from the owner>, TELEGRAM_BOT_TOKEN=123456:your-token'
expect clean a.md 'The function task_with_a_long_name_and_more is not a key.'
expect clean .env.example 'TOPIX_API_KEY='
expect clean .env.example '# TOPIX_API_KEY=... comes from the owner'

[ "$failed" -eq 0 ] && echo "find-secrets.sh finds every kind of secret and no documentation."
exit "$failed"
