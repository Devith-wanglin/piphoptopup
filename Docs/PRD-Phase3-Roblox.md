# Phase 3 — Roblox (Gift Card PIN and Robux)

## Goal
Sell two products, which stand next to each other on the page:

| Product | What the customer gets | When the Robux can be spent |
|---|---|---|
| **Roblox Gift Card** | A code on the order page, usually within 3 minutes after the payment. The customer redeems it at `roblox.com/redeem` | At once |
| **Robux Send** | Robux that Topix sends to the username | After 5 to 7 days, because Roblox holds them back ("Pending") |

Roblox has no public API to top up an account. Topix sells both products to us. Gift cards in USD can also come from our own stock of codes.

## In Scope
- Gift cards in Robux (50 to 11000), bought from Topix for each order. `TopixPackageSeeder` adds them. They need no stock.
- Gift cards with a value of $5, $10 and $25 from our own stock. An admin can add more values.
- The customer enters a Roblox username. It only helps support to find the order. It is not looked up, because a gift card works for every account.
- Age gate, encrypted PIN stock, admin page for the stock, alerts when few PINs are left.
- Buying a code for a card in USD from FazerCards when our own stock has none (`ROBLOX_PIN_SUPPLIER=fazercards`, off by default).
- Robux by username through Topix (`SUPPLIER_DRIVER=topix`, off by default), called "Robux Send" on the page. See "Robux Send" below.
- A check of the Roblox account before the payment: picture, names, user ID, age of the account, and whether it is banned. Only for Robux.

## Not Built
- **Finding out whether an account is Roblox Kids, Roblox Select or not age-checked.** Roblox does not publish this. The page explains the difference and asks customers to look at their own account.
- **Refilling the stock automatically.** FazerCards is only asked when an order needs a code. `FazerCardsPinSupplier` follows their public documentation and was not tried with a real account yet.
- **A button to void a PIN.** `PinStockService::markVoid()` exists, but a developer has to call it.

## Age Gate
- The customer must tick "I am 16 or older and I accept the Roblox Terms of Use" before choosing a gift card. For Robux Send, the age is 18, because Topix asks for it.
- The server checks it again: an order without `age_verified: true` is rejected with 400, and `orders.age_verified` keeps the answer.
- This is a promise of the customer and no proof. We do not check documents, and Roblox does not tell us the age of a player.

## Robux Send
A package whose SKU starts with `robux_viaid:` sends Robux. Every other Roblox package is a gift card. Both are on sale at the same time: the customer chooses between "Robux Send" and "Roblox Gift Card" first. A badge on each of them says how fast the Robux can be used.

1. **Stock:** the page says whether Robux are on sale. They are out of stock when no `robux_viaid:` package is active, or when an admin has paused the sale on `/admin/packages?game=roblox`. The page then links to the group in `ROBLOX_STOCK_GROUP_URL`, and nobody can order. While gift cards are on sale, Roblox then opens with them, and "Robux Send" is marked as out of stock.
2. **Which accounts:** the page shows that ROBLOX KIDS, ROBLOX SELECT and "Unchecked" accounts cannot get Robux, and that there is no refund. Since June 2026, Roblox Kids is for ages 5 to 8, Roblox Select for ages 9 to 15, and the standard account for 16 and older after an age check. Topix only sends Robux to players of 18 and older, so the page says 18.
3. **Check of the account:** the customer enters the username and sees the picture, both names, the user ID and the age of the account. The way to the packages stays closed until this has worked. Roblox says whether the account exists and is not banned, and Topix says whether it can deliver to it. The server repeats this check for the order.
4. **Before the payment:** a notice with four points: check the username again, more than 500 Robux need 2-Step Verification and a verified email address in this account, Roblox may need a Gamepass that is on sale in this account, and Roblox may hold the Robux in "Pending" for 5 to 7 days. The point about 2-Step Verification comes again above the pay button when the customer has chosen more than 500 Robux.
5. **After the payment:** Topix gets the order and reports the result later (`API-CONTRACT.md`, Section 4.3). There is no PIN.
6. **When Topix could not deliver:** the order becomes `failed`, and the admin gets an alert to pay the money back.

**Rules of Topix:** they are in the field `info.instructions` of `/topix_game_fields` for `robux_viaid`, and not in the public documents (read on 25 December 2026). The player must be at least 18. More than 500 Robux need 2-Step Verification and a verified email address. Without 2-Step Verification, an account can get 500 Robux a day and 1000 a month, and with it 5000 a day and 10000 a month. `topix:check` does not show this field, only `info.notes`, which is empty for this product.

**Unconfirmed:** the public documents of Topix say "Robux by username" and nothing about a Gamepass or the waiting time. `TopixPackageSeeder` puts Robux on sale at once, so before you run it, run `php artisan topix:check --game=robux_viaid --userid=<username>`. It shows which fields Topix needs. When Topix needs more than the username, the app refuses the order before the payment.

## How a PIN Is Delivered
**A card in Robux** (`RBX-PIN-1000 Robux`)
1. **Before the payment:** the order is only created when Topix sells the card, asks no more than our price, and our balance there is high enough (else 503 `DELIVERY_UNAVAILABLE`).
2. **After the payment:** `FulfillOrderJob` buys the card from Topix and asks for its code at once. When Topix needs more time, `topix:poll-pending` asks again every 10 seconds, and the webhook of Topix does the same.
3. The code is saved encrypted for this order. The order becomes `completed` and the PIN `used`, in one transaction. An order is never `completed` without its code, except when an admin does it by hand.
4. The order status by `public_token` has the code. The page shows it with a copy button and the link to `roblox.com/redeem`.

**A card in USD** (`RBX-PIN-10`)
1. **Before the payment:** the order is only created when a PIN of this value is available, or when FazerCards can sell us the card now (else 422 `PIN_OUT_OF_STOCK`). Nothing is reserved yet, because most open orders are never paid.
2. **After the payment:** `FulfillOrderJob` calls `RobloxPinDriver`. It locks the order and the oldest available PIN, and sets the PIN to `reserved`. Without a PIN, it buys one from FazerCards and saves it as `reserved` for this order.
3. The last steps are the same as for a card in Robux.

**When something goes wrong**
| Case | What happens |
|---|---|
| Topix has the order for a card, but sends no code for 20 minutes (`delivery_unclear`) | Order goes to `manual_review`. Look at the order in the Topix account. If there is a code, send it to the customer and mark the order as completed. Otherwise refund and mark it as failed. A webhook that arrives later still completes the order |
| Topix could not deliver the card | Order becomes `failed`, and the admin gets an alert to pay the money back |
| No PIN left for a card in USD (`OUT_OF_STOCK`) | Order goes to `manual_review`, the admin gets an alert. Add PINs, then mark the order as completed: the customer gets a PIN. Or refund and mark it as failed |
| SKU without a value (`UNSUPPORTED_VALUE`) | Same as above. Correct the SKU first, for example `RBX-PIN-10` |
| The worker stops in the middle | The next try finds the PIN that is already reserved for this order |
| Fewer than 5 PINs left | One Telegram alert per value and day, and a warning on the admin page. No Telegram alert with `ROBLOX_PIN_SUPPLIER=fazercards` |
| FazerCards does not have the card, asks more than our price, or our balance there is too low | Before the payment: 422 `PIN_OUT_OF_STOCK` when it is sold out, else 503 `DELIVERY_UNAVAILABLE`. After it: `manual_review` |
| FazerCards does not answer, or answers with an error of its server | The next try sends the same idempotency key, so the card is never bought twice |
| Nobody knows whether FazerCards has sold the card (`delivery_unclear`), or it needs more than 20 minutes | Order goes to `manual_review`. Look at the order in the FazerCards account. If there is a code, add it to our stock, then mark our order as completed |

Every try is saved in `fulfillment_attempts` and shown on the order page of the admin.

## DB Changes
```
pin_codes:            id, code (encrypted), code_hash (unique), value_usd (null = card in Robux), status (available/reserved/used/void),
                      order_id, used_at, timestamps
fulfillment_attempts: id, order_id, method, status (success/failed), error_message, cost_usd, supplier_ref, timestamps
orders:             + fulfillment_method, fulfillment_supplier, fulfillment_ref, fulfillment_request_ref, age_verified
games:              + robux_paused
```

## API Endpoints
```
POST  /api/roblox/lookup              { username } → name, picture and age of the account. Only for Robux
POST  /api/orders                     game = roblox, player_id = username, age_verified = true. Returns public_token
GET   /api/orders/t/{public_token}    order status. delivered_pin has the code of a completed gift card
POST  /api/orders/{order_number}/pin  { public_token } → { code, value_usd }. Deprecated, the order status has the code
GET   /api/admin/roblox/pins          masked codes + stock per value
POST  /api/admin/roblox/pins          { value_usd, codes[] }
PATCH /api/admin/roblox/robux         { robux_paused }
```
Details: `API-CONTRACT.md` Sections 2.1, 2.3, 2.4, 2.6, 3.3, 4.3, 5.4, 5.8 and 5.9.

## Security Rules (critical)
- Two buyers must NEVER get the same PIN: row locks, and a unique hash that stops the same code from being added twice.
- PINs are encrypted in the database (Laravel `encrypted` cast). Logs and the admin panel only show the last 4 characters.
- The order status has the PIN only at the address with the `public_token`. At the address with the order number it never does, because order numbers can be guessed.
- `APP_KEY` protects the whole stock. Keep a copy in a safe place: without it, no code can be read.

## Settings
| Key | Value |
|---|---|
| `ROBLOX_PIN_DRIVER` | Only for cards in USD: `mock` for development without real payments. `stock` in production, after the invented codes are gone and real ones are added. With `BAKONG_DRIVER=real`, `mock` answers 503 |
| `ROBLOX_PIN_SUPPLIER` | Only for cards in USD: `stock` (default): a value without codes is sold out. `fazercards`: the app buys the missing code. This needs `ROBLOX_PIN_DRIVER=stock` |
| `FAZERCARDS_API_KEY` | Only for `fazercards`. Without it, all gift cards in USD answer 503 and the admin gets an alert |
| `FAZERCARDS_BASE_URL` | Only to change the address. The default is `https://api.fzr.cards/api/v2` |
| `ROBLOX_LOOKUP_DRIVER` | Only for Robux: who checks the account. `mock` for development, `topix` in production. `roblox` shows real accounts without a Topix key |
| `ROBLOX_STOCK_GROUP_URL` | Only for Robux: link to the Telegram or Facebook group where customers read when they are back in stock. Without it, the page shows no link |
| `SUPPLIER_DRIVER`, `TOPIX_*` | For Robux and for gift cards in Robux: `topix` and its settings (`API-CONTRACT.md` Section 7.1) |

`db:seed` adds 20 invented codes per value (`TEST-0010-0001`), and only when `APP_ENV=local`.

## Launch Blockers
- [ ] Gift cards in Robux: buy the smallest one (50 Robux) with a real order, and redeem its code. The documentation of Topix calls the code `voucher`, and nobody has seen a real answer yet. When the name is wrong, the log says `topix.voucher.missing` with the names of all fields.
- [ ] Only for cards in USD: buy real gift cards and add the codes on `/admin/roblox/pins`. Then set `ROBLOX_PIN_DRIVER=stock`.
- [ ] Never start production with a copy of a development database: it contains invented codes that look like real stock.
- [ ] Only for cards in USD: replace the placeholder prices of the three packages with real ones. `TopixPackageSeeder` switches them off while `ROBLOX_PIN_DRIVER=mock`.
- [ ] Only for `ROBLOX_PIN_SUPPLIER=fazercards`: open an account, pay in a balance, and set the backup SKU of every package to `category_id:card_id` (`API-CONTRACT.md` Section 7.1). FazerCards has cards for many countries and names most of them in Robux, so choose the one that fits the name of the package. Then buy one card with a real order.
- [ ] Only for Robux: run `topix:check` for `robux_viaid`, read the notes of Topix, and buy the smallest package for your own account. Look at how long the Robux are "Pending", and correct the notice in `km.js` (`robux`) when it is not right. The seven-day text on the packages comes from `PackageService`. The green sign on the page says that Robux are sent fast (`robux.inStock`), so one of the two texts has to change.
- [ ] Only for Robux: create the group for `ROBLOX_STOCK_GROUP_URL`, and tell the admins to pause the sale when Topix has no Robux.
- [ ] Only for Robux: more than 30 customers per minute with a new username are too many for the public API of Roblox (measured on 24 December 2026). Roblox also says that these addresses can change without a notice. Look for "status code 429" in the log after a promotion.
- [ ] Check that we may resell Roblox gift cards and Robux in Cambodia, and that codes from this supplier work for accounts there.
- [ ] Decide what to do when a customer says that a code does not work. A code cannot be returned, and `used_at` only proves when we showed it.

## Acceptance Criteria
- [x] An order without the age confirmation is rejected by the page and by the server
- [x] The PIN appears after the payment, and only for the customer who ordered
- [x] The page shows Robux Send and the gift cards next to each other, and says for both how long the customer has to wait
- [x] Concurrency: 40 parallel deliveries for 20 PINs on MySQL 8 gave 20 orders 20 different PINs, and 20 orders went to `manual_review`. Three runs on 2026-12-23. Ten workers with the same order used one PIN
- [x] An alert when fewer than 5 PINs are left
- [x] Robux Send: with an unknown, banned or refused account, or while the sale is paused, nobody gets to the payment. The page and the server both stop it
- [x] An admin can add PINs and see the stock
- [ ] One real purchase of a gift card from Topix, with a code that Roblox accepts
- [ ] One real order for Robux

## Definition of Done
One real purchase of a gift card and one of Robux Send tested, enough balance at Topix, and an admin knows what to do with an order in manual review. For cards in USD also: real codes in the stock, and an admin knows how to refill it.
