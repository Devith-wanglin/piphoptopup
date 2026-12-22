# Phase 3 — Roblox (Robux)

## Goal
Add Roblox with 2 delivery methods + strict account eligibility + secure PIN stock.

## In Scope
- Pre-checkout: Roblox Public API → User ID, Display Name, Avatar image
- **Method A (Primary) — Roblox Send (by Username)**
  - No password
  - Eligibility check BEFORE payment:
    ONLY 16+ (ROBLOX) accounts allowed
    BLOCK: Roblox Kids, Roblox Select, Unchecked
    Show clear instructions if blocked
- **Method B (Secondary) — Gift Card PIN (Auto)**
  - For under-16 / restricted accounts
  - Pull unused PIN from pin_stocks, show after payment
- PIN stock encryption + concurrency safety
- Packages: Robux tiers (define SKUs per method)

## DB Changes
+ pin_stocks:
  id, package_id, pin_code (encrypted), 
  status (available/reserved/sold), order_id, timestamps

## New API Endpoints
POST /api/roblox/lookup        → { user_id, display_name, avatar, eligible_16plus }
POST /api/orders (extend)      → method = send | giftcard
POST /webhook/bakong (same)

## Security Rules (critical)
- PIN assignment inside DB::transaction() + lockForUpdate()
- Two buyers must NEVER get the same PIN
- PIN stored encrypted (Laravel Crypt)
- Mark PIN sold only after delivery confirmed
- Eligible check re-validated server-side before Send

## Launch Blockers
- [ ] `public_token` required before PIN delivery. Order numbers are sequential and `GET /api/orders/{order_number}` needs no login, so anyone could guess a number and read its PIN. Add a random `public_token` per order and require it when an order is read.

## Acceptance Criteria
- [ ] Under-16 / Kids / Select blocked before payment w/ message
- [ ] Avatar + Display Name shown pre-checkout
- [ ] Send delivery works for eligible account
- [ ] Gift Card PIN auto-shows after payment
- [ ] Concurrency test: 20 parallel buyers → 0 duplicate PIN
- [ ] PIN stock alert when < 10 remaining

## Definition of Done
All 3 games live, load test passed, PIN stock admin upload working