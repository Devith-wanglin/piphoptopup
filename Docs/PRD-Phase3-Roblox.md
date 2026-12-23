# Phase 3 — Roblox (Gift Card PIN)

## Goal
Sell Roblox gift cards from our own stock of PIN codes. The customer pays with KHQR and sees the code on the order page.

Roblox has no public API to top up an account. So the PIN is the first and only delivery method for now.

## In Scope
- Gift cards with a value of $5, $10 and $25. An admin can add more values.
- The customer enters a Roblox username. It only helps support to find the order. It is not looked up, because a gift card works for every account.
- Age gate, encrypted PIN stock, admin page for the stock, alerts when few PINs are left.

## Not Built
- **Robux Send (by username)** with the Roblox lookup, the avatar and the check for Roblox Kids / Select accounts. `API-CONTRACT.md` Section 3.3 keeps the plan.
- **Buying PINs automatically.** `FazerCardsPinSupplier` is a stub without an API call. We need a FazerCards account, an API key and their documentation first.
- **A button to void a PIN.** `PinStockService::markVoid()` exists, but a developer has to call it.

## Age Gate
- The customer must tick "I am 16 or older and I accept the Roblox Terms of Use" before choosing a gift card. The age is 16, not 18.
- The server checks it again: an order without `age_verified: true` is rejected with 400, and `orders.age_verified` keeps the answer.
- This is a promise of the customer and no proof. We do not check documents or the Roblox account.

## How a PIN Is Delivered
1. **Before the payment:** the order is only created when a PIN of this value is available (else 422 `PIN_OUT_OF_STOCK`). Nothing is reserved yet, because most open orders are never paid.
2. **After the payment:** `FulfillOrderJob` calls `RobloxPinDriver`. It locks the order and the oldest available PIN, and sets the PIN to `reserved`.
3. The order becomes `completed` and the PIN `used`, in one transaction.
4. The order page asks for the PIN with the `public_token` that only this customer has.

**When something goes wrong**
| Case | What happens |
|---|---|
| No PIN left (`OUT_OF_STOCK`) | Order goes to `manual_review`, the admin gets an alert. Add PINs, then mark the order as completed: the customer gets a PIN. Or refund and mark it as failed |
| SKU without a value (`UNSUPPORTED_VALUE`) | Same as above. Correct the SKU first, for example `RBX-PIN-10` |
| The worker stops in the middle | The next try finds the PIN that is already reserved for this order |
| Fewer than 5 PINs left | One Telegram alert per value and day, and a warning on the admin page |

Every try is saved in `fulfillment_attempts` and shown on the order page of the admin.

## DB Changes
```
pin_codes:            id, code (encrypted), code_hash (unique), value_usd, status (available/reserved/used/void),
                      order_id, used_at, timestamps
fulfillment_attempts: id, order_id, method, status (success/failed), error_message, cost_usd, supplier_ref, timestamps
orders:             + fulfillment_method, fulfillment_supplier, fulfillment_ref, age_verified
```

## API Endpoints
```
POST /api/orders                      game = roblox, player_id = username, age_verified = true. Returns public_token
POST /api/orders/{order_number}/pin   { public_token } → { code, value_usd }
GET  /api/admin/roblox/pins           masked codes + stock per value
POST /api/admin/roblox/pins           { value_usd, codes[] }
```
Details: `API-CONTRACT.md` Sections 2.3, 2.6, 5.4 and 5.8.

## Security Rules (critical)
- Two buyers must NEVER get the same PIN: row locks, and a unique hash that stops the same code from being added twice.
- PINs are encrypted in the database (Laravel `encrypted` cast). Logs and the admin panel only show the last 4 characters.
- The order status never contains the PIN, because order numbers can be guessed.
- `APP_KEY` protects the whole stock. Keep a copy in a safe place: without it, no code can be read.

## Settings
| Key | Value |
|---|---|
| `ROBLOX_PIN_DRIVER` | `mock` for development. `stock` in production, after the invented codes are gone and real ones are added |
| `FAZERCARDS_API_KEY` | Empty. Not used yet |

`db:seed` adds 20 invented codes per value (`TEST-0010-0001`), and only when `APP_ENV=local`.

## Launch Blockers
- [ ] Buy real gift cards and add the codes on `/admin/roblox/pins`. Then set `ROBLOX_PIN_DRIVER=stock`.
- [ ] Never start production with a copy of a development database: it contains invented codes that look like real stock.
- [ ] Replace the placeholder prices of the three packages with real ones.
- [ ] Check that we may resell Roblox gift cards in Cambodia, and that codes from this supplier work for accounts there.
- [ ] Decide what to do when a customer says that a code does not work. A code cannot be returned, and `used_at` only proves when we showed it.

## Acceptance Criteria
- [x] An order without the age confirmation is rejected by the page and by the server
- [x] The PIN appears after the payment, and only for the customer who ordered
- [x] Concurrency: 40 parallel deliveries for 20 PINs on MySQL 8 gave 20 orders 20 different PINs, and 20 orders went to `manual_review`. Three runs on 2026-12-23. Ten workers with the same order used one PIN
- [x] An alert when fewer than 5 PINs are left
- [x] An admin can add PINs and see the stock
- [ ] One real purchase with a real code

## Definition of Done
Real codes in the stock, one real purchase tested, and an admin knows how to refill the stock.
