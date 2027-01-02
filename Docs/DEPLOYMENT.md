# DEPLOYMENT.md — Put TopUpKH on a Server

> One Linux server, Docker, HTTPS. Follow the steps from top to bottom.
> Nothing here deploys by itself. The files are only prepared.

**Two places:** the shop is on Vercel (`piphoptopup.com.de` and `www`). This server has the API and the admin panel (`api.piphoptopup.com.de`). In this guide, `<domain>` is the domain of this server.

**Before you start:** read the launch blockers in `PRD-Phase1-MLBB.md`. The most important one: the player lookup and the delivery need a real supplier. This guide uses Topix, which has MLBB, Free Fire and Robux. Robux Send can also come from Limblox (`ROBLOX_SUPPLIER_DRIVER=limblox`); see `Docs/integrations/limblox/09-topix-to-limblox-migration-plan.md` before you set it. In production the mock drivers are refused, so without the settings of a supplier the site opens, but every player check answers 503.

**Payments:** `BAKONG_DRIVER=real` asks the Bakong Open API. `BAKONG_DRIVER=anajakpay` uses AnajakPay instead (`API-CONTRACT.md` Section 4.4). Production uses AnajakPay, and ABA Pay is off. Some parts of `PRD-Phase1-MLBB.md` still describe the old plan (`BAKONG_DRIVER=bakong`). For the server, this guide is right.

| File | Purpose |
|---|---|
| `docker/docker-compose.prod.yml` | All production containers |
| `docker/nginx/production.conf`, `security-headers.conf`, `Dockerfile.prod` | HTTPS, React pages, the way to the API |
| `docker/php/Dockerfile.prod`, `entrypoint.prod.sh`, `production.ini`, `production-fpm.conf` | Laravel image for `php`, `queue` and `scheduler` |
| `.env.production.example` | Every setting, without secrets |

**Inventory System operations:** the safe rollout order, daily checks, incident recovery and architecture invariants are in [INVENTORY_SYSTEM_RUNBOOK.md](INVENTORY_SYSTEM_RUNBOOK.md). The short version is in Section 11 below.

---

## 1. What You Need

**Server (VPS)**

| | Minimum |
|---|---|
| CPU | 2 vCPU |
| Memory | 4 GB. The containers may use about 3 GB together. Our own server has 1 CPU and 1 GB, see step 13 |
| Disk | 40 GB SSD |
| System | Ubuntu 24.04 LTS, or another Linux that runs Docker |
| Place | Prefer Cambodia or Singapore, close to the customers |

- **Bakong may refuse servers outside Cambodia.** We could not confirm this. Ask NBC before you pay for a year, or rent the server for one month and run the check in step 7.
- Use a Linux disk. On a Windows drive, PHP starts so slowly that payments are found late.

**Accounts and keys**
- [ ] A domain name
- [ ] Bakong Open API token, the Bakong account that receives the money, and the shop name for the QR
- [ ] Only for AnajakPay instead of the token: Profile ID and Secret Key. The same Bakong account must be connected to the profile
- [ ] Telegram bot token and the ID of the admin chat. The admin must send the bot a message first
- [ ] Topix account with an API key, a webhook secret and a balance. The other suppliers are in `API-CONTRACT.md` Section 7.1
- [ ] Only for Robux Send with Limblox: a Limblox account with a live key (`LIMBLOX_API_KEY`, scopes `orders.read` and `orders.write`, spending cap), a webhook secret, and a balance. Limblox is not affiliated with Roblox, and the blockers in `Docs/integrations/limblox/10-unresolved-questions-and-risks.md` must be answered first
- [ ] A place outside the server for the backups, for example an S3 bucket or Google Drive

---

## 2. Prepare the Server

Log in as root once:
```bash
apt update && apt upgrade -y
apt install -y git ufw
curl -fsSL https://get.docker.com | sh

# A user for the daily work
adduser deploy
usermod -aG docker deploy

# Only SSH, HTTP and HTTPS are open
ufw allow OpenSSH
ufw allow 80/tcp
ufw allow 443/tcp
ufw enable
```
- Copy your SSH key to the user `deploy` (`ssh-copy-id deploy@<server IP>`). Test the login, and only then switch off the password login: `PasswordAuthentication no` in `/etc/ssh/sshd_config`.
- A user in the group `docker` can do everything root can. Protect this account like root.
- Docker opens published ports past `ufw`. That is why `docker-compose.prod.yml` publishes only 80 and 443. Never publish the ports of MySQL or Redis.

---

## 3. Domain and DNS

At your domain company, create these records. At Cloudflare, set all of them to "DNS only".

| Type | Name | Value |
|---|---|---|
| `A` | `api` | The IPv4 address of the server |
| What Vercel shows | `@` and `www` | The shop on Vercel |

Wait until it works. This must print the address of the server:
```bash
getent hosts api.piphoptopup.com.de
```
Do not create an `AAAA` record (IPv6). Docker passes IPv6 visitors on with its own address, so all of them would share one rate limit.

**The shop on Vercel:** Root Directory `frontend`, and the environment variables `VITE_API_BASE_URL=https://api.piphoptopup.com.de/api` and `VITE_SUPPORT_URL`. They are built into the pages, so a change needs a new deployment. Without `VITE_SUPPORT_URL`, the shop uses `https://t.me/devith_virgo`. `frontend/vercel.json` opens the app for every address and sends the same security headers as Nginx here. Its CSP names the domain of the API: without it, the browser blocks every request of the shop.

---

## 4. Get the Code and Fill In the Settings

As `deploy`:
```bash
git clone https://github.com/Devith-wanglin/piphoptopup.git
cd piphoptopup
cp .env.production.example .env.production
chmod 600 .env.production
nano .env.production
```
Make the secrets like this, one new value for each:
```bash
echo "base64:$(openssl rand -base64 32)"   # APP_KEY
openssl rand -hex 24                       # DB_PASSWORD, DB_ROOT_PASSWORD, REDIS_PASSWORD
openssl rand -base64 18                    # ADMIN_INITIAL_PASSWORD
```

| Key | Value |
|---|---|
| `DOMAIN`, `APP_URL` | `api.piphoptopup.com.de` and `https://api.piphoptopup.com.de` |
| `SERVICE_MODE` | Leave `live`. With `mock`, the app does not start next to a real driver |
| `SANCTUM_STATEFUL_DOMAINS`, `CORS_ALLOWED_ORIGINS`, `SESSION_DOMAIN` | Leave the domains of the shop as they are in the template. Without the first two, the shop cannot log in or read the API. Without `SESSION_DOMAIN`, every order answers 419 |
| `APP_KEY` | Keep a copy in your password manager. Encrypted data, such as gift card codes, cannot be read without it |
| `APP_ENV`, `APP_DEBUG` | Leave `production` and `false`. The app also switches debug mode off by itself in production |
| `QUEUE_CONNECTION`, `CACHE_STORE` | Leave both `redis`. They must be paired: the cache remembers which alerts are in the queue. With the queue in the database and the cache in Redis, a crash can lose an alert about a paid order, and nobody hears about it |
| `VITE_SUPPORT_URL` | The support link, `https://t.me/devith_virgo`. It is also the default when the key is empty, here and on Vercel. The refund policy names the same account (`km.support.refundPolicy`), so change both |
| `BAKONG_*` | Token, account and shop name |
| `ANAJAKPAY_*` | Only with `BAKONG_DRIVER=anajakpay`. `ANAJAKPAY_API_KEY` is the Profile ID. `BAKONG_ACCOUNT_ID` is needed too |
| `ABA_DRIVER` | `payway` for ABA Pay, or empty to turn it off. Read `API-CONTRACT.md` Section 4.6 first: no payment was made yet |
| `PAYWAY_BASE_URL` | Leave `https://checkout.payway.com.kh`. With the sandbox, production does not offer ABA Pay |
| `PAYWAY_MERCHANT_ID`, `PAYWAY_API_KEY` | From ABA Bank, for the real address. Those of the sandbox are other ones. While one is empty, customers can only choose the Bakong KHQR |
| `PAYWAY_CALLBACK_URL`, `PAYWAY_SUCCESS_URL` | `https://<domain>/api/webhooks/payway` and `https://piphoptopup.com.de/orders` |
| `TOPIX_API_KEY`, `TOPIX_WEBHOOK_SECRET` | From the Config tab of the Topix account |
| `TOPIX_ORIGIN` | `https://` and a domain that is registered in the same tab |
| `ROBLOX_SUPPLIER_DRIVER` | Who sends Robux Send: `topix` or `limblox`. The template has `limblox`, together with `ROBLOX_LOOKUP_DRIVER=roblox`. See the migration plan in `Docs/integrations/limblox/09`. Empty means `SUPPLIER_DRIVER` |
| `ROBLOX_LOOKUP_DRIVER` | `topix` with Topix. Set `roblox` together with `ROBLOX_SUPPLIER_DRIVER=limblox`: Limblox checks the recipient with a quote before the payment |
| `LIMBLOX_BASE_URL`, `LIMBLOX_API_KEY`, `LIMBLOX_WEBHOOK_SECRET` | Only for Limblox. Default address `https://limblox.com/api/v1`. The key stays on the server. Do not send an `Origin` header to Limblox |
| `GAMECORE_ENABLED`, `GAMECORE_BASE_URL`, `GAMECORE_API_KEY` | Nexus (`nexus.amadeustech.dev`): Roblox gift cards, and Robux while Limblox cannot send them. `false` buys nothing new there. The key is the whole shop token. See "Start Nexus" below |
| `ROBLOX_STOCK_GROUP_URL` | Only for Robux: link to the group where customers read when they are back in stock. Without it, the page shows no link |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_ADMIN_CHAT_ID` | Without them, every alert fails and nobody hears about paid orders with a problem |
| `TELEGRAM_ORDER_ALERTS_ENABLED` | `true` sends a message for every paid and every delivered order. A failed delivery is always reported |

**In the Config tab at Topix,** enter the domain of `TOPIX_ORIGIN`, the IP address of this server, and this webhook address: `https://<domain>/api/webhooks/topix`. Topix refuses requests from any other address with 403.

**In the portal of AnajakPay,** enter this webhook address: `https://<domain>/api/webhooks/anajakpay`. Without it, payments are still found, but a customer who has closed the page waits up to 10 seconds longer.

**For ABA Pay, ask ABA PayWay** (checklist: [aba-payway-onboarding.md](aba-payway-onboarding.md)) to put the domain of both `PAYWAY_*_URL` addresses into the whitelist of the merchant profile, and to enable ABA Pay with the link to the app (`abapay_khqr_deeplink`). Without that, PayWay refuses every payment: code 6 or 81 for the domain, code 23 for the payment option.

**On the Developer page of Limblox** (only with `ROBLOX_SUPPLIER_DRIVER=limblox`), create a webhook endpoint for `https://<domain>/api/webhooks/limblox` with the five order events, and put its signing secret into `LIMBLOX_WEBHOOK_SECRET`. Without the webhook, results still arrive, about a minute after the payment.

- `.env.production` is ignored by git. Never commit it.
- The database passwords are only used when the database is created for the first time.

Every command from here on runs in the folder `docker/` and starts with the same long part. Make a short name for it:
```bash
cd docker
echo "alias dc='docker compose --env-file ../.env.production -f docker-compose.prod.yml'" >> ~/.bashrc
source ~/.bashrc
dc config --quiet && echo "settings are complete"
```
When a required value is missing, this command names it.

---

## 5. HTTPS Certificate

Nginx does not start without a certificate, so get it first. Port 80 must be free, and the DNS record from step 3 must work.
```bash
dc run --rm -p 80:80 certbot certonly --standalone \
  -d api.piphoptopup.com.de --email you@example.com --agree-tos --no-eff-email
```
Try it with `--dry-run` first. Let's Encrypt blocks a domain for some time after too many failed tries.

**Renewal:** a certificate is valid for 90 days. Open `crontab -e` as `deploy` and add this line. It asks every night, and certbot only renews when less than 30 days are left.
```cron
15 3 * * * cd ~/piphoptopup/docker && docker compose --env-file ../.env.production -f docker-compose.prod.yml run --rm -T certbot renew --webroot -w /var/www/certbot --quiet && docker compose --env-file ../.env.production -f docker-compose.prod.yml exec -T nginx nginx -s reload
```

**With Cloudflare in front:** set the SSL mode to "Full (strict)" and keep the certificate above. Then all visitors reach Nginx with an address of Cloudflare and would share one rate limit. Add the address ranges from https://www.cloudflare.com/ips/ to the HTTPS server in `docker/nginx/production.conf` and build again:
```nginx
set_real_ip_from 173.245.48.0/20;   # one line per range
real_ip_header CF-Connecting-IP;
```

---

## 6. First Start

```bash
# Build the images (5 to 10 minutes the first time), then start only the database and Redis
dc build
dc up -d --wait mysql redis

# Create the tables, then the first admin, the games and the packages
dc run --rm php php artisan migrate --force
dc run --rm php php artisan db:seed --force

# Start everything
dc up -d
dc ps
```
All containers must be `running`, and `nginx`, `php`, `mysql` and `redis` must be `healthy`.

**What `db:seed` does in production**

| Seeder | Effect | Again later? |
|---|---|---|
| `AdminUserSeeder` | Creates `admin@topupkh.com` with `ADMIN_INITIAL_PASSWORD`. Without at least 12 characters, it stops with an error. It never changes an existing admin | Safe |
| `GameSeeder` | Creates the games | Careful: it makes every game active again |
| `PackageSeeder` | Creates the packages with **placeholder prices**. It never changes an existing package | Safe |

**The packages of Topix** are not part of it. This asks Topix what it sells, and adds a package for each product. **All of them are on sale right after it.** Every package that Topix cannot deliver is switched off, such as the ones with placeholder prices:
```bash
dc exec php php artisan db:seed --class=TopixPackageSeeder --force
```
You can run it again when Topix has new products. It keeps your prices, what you have switched off stays off, and a paused sale stays paused. After an update from a version before 25 December 2026, run it once: it also adds the Roblox gift cards. While `ROBLOX_SUPPLIER_DRIVER` is `limblox`, the seeder leaves `robux_viaid` packages as they are.

**Robux Send with Limblox:** so a new database has no `robux_viaid` package, and customers read that Robux are out of stock. Add them once with the list of Topix. Limblox still delivers them:
```bash
dc run --rm -e ROBLOX_SUPPLIER_DRIVER=topix php php artisan db:seed --class=TopixPackageSeeder --force
```
The prices are those of Topix plus `SUPPLIER_MARKUP_PERCENT`, so compare them with Limblox at once. An order is refused before the payment when the quote of Limblox is above the sell price.

**Robux by Group Payout and Gamepass:** both routes are stopped after the migration. Set their prices and start them on `/admin/packages?game=roblox`, see `INVENTORY_SYSTEM_RUNBOOK.md`, section 5.9. They need `ROBLOX_SUPPLIER_DRIVER=limblox` and `ROBLOX_LOOKUP_DRIVER=roblox`, and the stock checks (`INVENTORY_SYNC_ENABLED=true`) to show live numbers.

**Start Nexus** (`GAMECORE_*`: gift cards, and the fallback for Instant Transfer). Nothing of it is sold before the last step:
1. In the Control Panel of Nexus (`https://nexus.amadeustech.dev`): add money, copy the whole shop token (`<shop id>:<token>`), and enter the webhook address `https://<API domain>/api/webhooks/gamecore`. Nexus does not take the address from us.
2. In `.env.production`: `GAMECORE_ENABLED=true`, `GAMECORE_API_KEY=<shop id>:<token>` and `INVENTORY_SYNC_ENABLED=true`. `NEXUS_API_KEY` belongs to another company, so never put this token there.
3. Update one service after the other, and never run a plain `dc up -d` for this: `dc up -d --no-deps queue`, then `dc up -d --no-deps scheduler`, then `dc up -d --no-deps --wait php`.
4. `dc exec php php artisan gamecore:sync-catalog` shows every product. It orders nothing. Compare the product IDs with those in the Control Panel.
5. Look at `/admin/suppliers`. The balance of Nexus comes by itself within 5 minutes.
6. On `/admin/packages?game=roblox`, link the products, set the prices and start **one** cheap product. Buy it yourself, and compare the time and the price with the page.

To stop it: pause the products there, or set `GAMECORE_ENABLED=false`. Orders that Nexus already has are still finished.

**Right after the first start**
1. Log in at `https://<domain>/admin`. The admin panel also opens on the domain of the shop, but a trusted device is only remembered here.
2. Check the names and prices of the packages, and switch off what you do not want to sell. If you do not sell Robux yet, press `ផ្អាកលក់` on `/admin/packages?game=roblox`. Read "Robux Send" in `PRD-Phase3-Roblox.md` first.
3. Remove the value of `ADMIN_INITIAL_PASSWORD` from `.env.production` and run `dc up -d`.
4. To change the admin password, see "First admin in production" in `ARCHITECTURE.md` Section 11. Open the console with `dc exec php php artisan tinker`.

---

## 7. Check Before You Open the Shop

```bash
curl -s https://api.piphoptopup.com.de/healthz
# {"status":"ok","checks":{"database":"ok","redis":"ok"}}

curl -sI http://api.piphoptopup.com.de | head -3          # 301 to https
curl -sI https://api.piphoptopup.com.de/admin/orders      # 200, with Strict-Transport-Security

# The shop may read the API, and it can read its CSRF token. This must print three lines
curl -si -H 'Origin: https://www.piphoptopup.com.de' https://api.piphoptopup.com.de/sanctum/csrf-cookie \
  | grep -ioE 'access-control-allow-origin: https://www.*|XSRF-TOKEN|domain=\.piphoptopup\.com\.de' | sort -u

# Payments: asks about a new, unpaid QR. It costs nothing and saves nothing here.
# AnajakPay lists it as an open payment of 0.03 USD, which nobody pays
dc exec php php artisan payments:check-gateway

# Topix: balance and one player check. It orders nothing
dc exec php php artisan topix:check --userid=<your MLBB ID> --serverid=<your zone>

# payments:poll-pending and topix:poll-pending must both run every 10 seconds
dc logs --since 2m scheduler
```
- `payments:check-gateway` must say `OK: driver real` or `OK: driver anajakpay`. "Rejected the token" means that the token is wrong or expired, or that NBC does not accept the address of this server.
- For ABA Pay, run `payments:check-gateway --aba`. It must end with `OK: driver payway`. "PAYWAY_MERCHANT_ID is not set" or "PAYWAY_API_KEY is not set" means that ABA Pay is off and customers can only choose the Bakong KHQR. That is right until ABA Bank has sent the keys. "Wrong hash" means that the key does not belong to `PAYWAY_MERCHANT_ID` or to this address. PayWay gets an open payment of 0.03 USD, which nobody pays.
- For AnajakPay, "Merchant Profile Not Found" means that `ANAJAKPAY_API_KEY` is not the Profile ID. "BAKONG_ACCOUNT_ID is another account" means that customers would pay into another account than the one in `.env.production`: correct one of the two.
- `topix:check` must show the balance and the name of the player. When it fails, "status 401" means that the key is wrong. "status 403" means that the domain or the IP address is missing in the Config tab, or that the account is not active.
- Then do one real order with a cheap package and your own money. Check that the order becomes `paid`, that it is delivered, and that the money arrived in the Bakong account. Do the same once with ABA Pay before customers can choose it: the money must arrive in the account of our merchant profile at PayWay.
- Look at the log after this order: a `topix.report` with the source `webhook` means that the webhook works. When all of them have the source `polling`, orders are still delivered, but this gets slow with many orders at once. So check the webhook address and `TOPIX_WEBHOOK_SECRET`.
- For Robux with Limblox, test the key first with a read-only line: `dc exec php sh -c 'curl -s -H "Authorization: Bearer $LIMBLOX_API_KEY" https://limblox.com/api/v1/balance'`. It shows the balance and the remaining daily budget. Then one small real order (`10` to `100` Robux) by the owner: the order becomes `completed` about 1 to 1.5 minutes after the payment, the Robux are in the Roblox account at once, and the admin chat gets `DELIVERED` with supplier `limblox`. A wrong key shows `INVALID_KEY` in the log and an alert `SupplierAccessDenied`.
- The admin chat must get two messages about this order: `PAID` and `DELIVERED`.

---

## 8. Queue Worker and Scheduler

Both run as containers, and Docker does what Supervisor would do: it starts them with the server and starts them again after a crash (`restart: unless-stopped`).

| Container | Command | Without it |
|---|---|---|
| `queue` | `php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1 --max-time=3600` | Paid orders are not delivered, and no alert is sent |
| `scheduler` | `php artisan schedule:work` | A payment is only found while the customer has the page of the order open, and nobody asks Topix when a webhook is missing. If it is down for more than 24 hours after an order expired, a payment of that order is never found |

- `queue` stops once per hour on purpose, to give memory back. Docker starts it again at once.
- **Run exactly one queue worker.** Never scale the `queue` container, and never start a second worker next to it. While the first worker gives up on an order during an outage of the queue, a second one can take another job of the same order. The lock of the order drops that job, and then the alert about a paid order can be lost. Never run two schedulers either.
- Never add a cron job for `schedule:run` next to the scheduler container.

**Without Docker** (PHP directly on the server), use Supervisor for both, in `/etc/supervisor/conf.d/topupkh.conf`:
```ini
[program:topupkh-queue]
command=php /var/www/backend/artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=70
redirect_stderr=true
stdout_logfile=/var/log/topupkh-queue.log

[program:topupkh-scheduler]
command=sh -c "php /var/www/backend/artisan schedule:clear-cache; exec php /var/www/backend/artisan schedule:work"
user=www-data
autostart=true
autorestart=true
stopwaitsecs=60
redirect_stderr=true
stdout_logfile=/var/log/topupkh-scheduler.log
```
Then run `supervisorctl reread && supervisorctl update`. Do not add a cron job for `schedule:run` as well, or the payment check runs twice.

---

## 9. Backups

The database holds the orders and the payments. Save it every day, and keep a copy outside the server.

Create `~/backup.sh` and make it executable (`chmod 700 ~/backup.sh`):
```bash
#!/bin/bash
set -euo pipefail
umask 077
cd ~/piphoptopup/docker
DIR=~/backups; FILE="$DIR/topupkh-$(date +%F-%H%M).sql.gz"
mkdir -p "$DIR"

docker compose --env-file ../.env.production -f docker-compose.prod.yml exec -T mysql \
  sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysqldump -u root --single-transaction --routines "$MYSQL_DATABASE"' \
  | gzip > "$FILE.part"
mv "$FILE.part" "$FILE"

# Copy to a place outside the server. Set it up once with: rclone config
rclone copy "$FILE" offsite:topupkh-backups

# Keep 14 days on the server
find "$DIR" -name 'topupkh-*.sql.gz' -mtime +14 -delete
```
Every night at 02:00 in Cambodia, when the clock of the server runs in UTC (`crontab -e`):
```cron
0 19 * * * ~/backup.sh || echo "TopUpKH backup failed" >&2
```
- **Also save `APP_KEY`**, in your password manager and never next to the backup. Encrypted columns cannot be read without it.
- The dump contains player IDs, payments and the hash of the admin password. Use a private bucket, and let it delete files after some months.
- The log file is the only record of who settled an order by hand. Save it too, once per week: `dc cp php:/var/www/backend/storage/logs ~/backups/logs`.

**Test the backup once per month.** This restores it into a second database and does not touch the real one:
```bash
dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -u root -e "CREATE DATABASE restore_test"'
gunzip -c ~/backups/<file>.sql.gz | dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -u root restore_test'
dc exec -T mysql sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -u root -e "SELECT COUNT(*), MAX(created_at) FROM restore_test.orders; DROP DATABASE restore_test"'
```

---

## 10. Monitoring

| Address | Says |
|---|---|
| `GET /healthz` | 200 when the database and Redis work, otherwise 503. The body names the part that fails |
| `GET /up` | 200 when Laravel starts. It does not check the database |

- Let a service outside the server ask `https://<domain>/healthz` every minute and tell you when the answer is not 200, for example UptimeRobot or Better Stack.
- `/healthz` does not know whether the scheduler and the worker run. Look at them with the commands below, above all after a deploy.
- Telegram tells the admin about every paid and every delivered order, orders in manual review, orders that Topix or Limblox could not deliver, a low balance at Topix or Limblox, wrong or late payments, and a payment gateway that is down or rejects our keys.

```bash
dc ps                                            # state of all containers
dc logs -f --tail 50 queue                       # deliveries and alerts
dc exec php php artisan queue:failed             # failed jobs
dc exec php tail -f storage/logs/laravel-$(date -u +%F).log
docker stats --no-stream                         # memory and CPU
df -h /                                          # disk
```

**Things with an end date** — put them in your calendar:
- [ ] Bakong token: about 90 days. After that, no payment is found. Renew it one week before
- [ ] Domain name and server: yearly
- [ ] HTTPS certificate: renews itself, but check once that the cron job works: `dc run --rm certbot renew --dry-run --webroot -w /var/www/certbot`

---

## 11. Update to a New Version

```bash
cd ~/piphoptopup && git pull
~/backup.sh
cd docker
dc build
dc run --rm php php artisan migrate --force
dc up -d
curl -s https://api.piphoptopup.com.de/healthz
```

**Inventory System flags and safe rollout order (Phases 3–7)**

The full operator guide is [INVENTORY_SYSTEM_RUNBOOK.md](INVENTORY_SYSTEM_RUNBOOK.md). Start every deployment with the safe defaults: `INVENTORY_SYNC_ENABLED=false`, `INVENTORY_GUARD=off`, `INVENTORY_ROUTING_ENABLED=false`, `INVENTORY_ALERT_COOLDOWN_MINUTES=60`, `INVENTORY_STUCK_ORDER_MINUTES=25`. Turn the features on one at a time, in this order, and verify each step before the next.

1. **Deploy migrations with safe defaults.** Run `dc run --rm php php artisan migrate --force`. On a database from before 29 December 2026, also run `dc exec php php artisan inventory:map-packages` once. Check `.env.production` has the three flags at safe values and run `dc up -d`.
2. **Verify supplier mappings.** Log in at `https://<domain>/admin/suppliers` (`អ្នកផ្គត់ផ្គង់`). Every package on sale needs a verified mapping (`បានផ្ទៀងផ្ទាត់`) to the right Topix or LimbLox product/SKU, and its stock data should be fresh. Fix unverified or disabled mappings first; they block packages when the guard is enforced.
3. **Enable stock sync and verify monitoring and alerts.** Set `INVENTORY_SYNC_ENABLED=true` in `.env.production` and run `dc up -d`. Check `/admin/inventory` (`ពិនិត្យស្តុក`) shows fresh supplier health and data (Topix checks every 30 minutes, fresh for 90; LimbLox every minute, fresh for 5), `/admin/inventory/history` (`ប្រវត្តិស្តុក`) has observations, and `/admin/alerts` (`ការជូនដំណឹង`) works. Verify the scheduler with `dc exec php php artisan schedule:list` (look for `inventory:dispatch-due`, `alerts:sweep`, `alerts:check-stuck-orders`, `payments:poll-pending`, `topix:poll-pending`) and the single queue worker with `dc ps` and `dc logs queue`. Check the outbox and stuck orders at once with `dc exec php php artisan alerts:sweep` and `dc exec php php artisan alerts:check-stuck-orders`. A failed Telegram message stays in `notification_deliveries` as `FAILED` and is retried.
4. **Roll out the customer guard.** Keep `INVENTORY_SYNC_ENABLED=true`. Set `INVENTORY_GUARD=log`, run `dc up -d`, and inspect `dc exec php grep inventory.guard storage/logs/laravel-$(date -u +%F).log` for `stage`, `action: would_block` and `reason`. Nothing is blocked in `log` mode. When the log looks right, set `INVENTORY_GUARD=enforce` and run `dc up -d`. A package missing from a fresh Topix price list answers 409 `OUT_OF_STOCK`; stale or failed data and unverified or disabled mappings answer 503 `SUPPLIER_CHECK_UNAVAILABLE`. Roll back immediately with `INVENTORY_GUARD=off` and `dc up -d`.
5. **Owner and 2FA, then routing (D5).** Keep `INVENTORY_ROUTING_ENABLED=false` until all of these are done:
   1. `dc exec php php artisan admin:owner <owner-email>`
   2. `dc exec php php artisan admin:two-factor-setup <owner-email>` — add the printed secret or `otpauth://` URI to an authenticator app. The secret is shown once; never paste it into chat or logs.
   3. `dc exec php php artisan admin:two-factor-confirm <owner-email> <6-digit-code>`
   4. Sign out of `/admin` and sign in again as the owner with the code in the `លេខកូដ 2FA (បើបានបើក)` field. While the flag is still off, the routing panel answers 403 `ROUTING_DISABLED`; that is expected.
   5. Set `INVENTORY_ROUTING_ENABLED=true` in `.env.production` and run `dc up -d`. Open `/admin/orders/{id}` (`ការបញ្ជាទិញ`) for an eligible paid order and check the manual routing panel (`ជ្រើសរើសអ្នកផ្គត់ផ្គង់ដោយដៃ`) loads without a 403. Roll back with `INVENTORY_ROUTING_ENABLED=false` and `dc up -d`. There is no automatic failover: an order goes to one supplier only, and a `reconciliation_required` decision must be checked with the supplier portal before any manual action.
- **CI:** `.github/workflows/backend.yml` runs the SQLite suite, migrations, `/healthz` and Pint, and the MySQL 8 + Redis concurrency suite (stock sync, sellability, alert outbox, Action Center, supplier mapping and routing race tests) so those tests no longer run only by hand.

- After an update from a version before 29 December 2026, run `dc exec php php artisan inventory:map-packages` once. It links the packages to the products of Topix and LimbLox for `/admin/suppliers`. It asks no supplier and changes nothing for customers.
- Stock Monitoring (Phase 3) needs the migrations of 28 December 2026 and `INVENTORY_SYNC_ENABLED=true` in `.env.production` for automatic checks. Without it, the admin presses "ពិនិត្យឥឡូវនេះ" by hand. The scheduler only queues jobs on `low`; the one queue worker takes them after paid orders and alerts.
- Customer out-of-stock protection (Phase 4) is off until `INVENTORY_GUARD` changes:
  1. Keep `INVENTORY_SYNC_ENABLED=true`, so the stock data is fresh.
  2. Verify the mappings of the packages on sale in `/admin/suppliers`. An unverified mapping blocks the package when the guard is enforced.
  3. Set `INVENTORY_GUARD=log`, run `dc up -d`, and look for `inventory.guard` in the log (`stage`, `action: would_block`, `reason`). Nothing is blocked in this mode.
  4. When the log looks right, set `INVENTORY_GUARD=enforce` and run `dc up -d`. To roll back, set `off` and run `dc up -d` again.
- Durable alerts (Phase 5) need the migrations of 28 December 2026. The scheduler runs `alerts:sweep` and `alerts:check-stuck-orders` every minute; the existing one queue worker sends the Telegram messages on `default`. Nothing else is needed. `INVENTORY_ALERT_COOLDOWN_MINUTES` (default 60) and `INVENTORY_STUCK_ORDER_MINUTES` (default 25) change the reminder time and the stuck-order limit. A failed Telegram message stays in `notification_deliveries` as `FAILED` and is tried again until it is delivered.
- Action Center (Phase 6) only needs the migration `admin_issue_notes`. No new setting, no new worker.
- Manual-first supplier routing (Phase 7) needs the two migrations of 29 December 2026 (`users` owner and 2FA columns, `supplier_routing_decisions`). Keep `INVENTORY_ROUTING_ENABLED=false` until the owner has 2FA:
  1. `dc exec php php artisan admin:owner <owner-email>`
  2. `dc exec php php artisan admin:two-factor-setup <owner-email>` and add the printed secret or `otpauth://` link to an authenticator app (the secret is shown once; do not paste it in chat or logs).
  3. `dc exec php php artisan admin:two-factor-confirm <owner-email> <6-digit-code>`.
  4. Set `INVENTORY_ROUTING_ENABLED=true` in `.env.production` and run `dc up -d`; the owner signs in again with a 2FA code. Roll back with `false`.
  Trusted devices of admins need the migration `trusted_devices` and no setting. The owner must enter a 2FA code at the login to route orders, also on a trusted device.
  No automatic failover exists. A decision that is `reconciliation_required` means the supplier may have the order: check the supplier portal before anything else; the app does not retry it.
- ABA Pay with ABA PayWay (30 December 2026) needs the migration for `orders.payment_deeplink`, which `migrate --force` runs, and the settings `ABA_DRIVER` and `PAYWAY_*`. Without the settings, customers can only choose the Bakong KHQR. The settings `ANAJAKPAY_ABA_*` are not read any more, so remove them.
- The site is away for some seconds while the containers change. A running delivery gets 70 seconds to finish.
- Orders are safe during the change: payments of the last minutes are found when the scheduler runs again.

**Back to the version before:** `git checkout <old commit>`, then `dc build && dc up -d`. The old code must still work with the new tables. If it does not, restore the backup from before the update.

**Change a setting:** edit `.env.production`, then run `dc up -d`. It starts the containers again that use the setting. `VITE_SUPPORT_URL` is built into the pages and needs `dc build nginx` first.

**Stop new orders at once:** set `BAKONG_DRIVER=mock` and run `dc up -d`. New orders answer 503, and open orders are still checked and delivered. Never use `SERVICE_MODE=mock` for this: the app would not start, and customers who have paid would get nothing.

---

## 12. When Something Does Not Work

| Problem | Look here |
|---|---|
| `nginx` restarts again and again | `dc logs nginx`. Usually the certificate is missing (step 5), or `DOMAIN` is not the name in the certificate |
| "Set DOMAIN in .env.production" | The option `--env-file ../.env.production` is missing. Use the alias `dc` |
| 502 Bad Gateway | `dc ps php` and `dc logs php` |
| The shop shows no games | `VITE_API_BASE_URL` is missing on Vercel, or the domain of the shop is not in `CORS_ALLOWED_ORIGINS`. Run the check of the shop in step 7 |
| Every order on the shop answers 419 | `SESSION_DOMAIN` is not `.piphoptopup.com.de` |
| Every player check answers 503 | The lookup driver is `mock`, or a setting of the supplier is missing or wrong. Run `topix:check` |
| Only the check of Roblox accounts answers 503, for a moment | Roblox allows about 30 new accounts per minute for one server. It works again in the next minute |
| Customers read that Robux are out of stock | Somebody has paused the sale, or no `robux_viaid:` package is active. Press `បើកលក់វិញ` on `/admin/packages?game=roblox`. Without this button, there is no package yet: see "Robux Send with Limblox" in step 6 |
| New orders answer 503 `DELIVERY_UNAVAILABLE` | `dc exec php grep SupplierException storage/logs/laravel-$(date -u +%F).log`. The reason is there: an SKU that the supplier does not know, a balance or a price that is too low, or a missing key. With Limblox also: no Instant stock (`no_stock`), an amount above the current maximum (`above_maximum`), the quote above our sell price, or `LIMBLOX_API_KEY` missing |
| Robux orders answer 422 `ACCOUNT_NOT_ELIGIBLE` or `ACCOUNT_RECEIVE_LIMIT` | With Limblox: the quote of `GET /instant/quote` says the account has not done Roblox's one-time age check, or has reached Roblox's receive limit for this amount. Nothing was charged. The customer can try with another account or wait |
| Paid Robux orders with Limblox stay `processing` | The job asks `GET /orders/{id}` after 60 seconds and then 60, 60, 120, 300, 300, 300 seconds. After 20 minutes the order goes to `manual_review` (`delivery_unclear`) and the admin chat gets `DELIVERY UNCLEAR`. Look at the order at Limblox first and never place a replacement order (`Docs/integrations/limblox/05-payment-to-fulfillment-workflow.md`, section 12) |
| Routing panel answers 403 `ROUTING_OWNER_ONLY` / `ROUTING_2FA_REQUIRED` / `ROUTING_DISABLED` | Only the owner with a verified 2FA login may route, and `INVENTORY_ROUTING_ENABLED=true` must be set. Run the Phase 7 steps of Section 11; sign out and in again with a 2FA code |
| A routing decision says `reconciliation_required` | The supplier was claimed and the answer was not clear. Do not approve again and do not send a replacement. Check the supplier portal, then settle the order by hand with a note (5.4) |
| Paid orders stay `processing` | Topix has them. `topix:poll-pending` asks every 10 seconds, and after 20 minutes an admin gets an alert (Robux on Topix: 8 days). For a gift card, look for `topix.voucher.missing` in the log: Topix then says "successful", but its answer has no code. If Roblox Send is on Limblox, see the Limblox row above |
| New orders answer 503 `PAYMENT_UNAVAILABLE` | Run `payments:check-gateway`, and with `--aba` when it is only ABA Pay. `BAKONG_DRIVER` is not `real` or `anajakpay`, a setting is empty or wrong, or AnajakPay is down |
| The page does not offer ABA Pay | `ABA_DRIVER` is not `payway`, `PAYWAY_BASE_URL` is the sandbox, or `PAYWAY_MERCHANT_ID`, `PAYWAY_API_KEY` or `PAYWAY_CALLBACK_URL` is empty |
| Paid orders stay `pending_payment` | `dc logs scheduler`, then `payments:check-gateway`. "Bakong answered with status 503", "AnajakPay could not be reached" and "PayWay could not be reached" mean that the gateway is down. The app asks again for 24 hours. A payment that AnajakPay or PayWay reports more than 15 minutes after the expiry goes to manual review |
| No Telegram message | `dc exec php php artisan queue:failed`. The log names the reason, for example "chat not found". Nobody sends a failed alert again by itself: repair the cause, then `queue:retry`. After an outage of Redis, also look for `supplier.late_delivery`, `supplier.late_acceptance` and `topix.report` in the log, because such an alert may never have been queued |
| 429 for many customers at once | All of them seem to have one address. See Cloudflare in step 5 |

---

## 13. Our Server: 1 CPU and 1 GB

Production runs on a small server with Ubuntu 26.04 and 2 GB of swap. The shop needs about 370 MB of its memory. This is different from the steps above:

| What | Difference |
|---|---|
| Project folder | `/var/www/piphoptopup`. It belongs to the user `deploy` |
| `docker/docker-compose.small.yml` | Less memory for MySQL and PHP, and less than 1 CPU for `php`. Without it, Docker does not start `php` on this server |
| `scripts/server/setup.sh` | Run it as root, instead of the cron jobs in steps 5 and 9. It makes the user `deploy`, the command `dc`, the nightly backup and the renewal of the certificate |
| `scripts/server/ssh-keys-only.sh` | Run it as root after your first login as `deploy`. From then on, only SSH keys open the server |
| `dc` | A command that works in every folder, instead of the alias in step 4 |
| `topup-backup` | Runs every night. The backup is encrypted with `APP_KEY`, stays on the server for 14 days, and goes to the admin chat in Telegram, which takes files up to 50 MB. When it fails, the chat gets a message. The first lines of the script say how to open a backup |

**Update,** as `deploy`:
```bash
cd /var/www/piphoptopup && git pull
topup-backup
docker tag topupkh-app topupkh-app:before   # for the way back
dc build php
dc run --rm php php artisan migrate --force
dc up -d --no-deps queue scheduler          # up to a minute, and the shop stays open
dc up -d --no-deps --wait php               # the API is away for a moment
curl -s https://api.piphoptopup.com.de/healthz
```
- **Do not use `dc up -d` alone for an update.** It stops every container of the old version first, and the new `php` starts only after the old scheduler has ended. In a rehearsal with 1 CPU, the shop was away for 55 seconds, and for less than one second with the steps above.
- Vercel updates the shop and the admin panel by itself. Run `dc build nginx && dc up -d --no-deps nginx` only when `docker/nginx` has changed, or to update the copy of the pages on the API domain.
- `optimize:clear` is not needed, because every start builds the cache of the settings again. It would also delete the locks and the limits in Redis, for example the protection against using one QR code twice. `dc restart` starts the old code again.

**Back to the version before,** when it had the same tables:
```bash
docker tag topupkh-app:before topupkh-app:latest
dc up -d --no-deps queue scheduler
dc up -d --no-deps --wait php
```
When a file in `scripts/server` has changed, run `setup.sh` again as root.

---

*Related docs: `ARCHITECTURE.md`, `PRD-Phase1-MLBB.md`*
