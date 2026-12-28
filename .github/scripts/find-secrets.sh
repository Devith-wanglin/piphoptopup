#!/usr/bin/env bash
# Fails when a file that Git tracks in the current folder has text that looks like a secret.
# Test it with find-secrets-test.sh after a change.
set -euo pipefail

shapes=(
  -e '-----BEGIN [A-Z ]*PRIVATE KEY'
  -e 'base64:[A-Za-z0-9+/]{43}='                       # APP_KEY of Laravel
  -e 'eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.'  # JWT, for example BAKONG_TOKEN
  -e '[0-9]{8,10}:[A-Za-z0-9_-]{35}'                   # Telegram bot token
  -e 'gh[pousr]_[A-Za-z0-9]{36}'                       # GitHub token
  -e 'github_pat_[A-Za-z0-9_]{22}'
  -e 'AKIA[0-9A-Z]{16}'                                # AWS access key
  -e '(^|[^A-Za-z0-9_])sk_([a-z]+_)?[A-Za-z0-9-]{16}'     # Live key of Limblox
  -e '(^|[^A-Za-z0-9_])whsec_[A-Za-z0-9+/=_-]{24}'     # Webhook secret of Limblox
)

# git grep answers 1 when it finds nothing. Only that may pass: `[ $? -eq 1 ]` fails on every other error.
found=$(git grep -nIE "${shapes[@]}") || [ $? -eq 1 ]

# The keys of the other suppliers have no known shape. The example files must leave all keys empty.
filled=$(git grep -nIE '^[A-Z0-9_]*(TOKEN|SECRET|SECRET_KEY|API_KEY|APP_KEY|ACCESS_KEY|KEY_ID)=[^[:space:]]' -- '*.example') || [ $? -eq 1 ]

if [ -n "$found$filled" ]; then
  # File and line only, so that the secret is not copied into the log.
  printf '%s\n' "$found" "$filled" | cut -d: -f1,2
  echo "::error::The lines above look like secrets. See Docs/CONTRIBUTING.md, \"When guard fails\"."
  exit 1
fi
