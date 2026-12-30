# ROADMAP.md — Top-Up Game Web App

> Week-by-week plan. Each phase must be LIVE before next starts.

## Phase 1 — MLBB (Weeks 1–3)

### Week 1 — Setup
- [ ] Docker stack up (7 containers)
- [ ] Laravel skeleton + migrations (base 5 tables)
- [ ] React + Vite skeleton + Tailwind
- [ ] Seed: admin user + mlbb game row

### Week 2 — Core features
- [ ] POST /api/mlbb/lookup (with cache + auto-strip)
- [ ] GET /api/packages?game=mlbb + seed real packages
- [ ] POST /api/orders + Bakong KHQR (sandbox)
- [ ] GET /api/orders/t/{public_token} (poll)

### Week 3 — Fulfillment + Launch
- [ ] payments:poll-pending (asks Bakong) + idempotency
- [ ] FulfillOrderJob + SmileOneService
- [ ] Telegram alert on manual_review
- [ ] Admin panel (orders, packages, daily report)
- [ ] 3-step checkout UI wired to API
- [ ] Testing + 10 real successful transactions
- [ ] Deploy to production

## Phase 2 — Free Fire (Weeks 4–5)
- [ ] FreeFireService::lookupPlayer()
- [ ] Seed Free Fire packages
- [ ] Add FF to game selector
- [ ] Region notice (KH/SG/MY/PH)
- [ ] (Optional) Backup supplier MooGold

## Phase 3 — Roblox (Weeks 6–8)
- [x] pin_codes migration + encryption
- [x] RobloxPinDriver + PinStockService with lockForUpdate
- [x] Gift Card method (PIN delivery)
- [x] Age gate (18+ for Robux Send, 16+ for gift cards)
- [x] Concurrency test (40 parallel → 0 duplicate PIN)
- [x] PIN stock admin page
- [x] Gift cards in Robux from Topix, with the code on the order page
- [ ] One real purchase of a gift card from Topix
- [x] Send method (Robux through Topix), with RobloxService::lookupPlayer(): picture, name, age of the account, banned or not. Roblox does not say whether an account is Kids or Select
- [ ] One real order for Robux
- [x] Buy PINs for cards in USD automatically (FazerCards). Not tried with a real account yet

## Post-MVP (Phase 4+)
- [ ] Store the note of a manual order decision in the database (MVP: application log only)
- [ ] Automatic reconciliation of payments, to find a QR that was paid twice
- [x] ABA Pay through ABA PayWay (`API-CONTRACT.md` Section 4.6). Tested only with invented answers
- [ ] One real payment with ABA Pay
- [ ] Visa / Mastercard
- [ ] Multi-supplier auto failover
- [ ] Customer accounts + wallet
- [ ] Telegram Bot full admin