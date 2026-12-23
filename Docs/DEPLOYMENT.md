# DEPLOYMENT.md — Put TopUpKH on a Server

> One Linux server, Docker, HTTPS. Follow the steps from top to bottom.
> Nothing here deploys by itself. The files are only prepared.
> When the shop runs and something breaks, open `RUNBOOK.md`.

**Before you start:** read the launch blockers in `PRD-Phase1-MLBB.md`. The most important one is the supplier. Production refuses the mock drivers, so without a real supplier and its key the site opens, but every player check answers 503. `.env.production.example` says which drivers exist.

**Bakong:** the real driver is written, and the value is `BAKONG_DRIVER=real`. Some parts of `PRD-Phase1-MLBB.md`, `ARCHITECTURE.md` and `API-CONTRACT.md` still describe the old plan (`BAKONG_DRIVER=bakong`, a driver that is only a stub). For the server, this guide is right.

| File | Purpose |
|---|---|
| `docker/docker-compose.prod.yml` | All production containers |
| `docker/nginx/production.conf`, `security-headers.conf`, `Dockerfile.prod` | HTTPS, React pages, the way to the API |
| `docker/php/Dockerfile.prod`, `entrypoint.prod.sh`, `production.ini`, `production-fpm.conf` | Laravel image for `php`, `queue` and `scheduler` |
| `.env.production.example` | Every setting, without secrets |
| `scripts/deploy.sh`, `backup-db.sh`, `restore-db.sh`, `healthcheck.sh` | Update, save, restore and check the shop |
| `docker/logrotate.conf` | Makes the old log files smaller |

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
- [ ] Telegram bot token and the ID of the admin chat. The admin must send the bot a message first
- [ ] The key of a supplier for the player check and the delivery. `.env.production.example` says which suppliers the app knows
- [ ] A place outside the server for the backups, for example an S3 bucket or Google Drive

---

## 2. Prepare the Server

Log in as root once:
```bash
apt update && apt upgrade -y
apt install -y git ufw rclone tmux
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
| `VITE_SUPPORT_URL` | The support link, for example `https://t.me/your_support`. **Set it before the launch.** Without it, customers read that they should contact us, but there is nothing to click |
| `BAKONG_*` | Token, account and shop name |
| `TELEGRAM_*` | Without them, every alert fails and nobody hears about paid orders with a problem |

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

**Right after the first start**
1. Log in at `https://<domain>/admin`.
2. Correct the prices and SKUs of all packages in the admin panel. The seeded prices are placeholders, so switch off what you do not sell.
3. Remove the value of `ADMIN_INITIAL_PASSWORD` from `.env.production` and run `dc up -d`.
4. To change the admin password, see "First admin in production" in `ARCHITECTURE.md` Section 11. Open the console with `dc exec -e HOME=/tmp php php artisan tinker`. Without `HOME=/tmp`, it stops with an error, because it cannot write its settings.

---

## 7. Check Before You Open the Shop

```bash
# MySQL, Redis, the site, the queue worker and the scheduler: 5 times "ok"
../scripts/healthcheck.sh --wait 90

curl -sI http://topupkh.com | head -3          # 301 to https
curl -sI https://topupkh.com/admin/orders      # 200, with Strict-Transport-Security

# Bakong: asks about a new, unpaid QR. It costs nothing and saves nothing
dc exec php php artisan payments:check-gateway
```
- `payments:check-gateway` must say `OK: driver real`. "Rejected the token" means that the token is wrong or expired, or that NBC does not accept the address of this server.
- Then do one real order with a cheap package and your own money. Check that the order becomes `paid`, that it is delivered, and that the money arrived in the Bakong account.
- Test an alert: an order in manual review must send a Telegram message.
- Open the shop on a phone and tap the support link. If there is none, `VITE_SUPPORT_URL` was empty when the pages were built. Set it, then run `dc build nginx && dc up -d`.
- Set up the backups (step 9) and the monitoring (step 10) before the first customer comes.
- Is `APP_KEY` in your password manager? Without it, nobody can read the gift card codes in a backup.
- Everyone who looks after the shop should read `RUNBOOK.md` once before something breaks.

---

## 8. Queue Worker and Scheduler

Both run as containers, and Docker does what Supervisor would do: it starts them with the server and starts them again after a crash (`restart: unless-stopped`).

| Container | Command | Without it |
|---|---|---|
| `queue` | `php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --max-time=3600` | Paid orders are not delivered, and no alert is sent |
| `scheduler` | `php artisan schedule:work` | No payment is found. If it is down until more than 15 minutes after an order expired, a payment of that order is never found |

- `queue` stops once per hour on purpose, to give memory back. Docker starts it again at once.
- For more speed, run more workers: `dc up -d --scale queue=2`. Never run two schedulers.
- Never add a cron job for `schedule:run` next to the scheduler container.

**Without Docker** (PHP directly on the server), use Supervisor for both, in `/etc/supervisor/conf.d/topupkh.conf`:
```ini
[program:topupkh-queue]
command=php /var/www/backend/artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --max-time=3600
user=www-data
autostart=true
autorestart=true
stopwaitsecs=70
redirect_stderr=true
stdout_logfile=/var/log/topupkh-queue.log

[program:topupkh-scheduler]
command=php /var/www/backend/artisan schedule:work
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

The database holds the orders and the payments. Save it every night, and keep a copy outside the server.

Make the first backup by hand. This also creates the folder `~/backups`:
```bash
~/piphoptopup/scripts/backup-db.sh
```
Then open `crontab -e` as `deploy` and add this line. It makes a backup every night at 02:00 in Cambodia. Cambodia is 7 hours ahead of UTC, so on a server whose clock runs in UTC this is 19:00. `timedatectl` shows the time zone of the server.
```cron
0 19 * * * $HOME/piphoptopup/scripts/backup-db.sh >> $HOME/backups/backup.log 2>&1
```
- The script checks every new backup. Only after that does it delete the ones that are older than 7 days. `RUNBOOK.md`, section 10, has the settings.
- A failed backup only shows in `~/backups/backup.log`. To hear about it, create a heartbeat (step 10) and add `&& curl -fsS -m 10 -o /dev/null https://<address of the heartbeat>` to the end of the line.
- To put a backup back, see `RUNBOOK.md`, section 7. Never load one into the real database by hand.

**Outside the server:** a backup that is only on the server is lost together with it. Choose a place once with `rclone config` and call it `offsite`. Then add this line, which copies all new files half an hour later:
```cron
30 19 * * * rclone copy $HOME/backups offsite:topupkh-backups --exclude "*.part" >> $HOME/backups/backup.log 2>&1
```
- **Also save `APP_KEY`**, in your password manager and never next to the backup. Encrypted columns cannot be read without it.
- The dump contains player IDs, payments and the hash of the admin password. Use a private bucket, and let it delete files after some months.
- The log files are the only record of who settled an order by hand. Save them too, once per week. The next copy to the place outside takes them along:
```bash
dc cp php:/var/www/backend/storage/logs/. ~/backups/logs
```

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
| `scripts/healthcheck.sh` | On the server: the same and also the queue worker and the scheduler. Its exit code names the part that fails (`RUNBOOK.md`, section 10) |

- Let a service outside the server ask `https://<domain>/healthz` every minute and tell you when the answer is not 200, for example UptimeRobot or Better Stack.
- `/healthz` does not know whether the queue worker and the scheduler run. For these two, create a "heartbeat" at such a service and put its address into this line of `crontab -e`. Every 5 minutes, the server sends a signal when everything works. When the signal stops, the service tells you:
```cron
*/5 * * * * $HOME/piphoptopup/scripts/healthcheck.sh --quiet --wait 90 && curl -fsS -m 10 -o /dev/null https://<address of the heartbeat>
```
- Telegram tells the admin about orders in manual review, wrong or late payments, and a rejected Bakong token. `RUNBOOK.md` says what to do then.

```bash
dc ps                                            # state of all containers
dc logs -f --tail 50 queue                       # deliveries and alerts
dc exec php php artisan queue:failed             # failed jobs
dc exec php tail -f storage/logs/laravel-$(date -u +%F).log
docker stats --no-stream                         # memory and CPU
df -h /                                          # disk
```

**Log files:** Docker keeps at most 50 MB for each container. Laravel writes one more file per day and keeps it for a year. Run this once as root, so that the server compresses these files after 30 days. It never deletes one:
```bash
install -o root -g root -m 644 /home/deploy/piphoptopup/docker/logrotate.conf /etc/logrotate.d/topupkh
logrotate --debug /etc/logrotate.d/topupkh       # only shows what it would do
```

**Things with an end date** — put them in your calendar:
- [ ] Bakong token: about 90 days. After that, no payment is found. Renew it one week before
- [ ] Domain name and server: yearly
- [ ] HTTPS certificate: renews itself, but check once that the cron job works: `dc run --rm certbot renew --dry-run --webroot -w /var/www/certbot`

---

## 11. Update to a New Version

```bash
cd ~/piphoptopup
scripts/deploy.sh --dry-run     # checks the server and prints the steps, but changes nothing
scripts/deploy.sh
```
The script gets the newest version of `main`, builds the images, saves the database, changes the tables, starts the new version and checks the shop. It stops at the first error, and then says what the server runs now and how to go back.

- Run it inside `tmux`. Then it goes on when your connection breaks, and `tmux attach` shows it again.
- It does not start when files of the project were changed on the server, or when another branch than `main` is checked out.
- The site is away for some seconds while the containers change. A running delivery gets 70 seconds to finish.
- Orders are safe during the change: payments of the last minutes are found when the scheduler runs again.
- `deploys.log` in the project folder has one line for every deploy.

**Back to the version before:** see `RUNBOOK.md`, section 8.

**Change a setting:** edit `.env.production`, then run `dc up -d`. It starts the containers again that use the setting. `VITE_SUPPORT_URL` is built into the pages and needs `dc build nginx` first.

---

## 12. When Something Does Not Work

This table is for the first days. For a shop that has worked before, open `RUNBOOK.md`.

| Problem | Look here |
|---|---|
| `nginx` restarts again and again | `dc logs nginx`. Usually the certificate is missing (step 5), or `DOMAIN` is not the name in the certificate |
| "Set DOMAIN in .env.production" | The option `--env-file ../.env.production` is missing. Use the alias `dc` |
| 502 Bad Gateway | `dc ps php` and `dc logs php` |
| Every player check answers 503 | The lookup driver is `mock`, or its supplier has no valid key. See `.env.production.example` |
| New orders answer 503 `PAYMENT_UNAVAILABLE` | `BAKONG_DRIVER` is not `real`, or the token, the account or the shop name is empty |
| Paid orders stay `pending_payment` | `RUNBOOK.md`, section 2 |
| No Telegram message | `dc exec php php artisan queue:failed`. The log names the reason, for example "chat not found" |
| 429 for many customers at once | All of them seem to have one address. See Cloudflare in step 5 |

---

*Related docs: `RUNBOOK.md`, `ARCHITECTURE.md`, `PRD-Phase1-MLBB.md`*
