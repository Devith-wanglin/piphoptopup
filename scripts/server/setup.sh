#!/bin/bash
# The user deploy, the settings for a server with 1 CPU, the nightly backup and the renewal of the certificate.
# Run it as root: bash /var/www/piphoptopup/scripts/server/setup.sh
# It can run again, prints no secret, and does not stop the shop.
set -euo pipefail
project=/var/www/piphoptopup
files=$(cd "$(dirname "$0")" && pwd)

stop() {
  echo "STOP: $1"
  exit 1
}

[[ $(id -u) == 0 ]] || stop 'Run this as root.'
grep -qE '(ssh|ecdsa)-' /root/.ssh/authorized_keys 2> /dev/null || stop 'root has no SSH key, so nobody could log in as deploy.'

# No password: only the SSH keys of root open this user. It gets the key for GitHub too.
id deploy > /dev/null 2>&1 || adduser --disabled-password --gecos '' deploy > /dev/null
usermod -aG docker deploy
install -d -m 700 -o deploy -g deploy /home/deploy/.ssh
find /root/.ssh -maxdepth 1 -type f -exec install -m 600 -o deploy -g deploy {} /home/deploy/.ssh/ \;
[[ ! -f /home/deploy/.ssh/config ]] || sed -i 's#/root/#/home/deploy/#g' /home/deploy/.ssh/config
echo 'user deploy: ok'

install -m 755 "$files/dc" /usr/local/bin/dc
install -m 755 "$files/topup-backup" /usr/local/bin/topup-backup
install -m 644 "$files/topupkh.cron" /etc/cron.d/topupkh
chown -R deploy:deploy "$project"
chmod 600 "$project/.env.production"

# As deploy, because that is who uses all of this from now on. The errors stay hidden: they could quote a setting.
as_deploy() {
  runuser -u deploy -- env HOME=/home/deploy "$@"
}
as_deploy dc config --quiet > /dev/null 2>&1 || stop 'the Compose settings are not valid.'
echo "containers that deploy sees: $(as_deploy dc ps --quiet | wc -l) of 6"
as_deploy git -C "$project" fetch --quiet origin 2> /dev/null && echo 'GitHub: ok' || echo 'GitHub: deploy cannot read the repository'
if as_deploy dc ps --services --status running | grep -x mysql > /dev/null; then
  as_deploy topup-backup
else
  echo 'backup: run topup-backup after the first start'
fi
systemctl is-active --quiet cron && echo 'cron: ok' || echo 'cron: does not run'
