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
- [ ] Production requires `MLBB_LOOKUP_DRIVER=smileone` + real credentials; mock is dev/test only. With the mock driver, production lookups and orders return 503.
- [ ] Production requires a real `BakongDriver` (currently a stub), `BAKONG_DRIVER=bakong` + real credentials; mock is dev/test only. With the mock driver, production orders return 503.
- [ ] Production requires a real Smile.one driver, `SUPPLIER_DRIVER=smileone` + real credentials; mock is dev/test only. The driver must send `order_number` as its idempotency key, because a retry after a timeout could otherwise deliver twice. With the mock driver, paid production orders go to `manual_review`.
- [ ] Confirm the NBC Bakong API method with real credentials and the official document (unconfirmed today): that `POST /v1/check_transaction_by_md5` takes the MD5 of the full QR string, its response fields, its limits, and whether a webhook exists.
- [ ] Production requires the `scheduler` container (`php artisan schedule:work`). Without it, payments are not polled.
- [ ] Double payment detection: polling cannot see that the same QR was paid twice. Confirm with NBC whether it is possible. If it is, compare the Bakong account statement with `transactions` every day until Phase 2 adds automatic reconciliation.
- [ ] If webhooks are used, production requires `BAKONG_WEBHOOK_SECRET`. Without it, every payment webhook is rejected.
- [ ] Production requires `TG_DRIVER=telegram`, `TELEGRAM_BOT_TOKEN` and `TELEGRAM_ADMIN_CHAT_ID`. Without them, nobody is told about late or duplicate payments.
- [ ] Set `VITE_SUPPORT_URL` before the production build. The checkout tells customers to contact support, but shows no link without it.
- [ ] Change the rate limit for order status checks. All customers behind one IP address share 60 requests per minute, and one customer who waits for a payment uses up to 20. Phones of one mobile carrier can share an address.
- [ ] Change the password of `admin@topupkh.com`. The seeder sets it to `password`, and every `db:seed` sets it back. Do not run `AdminUserSeeder` in production after the change.
- [ ] Decide whether the business needs Cambodian days. The daily report and the order filter use UTC days, so a day starts at 07:00 in Cambodia.
- [ ] Keep the application log with level `info` (`LOG_LEVEL=info` or `debug`). It is the only record of who settled an order by hand and why.
- [ ] The production web server must send the `index.html` of the frontend for `/admin/*`. Without it, reloading an admin page returns 404.

## Definition of Done
Live URL + 10 real successful transactions + Postman collection saved