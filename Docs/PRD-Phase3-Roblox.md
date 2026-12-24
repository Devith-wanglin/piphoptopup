# Phase 3 — Roblox (Gift Card PIN and Robux)

## Goal
Sell Roblox gift cards from our own stock of PIN codes, and buy a missing code from FazerCards when an admin has switched that on. The customer pays with KHQR and sees the code on the order page.

Roblox has no public API to top up an account. So the PIN was the first delivery method. Since 2026-12-24, the app can also sell Robux: Topix sends them to the username of the customer.

## In Scope
- Gift cards with a value of $5, $10 and $25. An admin can add more values.
- The customer enters a Roblox username. It only helps support to find the order. It is not looked up, because a gift card works for every account.
- Age gate, encrypted PIN stock, admin page for the stock, alerts when few PINs are left.
- Buying a code from FazerCards for one order when our own stock has none (`ROBLOX_PIN_SUPPLIER=fazercards`, off by default).
- Robux by username through Topix (`SUPPLIER_DRIVER=topix`, off by default). See "Robux" below.

## Not Built
- **A Roblox lookup of our own** with the avatar and the check for Roblox Kids / Select accounts. `API-CONTRACT.md` Section 3.3 keeps the plan. For Robux, Topix only says whether the username exists.
- **Refilling the stock automatically.** FazerCards is only asked when an order needs a code. `FazerCardsPinSupplier` follows their public documentation and was not tried with a real account yet.
- **A button to void a PIN.** `PinStockService::markVoid()` exists, but a developer has to call it.

## Age Gate
- The customer must tick "I am 16 or older and I accept the Roblox Terms of Use" before choosing a gift card. The age is 16, not 18.
- The server checks it again: an order without `age_verified: true` is rejected with 400, and `orders.age_verified` keeps the answer.
- This is a promise of the customer and no proof. We do not check documents or the Roblox account.

## Robux
A package whose SKU starts with `robux_viaid:` sends Robux. Every other Roblox package is a gift card. Both can be on sale at the same time.

1. **Before the payment:** Topix checks the username, and the order is only created when it exists. The customer sees a notice with three points: check the username again, Roblox may need a Gamepass that is on sale in this account, and Roblox may hold the Robux in "Pending" for 5 to 7 days.
2. **After the payment:** Topix gets the order and reports the result later (`API-CONTRACT.md`, Section 4.3). There is no PIN.
3. **When Topix could not deliver:** the order becomes `failed`, and the admin gets an alert to pay the money back.

**Unconfirmed:** the public documents of Topix say "Robux by username" and nothing about a Gamepass or the waiting time. Before you switch a Robux package on, run `php artisan topix:check --game=robux_viaid --userid=<username>`. It shows the notes of Topix for this product. When Topix needs more than the username, the app refuses the order before the payment.

## How a PIN Is Delivered
1. **Before the payment:** the order is only created when a PIN of this value is available, or when FazerCards can sell us the card now (else 422 `PIN_OUT_OF_STOCK`). Nothing is reserved yet, because most open orders are never paid.
2. **After the payment:** `FulfillOrderJob` calls `RobloxPinDriver`. It locks the order and the oldest available PIN, and sets the PIN to `reserved`. Without a PIN, it buys one from FazerCards and saves it as `reserved` for this order.
3. The order becomes `completed` and the PIN `used`, in one transaction.
4. The order page asks for the PIN with the `public_token` that only this customer has.

**When something goes wrong**
| Case | What happens |
|---|---|
| No PIN left (`OUT_OF_STOCK`) | Order goes to `manual_review`, the admin gets an alert. Add PINs, then mark the order as completed: the customer gets a PIN. Or refund and mark it as failed |
| SKU without a value (`UNSUPPORTED_VALUE`) | Same as above. Correct the SKU first, for example `RBX-PIN-10` |
| The worker stops in the middle | The next try finds the PIN that is already reserved for this order |
| Fewer than 5 PINs left | One Telegram alert per value and day, and a warning on the admin page. No Telegram alert with `ROBLOX_PIN_SUPPLIER=fazercards` |
| FazerCards does not have the card, asks more than our price, or our balance there is too low | Before the payment: 422 `PIN_OUT_OF_STOCK` when it is sold out, else 503 `DELIVERY_UNAVAILABLE`. After it: `manual_review` |
| FazerCards does not answer, or answers with an error of its server | The next try sends the same idempotency key, so the card is never bought twice |
| Nobody knows whether FazerCards has sold the card (`delivery_unclear`), or it needs more than 20 minutes | Order goes to `manual_review`. Look at the order in the FazerCards account. If there is a code, add it to our stock, then mark our order as completed |

Every try is saved in `fulfillment_attempts` and shown on the order page of the admin.

## DB Changes
```
pin_codes:            id, code (encrypted), code_hash (unique), value_usd, status (available/reserved/used/void),
                      order_id, used_at, timestamps
fulfillment_attempts: id, order_id, method, status (success/failed), error_message, cost_usd, supplier_ref, timestamps
orders:             + fulfillment_method, fulfillment_supplier, fulfillment_ref, fulfillment_request_ref, age_verified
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
| `ROBLOX_PIN_SUPPLIER` | `stock` (default): a value without codes is sold out. `fazercards`: the app buys the missing code. This needs `ROBLOX_PIN_DRIVER=stock` |
| `FAZERCARDS_API_KEY` | Only for `fazercards`. Without it, all gift cards answer 503 and the admin gets an alert |
| `FAZERCARDS_BASE_URL` | Only to change the address. The default is `https://api.fzr.cards/api/v2` |
| `ROBLOX_LOOKUP_DRIVER` | Only for Robux: who checks the username. `mock` for development, `topix` in production |
| `SUPPLIER_DRIVER`, `TOPIX_*` | Only for Robux: `topix` and its settings (`API-CONTRACT.md` Section 7.1) |

`db:seed` adds 20 invented codes per value (`TEST-0010-0001`), and only when `APP_ENV=local`.

## Launch Blockers
- [ ] Buy real gift cards and add the codes on `/admin/roblox/pins`. Then set `ROBLOX_PIN_DRIVER=stock`.
- [ ] Never start production with a copy of a development database: it contains invented codes that look like real stock.
- [ ] Replace the placeholder prices of the three packages with real ones.
- [ ] Only for `ROBLOX_PIN_SUPPLIER=fazercards`: open an account, pay in a balance, and set the backup SKU of every package to `category_id:card_id` (`API-CONTRACT.md` Section 7.1). FazerCards has cards for many countries and names most of them in Robux, so choose the one that fits the name of the package. Then buy one card with a real order.
- [ ] Only for Robux: run `topix:check` for `robux_viaid`, read the notes of Topix, and buy the smallest package for your own account. Look at how long the Robux are "Pending", and correct the notice in `km.js` (`robux`) when it is not right. The seven-day text on the packages comes from `PackageService`.
- [ ] Check that we may resell Roblox gift cards and Robux in Cambodia, and that codes from this supplier work for accounts there.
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
