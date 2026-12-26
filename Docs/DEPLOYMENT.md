# DEPLOYMENT.md — Put TopUpKH on a Server

> One Linux server, Docker, HTTPS. Follow the steps from top to bottom.
> Nothing here deploys by itself. The files are only prepared.

**Before you start:** read the launch blockers in `PRD-Phase1-MLBB.md`. The most important one: the player lookup and the delivery need a real supplier. This guide uses Topix, which has MLBB, Free Fire and Robux. In production the mock drivers are refused, so without the settings of a supplier the site opens, but every player check answers 503.

**Payments:** `BAKONG_DRIVER=real` asks the Bakong Open API. `BAKONG_DRIVER=anajakpay` uses AnajakPay instead (`API-CONTRACT.md` Section 4.4), which nobody has tested with a real payment yet. Some parts of `PRD-Phase1-MLBB.md` still describe the old plan (`BAKONG_DRIVER=bakong`). For the server, this guide is right.

| File | Purpose |
|---|---|
| `docker/docker-compose.prod.yml` | All production containers |
| `docker/nginx/production.conf`, `security-headers.conf`, `Dockerfile.prod` | HTTPS, React pages, the way to the API |
| `docker/php/Dockerfile.prod`, `entrypoint.prod.sh`, `production.ini`, `production-fpm.conf` | Laravel image for `php`, `queue` and `scheduler` |
| `.env.production.example` | Every setting, without secrets |

---

## 1. What You Need

**Server (VPS)**

| | Minimum |
|---|---|
| CPU | 2 vCPU |
| Memory | 4 GB. The containers may use about 3 GB together |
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

At your domain company, create one record:

| Type | Name | Value |
|---|---|---|
| `A` | `@` (or a subdomain such as `shop`) | The IPv4 address of the server |

Wait until it works. This must print the address of the server:
```bash
getent hosts topupkh.com
```
Do not create an `AAAA` record (IPv6). Docker passes IPv6 visitors on with its own address, so all of them would share one rate limit.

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
| `DOMAIN`, `APP_URL` | `topupkh.com` and `https://topupkh.com` |
| `APP_KEY` | Keep a copy in your password manager. Encrypted data, such as gift card codes, cannot be read without it |
| `APP_ENV`, `APP_DEBUG` | Leave `production` and `false`. The app also switches debug mode off by itself in production |
| `VITE_SUPPORT_URL` | The support link. Without it, customers read "Contact support" and find no link |
| `BAKONG_*` | Token, account and shop name |
| `ANAJAKPAY_*` | Only with `BAKONG_DRIVER=anajakpay`. `ANAJAKPAY_API_KEY` is the Profile ID. `BAKONG_ACCOUNT_ID` is needed too |
| `TOPIX_API_KEY`, `TOPIX_WEBHOOK_SECRET` | From the Config tab of the Topix account |
| `TOPIX_ORIGIN` | `https://` and a domain that is registered in the same tab |
| `ROBLOX_STOCK_GROUP_URL` | Only for Robux: link to the group where customers read when they are back in stock. Without it, the page shows no link |
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_ADMIN_CHAT_ID` | Without them, every alert fails and nobody hears about paid orders with a problem |
| `TELEGRAM_ORDER_ALERTS_ENABLED` | `true` sends a message for every paid and every delivered order. A failed delivery is always reported |

**In the Config tab at Topix,** enter the same domain, the IP address of this server, and this webhook address: `https://<domain>/api/webhooks/topix`. Topix refuses requests from any other address with 403.

**In the portal of AnajakPay,** enter this webhook address: `https://<domain>/api/webhooks/anajakpay`. Without it, payments are still found, but a customer who has closed the page waits up to 10 seconds longer.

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
  -d topupkh.com --email you@example.com --agree-tos --no-eff-email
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
You can run it again when Topix has new products. It keeps your prices, what you have switched off stays off, and a paused sale stays paused. After an update from a version before 25 December 2026, run it once: it also adds the Roblox gift cards.

**Right after the first start**
1. Log in at `https://<domain>/admin`.
2. Check the names and prices of the packages, and switch off what you do not want to sell. If you do not sell Robux yet, press `ផ្អាកលក់` on `/admin/packages?game=roblox`. Read "Robux Send" in `PRD-Phase3-Roblox.md` first.
3. Remove the value of `ADMIN_INITIAL_PASSWORD` from `.env.production` and run `dc up -d`.
4. To change the admin password, see "First admin in production" in `ARCHITECTURE.md` Section 11. Open the console with `dc exec php php artisan tinker`.

---

## 7. Check Before You Open the Shop

```bash
curl -s https://topupkh.com/healthz
# {"status":"ok","checks":{"database":"ok","redis":"ok"}}

curl -sI http://topupkh.com | head -3          # 301 to https
curl -sI https://topupkh.com/admin/orders      # 200, with Strict-Transport-Security

# Payments: asks about a new, unpaid QR. It costs nothing and saves nothing here.
# AnajakPay lists it as an open payment of 0.03 USD, which nobody pays
dc exec php php artisan payments:check-gateway

# Topix: balance and one player check. It orders nothing
dc exec php php artisan topix:check --userid=<your MLBB ID> --serverid=<your zone>

# payments:poll-pending and topix:poll-pending must both run every 10 seconds
dc logs --since 2m scheduler
```
- `payments:check-gateway` must say `OK: driver real` or `OK: driver anajakpay`. "Rejected the token" means that the token is wrong or expired, or that NBC does not accept the address of this server.
- For AnajakPay, "Merchant Profile Not Found" means that `ANAJAKPAY_API_KEY` is not the Profile ID. "BAKONG_ACCOUNT_ID is another account" means that customers would pay into another account than the one in `.env.production`: correct one of the two.
- `topix:check` must show the balance and the name of the player. When it fails, "status 401" means that the key is wrong. "status 403" means that the domain or the IP address is missing in the Config tab, or that the account is not active.
- Then do one real order with a cheap package and your own money. Check that the order becomes `paid`, that it is delivered, and that the money arrived in the Bakong account.
- Look at the log after this order: a `topix.report` with the source `webhook` means that the webhook works. When all of them have the source `polling`, orders are still delivered, but this gets slow with many orders at once. So check the webhook address and `TOPIX_WEBHOOK_SECRET`.
- The admin chat must get two messages about this order: `PAID` and `DELIVERED`.

---

## 8. Queue Worker and Scheduler

Both run as containers, and Docker does what Supervisor would do: it starts them with the server and starts them again after a crash (`restart: unless-stopped`).

| Container | Command | Without it |
|---|---|---|
| `queue` | `php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1 --max-time=3600` | Paid orders are not delivered, and no alert is sent |
| `scheduler` | `php artisan schedule:work` | A payment is only found while the customer has the page of the order open, and nobody asks Topix when a webhook is missing. If it is down for more than 24 hours after an order expired, a payment of that order is never found |

- `queue` stops once per hour on purpose, to give memory back. Docker starts it again at once.
- For more speed, run more workers: `dc up -d --scale queue=2`. Never run two schedulers.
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
- Telegram tells the admin about every paid and every delivered order, orders in manual review, orders that Topix could not deliver, a low balance at Topix, wrong or late payments, and a payment gateway that is down or rejects our keys.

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
curl -s https://topupkh.com/healthz
```
- The site is away for some seconds while the containers change. A running delivery gets 70 seconds to finish.
- Orders are safe during the change: payments of the last minutes are found when the scheduler runs again.

**Back to the version before:** `git checkout <old commit>`, then `dc build && dc up -d`. The old code must still work with the new tables. If it does not, restore the backup from before the update.

**Change a setting:** edit `.env.production`, then run `dc up -d`. It starts the containers again that use the setting. `VITE_SUPPORT_URL` is built into the pages and needs `dc build nginx` first.

---

## 12. When Something Does Not Work

| Problem | Look here |
|---|---|
| `nginx` restarts again and again | `dc logs nginx`. Usually the certificate is missing (step 5), or `DOMAIN` is not the name in the certificate |
| "Set DOMAIN in .env.production" | The option `--env-file ../.env.production` is missing. Use the alias `dc` |
| 502 Bad Gateway | `dc ps php` and `dc logs php` |
| Every player check answers 503 | The lookup driver is `mock`, or a setting of the supplier is missing or wrong. Run `topix:check` |
| Only the check of Roblox accounts answers 503, for a moment | Roblox allows about 30 new accounts per minute for one server. It works again in the next minute |
| Customers read that Robux are out of stock | Somebody has paused the sale, or no `robux_viaid:` package is active. Press `បើកលក់វិញ` on `/admin/packages?game=roblox`. Without this button, there is no package yet: run `TopixPackageSeeder` |
| New orders answer 503 `DELIVERY_UNAVAILABLE` | `dc exec php grep SupplierException storage/logs/laravel-$(date -u +%F).log`. The reason is there: an SKU that Topix does not know, a balance or a price that is too low, or a missing key |
| Paid orders stay `processing` | Topix has them. `topix:poll-pending` asks every 10 seconds, and after 20 minutes an admin gets an alert (Robux: 8 days). For a gift card, look for `topix.voucher.missing` in the log: Topix then says "successful", but its answer has no code |
| New orders answer 503 `PAYMENT_UNAVAILABLE` | Run `payments:check-gateway`. `BAKONG_DRIVER` is not `real` or `anajakpay`, a setting is empty or wrong, or AnajakPay is down |
| Paid orders stay `pending_payment` | `dc logs scheduler`, then `payments:check-gateway`. "Bakong answered with status 503" and "AnajakPay could not be reached" mean that the gateway is down. The app asks again for 24 hours, and then delivers what was paid in time by itself |
| No Telegram message | `dc exec php php artisan queue:failed`. The log names the reason, for example "chat not found" |
| 429 for many customers at once | All of them seem to have one address. See Cloudflare in step 5 |

---

*Related docs: `ARCHITECTURE.md`, `PRD-Phase1-MLBB.md`*
