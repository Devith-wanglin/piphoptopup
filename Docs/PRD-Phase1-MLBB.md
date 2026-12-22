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

## Acceptance Criteria
- [ ] IGN shows before user pays
- [ ] KHQR generates with correct USD/KHR amount
- [ ] Paid order auto-fulfills in 1–5s
- [ ] Double webhook does NOT double-fulfill
- [ ] Supplier down → manual_review + Telegram alert
- [ ] Admin sees daily profit report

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

## Definition of Done
Live URL + 10 real successful transactions + Postman collection saved