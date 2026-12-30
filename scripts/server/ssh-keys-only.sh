#!/bin/bash
# From now on, only SSH keys open this server. Run it as root, after you have logged in as deploy with your key.
set -euo pipefail
file=/etc/ssh/sshd_config.d/00-topupkh.conf

if ! journalctl -u ssh --since '-1 day' --no-pager | grep 'Accepted publickey for deploy ' > /dev/null; then
  echo 'STOP: nobody has logged in as deploy with a key yet. Nothing was changed.'
  exit 1
fi
printf '%s\n' 'PasswordAuthentication no' 'KbdInteractiveAuthentication no' 'PermitRootLogin prohibit-password' > "$file"
if ! sshd -t; then
  rm "$file"
  echo 'STOP: sshd does not accept the new settings. Nothing was changed.'
  exit 1
fi
systemctl try-reload-or-restart ssh
sshd -T | grep -E '^(passwordauthentication|kbdinteractiveauthentication|permitrootlogin) '
