# Phase 1 — Mobile Legends: Bang Bang (MVP)

## Goal
Launch a live, paid, automated MLBB top-up in 2–3 weeks.

## In Scope
- Game: MLBB only
- Input: User ID + Zone ID (auto-strip "123456789 (1234)" → 123456789 / 1234)
- Pre-checkout: auto-fetch IGN via API, show before payment
- Packages: Diamonds (11,22,56,86,172,257,706,2195), 
            Weekly Diamond Pass (max 10 weeks note), 
            Twilight Pass (1x per account note)
- Region: Global / Cambodia SKU validation
- Checkout: 3-step guest (ID → Package → KHQR)
- Payment: Bakong Open API (dynamic KHQR) + md5 verify
- Supplier: 1 only (Smile.one) with markup 5–15%
- Failure: → manual_review + Telegram alert to admin
- Admin: view orders, change status, daily profit, edit package price
- Queue: Redis job for supplier call
- Idempotency: lockForUpdate on order

## Out of Scope (later phases)
- Free Fire, Roblox
- PIN stock, eligibility check
- Multi-supplier failover
- ABA PayWay / Visa / Mastercard
- Customer accounts / wallet

## DB Changes (from master)
- NO pin_stocks table yet
- games: seed 1 row (slug=mlbb, input_type=uid_zone)
- packages: seed MLBB packages

## New API Endpoints
POST /api/mlbb/lookup       → { ign, valid }
POST /api/orders            → create order + KHQR
GET  /api/orders/{no}       → status poll
POST /webhook/bakong        → payment confirm
GET  /api/packages?game=mlbb
POST  /api/admin/login                → Bearer token
POST  /api/admin/logout
GET   /api/admin/orders               → list + filters, cost and profit
GET   /api/admin/orders/{id}          → order + payments
PATCH /api/admin/orders/{id}/status   → manual_review → completed | failed
PATCH /api/admin/orders/{id}/payment-mismatch → settle a wrong or second payment
GET   /api/admin/packages?game=mlbb   → all packages with cost price
POST  /api/admin/packages
PATCH /api/admin/packages/{id}
GET   /api/admin/reports/daily?date=YYYY-MM-DD

## Acceptance Criteria
- [ ] IGN shows before user pays
- [ ] KHQR generates with correct USD/KHR amount
- [ ] Paid order auto-fulfills in 1–5s
- [ ] Double webhook does NOT double-fulfill
- [ ] Supplier down → manual_review + Telegram alert
- [ ] Admin sees daily profit report
- [ ] Profit uses the cost at the time of the order (`cost_price_snapshot`), so a later price change does not change past profit
- [ ] Admin can settle an order in `manual_review` as `completed` or `failed`. Every other status change is rejected
- [ ] Admin can create, edit and deactivate packages. Guests never see a cost price
- [ ] The admin API rejects a request without a token (401) and a user who is not an admin (403)

## Launch Blockers
This is the complete list for Phase 1 and Phase 2. The other documents link here and only explain the technical details.

**Real services**
- [ ] Player lookup: set `MLBB_LOOKUP_DRIVER=topix` and `FREE_FIRE_LOOKUP_DRIVER=topix` + the settings of Topix (`API-CONTRACT.md`, section 7.1). Then run `php artisan topix:check --userid=<id> --serverid=<zone>` on the server. The driver follows the public documentation of Topix and was never tried with a real account. For MLBB, `smileone` is written too, but unverified, because Smile.one publishes no documentation for resellers. Mock is dev/test only. With the mock driver, production lookups and orders return 503.
- [ ] Bakong: write the real `BakongDriver` (currently a stub), then set `BAKONG_DRIVER=bakong` + real credentials. Mock is dev/test only. With the mock driver, production orders return 503.
- [ ] Bakong: confirm the NBC API with real credentials and the official document (unconfirmed today): that `POST /v1/check_transaction_by_md5` takes the MD5 of the full QR string, its response fields, its limits, the token lifetime, and whether a webhook exists. If NBC expects another hash, every paid order looks unpaid.
- [ ] Delivery: set `SUPPLIER_DRIVER=topix` (MLBB, Free Fire, Robux and Roblox gift cards), or `nexus` or `smileone` (only MLBB) + real credentials. The drivers are written, but were never tried with a real account, so buy every package once before customers see it. Mock is dev/test only. With the mock driver, production orders return 503.
- [ ] Topix: enter the domain, the IP address of the server and the webhook address `https://<domain>/api/webhooks/topix` in the Config tab of the account, and pay in a balance. An empty balance stops all sales.
- [ ] Telegram: set `TG_DRIVER=real`, `TELEGRAM_BOT_TOKEN` and `TELEGRAM_ADMIN_CHAT_ID` on the server. The driver is ready and sent a real test message on 2026-12-23. Without these settings, nobody is told about orders in manual review, late payments or duplicate payments.
- [ ] If webhooks are used, set `BAKONG_WEBHOOK_SECRET`, and check our signature formula against the real gateway. Without the secret, every payment webhook is rejected.

**Security**
- [ ] Set `APP_ENV=production` and `APP_DEBUG=false`, as in `.env.production.example`. With `APP_ENV=local`, the mock drivers work, so unpaid orders are reported as paid, and `db:seed` sets the public default password.
- [ ] Change the admin password before launch. Do not run `AdminUserSeeder` with the default password in production. `ADMIN_INITIAL_PASSWORD` is required there: at least 12 characters, no default. The seeder only creates the first admin and never changes an existing one (see `ARCHITECTURE.md` Section 11).
- [ ] Set up HTTPS on the server (`DEPLOYMENT.md`, step 5). The configuration is ready. If a proxy such as Cloudflare handles it, Nginx must restore the real client IP address. Otherwise all customers share one rate limit.

**Business decisions**
- [ ] Replace the placeholder prices and SKUs of all MLBB and Free Fire packages with those of the supplier (`API-CONTRACT.md`, section 7.1). For Topix, `php artisan db:seed --class=TopixPackageSeeder` adds the packages and switches the placeholders off. For the others, edit them in the admin panel, because `db:seed` never changes the price of an existing package. Do not run `db:seed` after editing them: it recognizes a package by its SKU, so it would add the placeholder packages again.
- [ ] Double payments: a wrong amount or a second payment that we hear about flags the order and alerts the admin. But polling alone cannot see that the same QR was paid again after the first payment. Confirm with NBC whether it is possible. If it is, compare the Bakong account statement with `transactions` every day until an automatic reconciliation is built.
- [x] Days are days in Cambodia: order numbers, the daily report and the order filter start a new day at midnight there (2026-12-23).
- [x] The rate limit for order status checks counts per order, so customers who share an IP address do not block each other (2026-12-23). New orders are limited to 10 per minute and IP address. Raise this in `routes/api.php` when many customers of one mobile carrier get a 429.

**Hosting**
- [ ] Deploy with `docker/docker-compose.prod.yml` (`DEPLOYMENT.md`). The files are ready, but never ran on a real server. Do not use `docker-compose.yml` there: it runs the Vite dev server, publishes the MySQL and Redis ports, and has a default database password.
- [ ] Check that the `queue` container and the `scheduler` container run on the server. Without the scheduler, payments are not polled.
- [ ] Run on a Linux disk. On a Windows drive such as `D:\`, starting PHP took about 34 seconds, so payments are found late. For a fast demo on Windows, move the project into the WSL2 file system.
- [ ] Set `VITE_SUPPORT_URL` before the production build. The checkout tells customers to contact support, but shows no link without it.
- [ ] Keep the application log with level `info` (`LOG_LEVEL=info` or `debug`). It is the only record of who settled an order by hand and why. The `daily` log channel deletes files after 14 days, unless `LOG_DAILY_DAYS` says otherwise.

## Definition of Done
Live URL + 10 real successful transactions + Postman collection saved