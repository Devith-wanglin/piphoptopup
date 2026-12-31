# 📄 `docs/API-CONTRACT.md` — ពេញលេញ (Phase 1 + 2 + 3)

> ខាងក្រោមនេះជា **API-CONTRACT.md ពេញលេញ** គ្របដណ្តប់ទាំង ៣ phase។ Copy ទាំងស្រុងចូល `docs/API-CONTRACT.md`។

---

```markdown
# API-CONTRACT.md — Top-Up Game Web App (Cambodia)

> Contract between backend (Laravel) and frontend (React).
> Every endpoint MUST be implemented exactly as described.
> Any change → update this file first, then code.

**Base URL (local):** `http://localhost/api`
**Base URL (production):** `https://<your-domain>/api`
**Content-Type:** `application/json`
**Auth:** public endpoints need no login. Every admin endpoint except `POST /admin/login` needs a Laravel Sanctum Bearer token (see Section 5).

**Last updated:** 2026-12-26, Phase 3 (payments with AnajakPay, see Sections 2.3, 2.4, 4.2 and 4.4)

---

## 1. Common

### Headers (all requests)
```
Content-Type: application/json
Accept: application/json
```
Admin requests also need `Authorization: Bearer <token>` (see Section 5). Requests that use the account of a customer need the session cookie and a CSRF token (see 2.8), and `POST /api/orders` accepts an `Idempotency-Key` (see 2.3).

### Success response shapes
- **Flat object** for most endpoints (see per-endpoint spec).
- **`{ "data": ... }`** for `GET /api/orders/t/{public_token}`, `/api/auth/*` except logout, `GET /api/my/orders` and all `/admin/*` endpoints except logout. Lists have a second key next to `data`: `meta` or `game`.
- **`{ "ok": true }`** for webhooks, `POST /api/auth/logout` and `POST /admin/logout`.

### Error response shape (always this exact structure)
```json
{
  "error": {
    "code": "ERROR_CODE_ENUM",
    "message": "Human-readable message",
    "details": { }
  }
}
```
`details` is optional (used for validation errors).

### Standard error codes
| Code | HTTP | When |
|---|---|---|
| `VALIDATION_FAILED` | 400 | FormRequest validation failed |
| `VALIDATION_FAILED` | 422 | admin asked for an order status change that is not allowed (see 5.4) |
| `INVALID_PLAYER` | 422 | Game lookup says ID invalid |
| `LOOKUP_UNAVAILABLE` | 503 | The player cannot be checked right now: no answer from the supplier or from Roblox, a missing or rejected key, or a mock driver in production |
| `PACKAGE_NOT_FOUND` | 404 | package_id not found / inactive |
| `GAME_NOT_FOUND` | 404 | game slug not found / inactive |
| `PAYMENT_UNAVAILABLE` | 503 | payment gateway cannot generate a QR, or ABA Pay is not set up (see 4.6); no order is saved |
| `ORDER_NOT_FOUND` | 404 | `public_token` or `order_number` not found, or order `id` not found in the admin API |
| `ORDER_ALREADY_PAID` | 409 | duplicate payment attempt (reserved, Phase 1 never sends it) |
| `ORDER_EXPIRED` | 410 | KHQR expired, need new order (reserved, Phase 1 sends 200 with `failed` and `payment_expired`) |
| `PIN_OUT_OF_STOCK` | 422 | Roblox: our stock has no code of this value, and we cannot buy one either |
| `OUT_OF_STOCK` | 409 | The supplier confirmed that the package cannot be bought now (see 7.1). No QR was created and no order was saved |
| `SUPPLIER_CHECK_UNAVAILABLE` | 503 | Nobody can tell right now whether the supplier can deliver this package: its stock data is old, its check failed, the mapping is not verified, or its live quote failed. No QR was created and no order was saved |
| `DELIVERY_UNAVAILABLE` | 503 | This package cannot be delivered right now, so no order is saved: a mock driver in production, a missing or rejected key, a wrong SKU, a supplier that does not have the product (see 7.1), or Robux while an admin has paused their sale (see 5.9) |
| `ACCOUNT_BANNED` | 422 | Robux: Roblox has closed this account |
| `ACCOUNT_NOT_ELIGIBLE` | 422 | Robux: the account exists, but Topix cannot deliver to it, or Limblox's quote says it cannot receive Robux now (age check not done) |
| `ACCOUNT_RECEIVE_LIMIT` | 422 | Robux with Limblox: Roblox's receive limit stops this account from getting more Robux now (`receive_limit_exceeded`) |
| `GROUP_NOT_ELIGIBLE` | 422 | Robux by Group Payout: this account has not been in a group of a seller for long enough (see 3.4) |
| `GAMEPASS_NOT_FOUND`, `GAMEPASS_NOT_OWNED`, `GAMEPASS_USED`, `GAMEPASS_NOT_FOR_SALE`, `GAMEPASS_WRONG_PRICE` | 422 | Robux by Gamepass: nobody could buy this gamepass (see 2.3). The customer can repair it and try again |
| `IDEMPOTENCY_KEY_REUSED` | 409 | This `Idempotency-Key` already belongs to another order: other customer, package, player, zone or payment method (see 2.3). The answer has no data of that order |
| `CSRF_TOKEN_MISMATCH` | 419 | A page of the shop sent no CSRF token or an old one (see 2.8) |
| `RATE_LIMITED` | 429 | too many requests |
| `MAPPING_NOT_FOUND` | 404 | admin: this mapping does not exist, or not any more (see 5.10) |
| `MAPPING_OUTDATED` | 409 | admin: the SKU of the package is not the one that the admin has checked (see 5.10) |
| `SUPPLIER_NOT_FOUND` | 404 | admin: no supplier with this code (see 5.11) |
| `SYNC_IN_PROGRESS` | 409 | admin: the stock of this supplier is being checked already (see 5.11) |
| `ALERT_NOT_FOUND` | 404 | admin: this alert does not exist (see 5.12) |
| `ALERT_STATE_INVALID` | 409 | admin: the alert is already resolved or suppressed, so it cannot be acknowledged or resolved again (see 5.12) |
| `ISSUE_NOT_FOUND` | 404 | admin: this issue does not exist in the Action Center, or the order is no longer actionable (see 5.13) |
| `ISSUE_STATE_INVALID` | 409 | admin: the issue is already resolved or suppressed, so it cannot be acknowledged or resolved again (see 5.13) |
| `ROUTING_DISABLED` | 403 | admin: manual supplier routing is off (`INVENTORY_ROUTING_ENABLED=false`, see 5.14) |
| `ROUTING_OWNER_ONLY` | 403 | admin: only the owner account may see routing candidates or approve a routing decision (see 5.14) |
| `ROUTING_2FA_REQUIRED` | 403 | admin: the owner is signed in without a verified 2FA code, or 2FA is not confirmed yet (see 5.14) |
| `ORDER_NOT_ROUTABLE` | 409 | admin: the order was already sent or bound to a supplier, is not paid, has an attempt, a payment mismatch or unclear delivery, or has finished routing (see 5.14) |
| `ROUTING_DECISION_EXISTS` | 409 | admin: an active routing decision already exists for this order (see 5.14) |
| `ROUTING_CANDIDATE_INVALID` | 422 | admin: the chosen mapping is not a verified mapping of this package and supplier, or is the preferred supplier (see 5.14) |
| `ROUTING_CONSENT_REQUIRED` | 422 | admin: routing a `robux_viaid:*` order to Topix needs a non-empty `customer_consent_note` (D4, see 5.14) |
| `ROUTING_REVALIDATION_FAILED` | 409 | admin: the chosen supplier could not be revalidated right before submission; no supplier order was sent (see 5.14) |
| `WEBHOOK_INVALID_SIGNATURE` | 401 | A wrong AnajakPay hash, or a Topix or Limblox signature that is missing, wrong or older than 5 minutes. Never for the webhook of PayWay, which has no signature (see 4.6) |
| `UNAUTHENTICATED` | 401 | admin route without a valid token, customer route without a session, or wrong login |
| `FORBIDDEN` | 403 | valid token of a user who is not an admin, or a customer login that does not come from a page of the shop (see 2.8) |
| `NOTIFICATION_UNAVAILABLE` | 503 | production cannot send admin alerts (`TG_DRIVER=log`, or no token or chat ID). It only appears in the failed queue jobs, never in an answer to a client |
| `SERVER_ERROR` | 500 | unexpected error (set by the frontend, see below) |

**Exception to the error shape:** an unexpected error (500), an unknown address (404) and a wrong method (405) return Laravel's own JSON, `{ "message": "..." }`, without `error`. The frontend gives every answer without `error.code` the code `SERVER_ERROR`.

### Rate limiting
Every line has its own counter, so a customer who waits for a payment does not use up the limit for new orders.

| Endpoint | Limit |
|---|---|
| `POST /api/orders` | 10 / minute / IP, or per customer when logged in |
| `POST /api/auth/register` | 10 / minute / IP |
| `POST /api/auth/login` | 5 / minute / email address and IP (starts again after a successful login), and 20 / minute / IP |
| `GET /api/auth/me`, `POST /api/auth/logout`, `GET /api/my/orders` | 60 / minute / customer, together |
| `POST /api/mlbb/lookup` | 20 / minute / IP |
| `POST /api/freefire/lookup` | 20 / minute / IP |
| `POST /api/roblox/lookup` | 20 / minute / IP |
| `GET /api/orders/t/{public_token}` | 60 / minute / order and IP, and 600 / minute / IP for all orders together |
| `GET /api/games`, `GET /api/packages` | 60 / minute / IP, together |

- Customers on the same Wi-Fi, and many phones of one mobile carrier, share an IP address. That is why the status limit counts per order: one waiting customer asks up to 24 times per minute.
- `POST /api/webhooks/topix`, `POST /api/webhooks/limblox`, `POST /api/webhooks/gamecore`, `POST /api/webhooks/anajakpay` and `POST /api/webhooks/payway`: `300 requests / minute / IP` each, because all of them come from the servers of the supplier or payment companies. The one of PayWay has no signature, so it also asks PayWay at most once in 3 seconds about the same order.
- `POST /admin/login`: `10 requests / minute / IP`. Successful logins count too.
- All other `/admin/*` endpoints: `120 requests / minute / admin`.
- `GET /admin/orders/{id}/routing-candidates`: `30 requests / minute / IP` (own counter). `POST /admin/orders/{id}/routing-decisions`: `10 requests / minute / IP` (own counter).
- The admin limits have their own counters, so customers behind the same IP address never lock an admin out.
- 429 response includes `Retry-After` header.
- `GET /healthz` and `GET /up` have no limit.

### Order status enum (all phases)
`pending_payment` → `paid` → `processing` → `completed`
Failure branches: `manual_review`, `failed`
(Expired before payment → `failed` with `failure_reason = payment_expired`)

### Delivery time
- MLBB: a few seconds with Smile.one, up to 3 minutes with Topix, about 2 minutes with The Nexus (the times that they publish)
- Free Fire: up to 3 minutes with Topix, 1–5 seconds with the mock driver
- Robux: Topix needs up to 3 minutes too, but Roblox can hold Robux back for 5 to 7 days before the player can spend them
- Roblox gift card in Robux: Topix needs up to 3 minutes for the code. After that, the player can spend the Robux at once
- Roblox gift card in USD: 1–5 seconds from our own stock. A code that is bought from FazerCards can take longer
- An order stays in `processing` while the supplier delivers. After 20 minutes, it goes to `manual_review`. For Robux, this takes 8 days

### Timestamps
- ISO 8601 UTC: `2025-01-01T12:00:00Z`

### Days
- A day is a day in Cambodia (`Asia/Phnom_Penh`, always UTC+7): midnight to midnight there, which is 17:00 UTC of the day before until 16:59:59 UTC.
- This applies to the date and the counter in the order number, to `from` and `to` of the admin order list, and to `date` of the daily report. An order from 23:59 and one from 00:00 in Cambodia are on two different days.
- Timestamps stay in UTC. The admin panel shows them in Cambodian time.

### Amounts
- USD: **string** with 2 decimals (`"0.99"`)
- KHR: **integer** (`4000`), rounded to the nearest 100 riel (`0.99 × 4000 = 3960` → `4000`)

### Order number format
`TKH-YYYYMMDD-NNNN` (e.g., `TKH-20250101-0001`). The date is the day in Cambodia, and the counter starts again at midnight there.

### Public token
Order numbers are sequential, so anyone can guess them. Every order therefore also has a `public_token`, a random UUID version 4 (122 random bits), for example `3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11`.

- Only the answer to `POST /api/orders` contains it. No other endpoint returns it, not even to an admin.
- The guest reads the order with `GET /api/orders/t/{public_token}` (Section 2.4). Whoever has the token can read the order and the PIN of a Roblox order (Section 2.6), so treat it like a password: do not log it, and do not put it in alerts.
- Anything secret, such as a PIN, may only be returned to someone who proves that they own the order. No address opens an order by its number alone.

### Never expose to guest frontend
`cost_price`, `cost_price_snapshot`, `supplier_sku`, `backup_sku`, `raw_payload`, `md5_hash`, internal admin notes, supplier name.

---

## 2. Shared Endpoints (all phases)

### 2.1 List Games (public)
```
GET /api/games
```
Returns active games with their `input_type`, `region_notice` and `delivery_types`. Roblox also has `robux_send`. Frontend uses this to render the game selector and adapt the checkout form.

**Success 200**
```json
{
  "games": [
    {
      "slug": "mlbb",
      "name": "Mobile Legends: Bang Bang",
      "input_type": "uid_zone",
      "region_notice": "Global / Cambodia",
      "is_active": true,
      "delivery_types": ["api_direct"]
    },
    {
      "slug": "freefire",
      "name": "Garena Free Fire",
      "input_type": "uid",
      "region_notice": "Supports KH / SG / MY / PH accounts",
      "is_active": true,
      "delivery_types": ["api_direct"]
    },
    {
      "slug": "roblox",
      "name": "Roblox",
      "input_type": "username",
      "region_notice": "Gift card code. You redeem it yourself at roblox.com/redeem",
      "is_active": true,
      "delivery_types": ["api_direct", "pin_stock"],
      "robux_send": {
        "in_stock": true,
        "routes": ["instant_transfer", "gamepass"],
        "group_url": "https://t.me/your_group"
      }
    }
  ]
}
```

`delivery_types` says how the active packages of the game are delivered: `api_direct` goes into the account of the player, `pin_stock` is a gift card code. Only Roblox can have both, for Robux and gift cards. The list is empty while no package is active.

`robux_send` is only about Robux. The stock of gift cards is separate.
| Field | Meaning |
|---|---|
| `in_stock` | `true` when Robux by Instant Transfer are on sale: an active package has a SKU that starts with `robux_viaid:`, and no admin has paused the sale (5.9). It does not look at our balance at the supplier. `POST /api/orders` does |
| `routes` | The routes that customers can choose now, in this order: `instant_transfer`, `group_payout`, `gamepass`. A route is on sale when it has an active package and no admin has stopped it (5.9). A page that does not find this field only offers Instant Transfer |
| `group_url` | The group where customers read when Robux are back in stock (`ROBLOX_STOCK_GROUP_URL`). `null` when it is not set, and the page then shows no link |

**Checkout form per `input_type`**
| `input_type` | Fields | Lookup |
|---|---|---|
| `uid_zone` | User ID + Zone ID | `POST /api/mlbb/lookup` |
| `uid` | one Player ID (UID) | `POST /api/freefire/lookup` |
| `username` | Roblox username, age confirmation | Robux: `POST /api/roblox/lookup`. Gift card: none |

The frontend does not show a game that it does not know.

---

### 2.2 List Packages (public)
```
GET /api/packages?game=mlbb
```
**Query params**
| Param | Required | Values |
|---|---|---|
| `game` | yes | `mlbb` \| `freefire` \| `roblox` |

**Success 200** (example MLBB)
```json
{
  "game": {
    "slug": "mlbb",
    "name": "Mobile Legends: Bang Bang",
    "input_type": "uid_zone",
    "region_notice": "Global / Cambodia"
  },
  "packages": [
    {
      "id": 1,
      "name": "56 Diamonds",
      "sku": "MLBB-DIA-56",
      "sell_price_usd": "0.99",
      "sell_price_khr": 4000,
      "badge_note": null,
      "delivery_type": "api_direct",
      "delivery_time": "1-5 seconds"
    },
    {
      "id": 2,
      "name": "Weekly Diamond Pass",
      "sku": "MLBB-WDP",
      "sell_price_usd": "1.49",
      "sell_price_khr": 6000,
      "badge_note": "Max stack 10 weeks",
      "delivery_type": "api_direct",
      "delivery_time": "1-5 seconds"
    },
    {
      "id": 3,
      "name": "Twilight Pass",
      "sku": "MLBB-TWLIGHT",
      "sell_price_usd": "9.99",
      "sell_price_khr": 40000,
      "badge_note": "1x per account",
      "delivery_type": "api_direct",
      "delivery_time": "1-5 seconds"
    }
  ],
  "payment_methods": ["aba_khqr", "bakong_khqr"]
}
```

**Failure 404**
```json
{
  "error": {
    "code": "GAME_NOT_FOUND",
    "message": "Game not found or inactive"
  }
}
```

**Backend notes**
- Only `is_active = true`.
- Never return `cost_price`.
- `sell_price_khr` = `sell_price_usd × EXCHANGE_RATE` (config), rounded to the nearest 100 riel.
- `delivery_type` is `pin_stock` for a Roblox gift card and `api_direct` for everything else, Robux included.
- `payment_methods` is what the customer can choose for the order (2.3). The page selects the first one. `aba_khqr` is only there when ABA PayWay is set up (4.6), and always with the mock.
- `delivery_time` is an English text that the frontend translates: `5-60 seconds` for Robux by Instant Transfer when Limblox delivers it, `A few minutes` for Group Payout, `5-7 days` for Gamepass, `Up to 7 days` for Robux Send on Topix, `1-3 minutes` for everything else from Topix, gift cards in Robux included, else `1-5 seconds`. The SKU and `ROBLOX_SUPPLIER_DRIVER` decide.
- **Routes of Robux:** the SKU names the route and the amount: `robux_viaid:100` (Instant Transfer), `robux_group:100` (Group Payout, from 100) and `robux_gamepass:100` (Gamepass, from 25). Packages of a route that is not on sale, and packages below the minimum of their route, are not in the list. A gamepass package also has `gamepass_price_robux`: the exact price that the gamepass of the customer must have, because Roblox keeps 30 %.
- **Robux:** before the customer can pay, the frontend must show the username again. It must also say that the account needs Roblox's one-time age check, and that Roblox limits how many Robux an account can receive: with 2-Step Verification up to 5,000 Robux a day and 10,000 a month, without it 500 a day and 1,000 a month. Before payment the server checks with Limblox that the account can receive this amount; otherwise the customer reads 422 `ACCOUNT_NOT_ELIGIBLE` or `ACCOUNT_RECEIVE_LIMIT`.

---

### 2.3 Create Order + Generate KHQR (public)
```
POST /api/orders
```

**Header (optional)**
```
Idempotency-Key: 0b7c2a54-6f0e-4a53-9d0c-2f1f6f3f9f10
```
- 16 to 64 letters, digits, `-` or `_`. Anything else → 400 `VALIDATION_FAILED`. The frontend makes a new **random** key, for example `crypto.randomUUID()`, for every purchase, and sends the same key when it repeats the request.
- The same key again, from the same customer (or again from a guest), with the same `package_id`, `player_id`, `zone_id`, `payment_method` and `gamepass_id` → **200** with the same answer as the first time, with the current `status`. There is no second order, and no lookup, gateway or supplier is asked.
- The same key with anything else → **409** `IDEMPOTENCY_KEY_REUSED`.
- Treat the key like the `public_token`: whoever has it and knows the player can get the token. Do not log it.
- Robux: the order keeps the username that the account has now. A repeated request with a previous username is therefore a 409.

**Request body (Phase 1 — MLBB)**
```json
{
  "game": "mlbb",
  "package_id": 1,
  "player_id": "123456789",
  "zone_id": "1234",
  "payment_method": "aba_khqr"
}
```

**Request body (Phase 2 — Free Fire)**
```json
{
  "game": "freefire",
  "package_id": 25,
  "player_id": "123456789"
}
```

**Request body (Phase 3 — Roblox gift card)**
```json
{
  "game": "roblox",
  "package_id": 51,
  "player_id": "Builder_KH",
  "age_verified": true
}
```

**Request body (Phase 3 — Robux by Gamepass)**
```json
{
  "game": "roblox",
  "package_id": 60,
  "player_id": "Builder_KH",
  "age_verified": true,
  "gamepass_id": "123456789"
}
```
`gamepass_id` is the number in the address of the gamepass, 1 to 18 digits as a text. Only a package with a `robux_gamepass:` SKU uses it. Before the QR is created, the server asks Roblox (`GET https://apis.roblox.com/game-passes/v1/game-passes/{id}/product-info`, no key, 5 seconds):

| Problem | Answer 422 |
|---|---|
| no number, or Roblox does not know it | `GAMEPASS_NOT_FOUND` |
| it belongs to another account or to a group | `GAMEPASS_NOT_OWNED` |
| an earlier order with this gamepass was paid. Roblox sells a gamepass only once to each account | `GAMEPASS_USED` |
| it is not for sale | `GAMEPASS_NOT_FOR_SALE` |
| its price is not exactly `gamepass_price_robux` (2.2) | `GAMEPASS_WRONG_PRICE` |

When Roblox does not answer: 503 `LOOKUP_UNAVAILABLE`. For Group Payout, an account that no group can pay now gets 422 `GROUP_NOT_ELIGIBLE`: **nobody pays and then waits for days** (owner's decision of 31 December 2026).

Every answer about an order of Robux has two more fields, here and in 2.4 while the order is open: `robux_route`, and `gamepass` (`{ "id": "123456789", "price_robux": 143 }`, or `null`).

While such an order of Instant Transfer is open, `takes_minutes: true` says that it arrives in minutes and not in seconds. Usually the field is missing.

**Validation rules (server-side, always re-validated)**
| Field | Phase 1 | Phase 2 | Phase 3 |
|---|---|---|---|
| `game` | must = `mlbb` | must = `freefire` | must = `roblox` |
| `package_id` | exists + active + belongs to game | same | same |
| `player_id` | digits, 6–15 chars | digits, 6–15 chars | username: 3–20 letters and digits, one underscore allowed, not at the start or the end |
| `zone_id` | digits, 2–5 chars | not required, ignored when sent | same as Phase 2 |
| `payment_method` | optional: `aba_khqr` or `bakong_khqr` (default) | same | same |
| `age_verified` | ignored | ignored | must be `true`: the customer accepts the Roblox terms and is 18 or older for Robux Send, 16 or older for a gift card |

**Success 201**
```json
{
  "public_token": "3f0f8a52-6d0c-4b52-9b5e-0c6a3f3f2a11",
  "order_number": "TKH-20250101-0001",
  "status": "pending_payment",
  "game": "mlbb",
  "package_name": "56 Diamonds",
  "delivery_type": "api_direct",
  "player_id": "123456789",
  "zone_id": "1234",
  "player_name": "ProGamerKH",
  "amount_usd": "0.99",
  "amount_khr": 4000,
  "payment": {
    "method": "bakong",
    "qr_string": "000201010212...",
    "qr_image_url": "https://api-bakong.../qr/TKH-20250101-0001.png",
    "deeplink_url": null,
    "expires_at": "2025-01-01T12:30:00Z",
    "reference": "TKH-20250101-0001"
  },
  "created_at": "2025-01-01T12:00:00Z"
}
```

**Failure 422 — invalid player**
```json
{
  "error": {
    "code": "INVALID_PLAYER",
    "message": "Player ID or Zone ID not found"
  }
}
```
For Free Fire, the message is `Player UID not found`. For Robux, it is `Roblox username not found`. Robux can also answer 422 `ACCOUNT_BANNED` and `ACCOUNT_NOT_ELIGIBLE` (3.3), and an order can answer 422 `ACCOUNT_RECEIVE_LIMIT` when Roblox's receive limit stops the account from getting that amount now.

**Failure 404 — package not found**
```json
{
  "error": {
    "code": "PACKAGE_NOT_FOUND",
    "message": "Package is not available"
  }
}
```

**Failure 422 — Roblox gift card out of stock**
```json
{
  "error": {
    "code": "PIN_OUT_OF_STOCK",
    "message": "This gift card is out of stock. Please choose another value or try again later."
  }
}
```

**Failure 409 — the package is out of stock**
```json
{
  "error": {
    "code": "OUT_OF_STOCK",
    "message": "This package is currently out of stock. Please choose another package."
  }
}
```

**Failure 503 — nobody can verify right now whether the supplier can deliver this package**
```json
{
  "error": {
    "code": "SUPPLIER_CHECK_UNAVAILABLE",
    "message": "We cannot verify availability right now. Please try again shortly."
  }
}
```

**Failure 503 — the package cannot be delivered right now (every game)**
```json
{
  "error": {
    "code": "DELIVERY_UNAVAILABLE",
    "message": "Unable to deliver this package right now. Please try again later."
  }
}
```
- `OUT_OF_STOCK` and `SUPPLIER_CHECK_UNAVAILABLE` never name the supplier, an internal ID or the error of a supplier. The frontend shows the Khmer text of each code (`km.errors`).

**Backend notes**
- **Always re-validate player lookup server-side** before creating order. Never trust client `player_name`.
- Free Fire: `player_name` is the nickname from the lookup, and `zone_id` is `null` in every response.
- `delivery_type` says whether the order is a gift card (`pin_stock`) or goes into the account of the player (`api_direct`).
- Robux: the account is checked again as in 3.3, with the same errors. `player_id` is the username that the account has now, also when the customer sent a previous one. The supplier gets this username. `player_name` is the display name.
- Robux: while an admin has paused the sale → 503 `DELIVERY_UNAVAILABLE` (5.9).
- Gift card: it works for every account, so the username is not looked up. `player_name` is the username too, and it only helps support.
- **Sellability guard (`INVENTORY_GUARD=enforce`):** before the QR is created, `SellabilityGuard` reads our own tables only. A package of Topix that is missing from a fresh price list → 409 `OUT_OF_STOCK`. Old data, a failed check, or a mapping that is missing, disabled or not verified → 503 `SUPPLIER_CHECK_UNAVAILABLE`. A listed product of Topix in a fresh price list (`UNKNOWN`) is sold. For Limblox, a fresh pool that cannot fill this package → 409 `OUT_OF_STOCK`; while the pool is stale or its check failed, the live quote decides. With `INVENTORY_GUARD=log` the same decision is only written to the log (`inventory.guard`) and the order is created. `off` (default) does nothing. See 7.1.
- Gift card: the customer reads the PIN with the `public_token` of this answer (2.6), so keep it on the device.
- Gift card: an order needs at least one available code of its value, or a card that FazerCards can sell us now. This is only a check and no reservation, because most open orders are never paid. When two customers pay for the last code, the second order goes to `manual_review`.
- Everything except gift cards: `SmileOneService::assertCanDeliver()` checks the supplier before the order is saved. If it cannot deliver the package → 503 `DELIVERY_UNAVAILABLE` (see 7.1). When a quote of Limblox says `no_stock` → 409 `OUT_OF_STOCK`. When the quote cannot be obtained or is unusable, or the price list of Topix does not answer → 503 `SUPPLIER_CHECK_UNAVAILABLE`. `ACCOUNT_*` stays as it is.
- `order_number` = `TKH-YYYYMMDD-NNNN` (counter per day, unique).
- `amount_khr` = `amount_usd × EXCHANGE_RATE` (config `BAKONG_EXCHANGE_RATE`), rounded to the nearest 100 riel.
- Call `BakongService::generateQr($order)` to get `qr_string`. If it fails → 503 `PAYMENT_UNAVAILABLE`, do NOT save the order.
- `payment.qr_image_url` is nullable. When it is `null`, the frontend renders the QR from `qr_string`.
- `payment.deeplink_url` opens the ABA app with this payment, for example `abamobilebank://ababank.com?type=payway&qrcode=...`. It is `null` for every Bakong KHQR, for the mock, and when PayWay sent no usable link. Only `abamobilebank://` and `https://` links get through, because the page makes a link of it. The frontend always shows the QR too.
- `BAKONG_DRIVER=mock` (default) returns `MOCK-KHQR|<order_number>|<amount_khr>|KHR` with `qr_image_url = null`. It cannot be paid and is for dev and test only. In production it is refused with 503 `PAYMENT_UNAVAILABLE`.
- `BAKONG_DRIVER=anajakpay` returns a KHQR from AnajakPay in USD (4.4). Then `payment.method` is `anajakpay`, and `reference` is the name of the order there.
- `payment_method: aba_khqr` (ABA Pay) always goes to ABA PayWay (4.6), whatever `BAKONG_DRIVER` says, except that `mock` makes a mock QR for it too. Then `payment.method` is `aba_khqr`, and `reference` is the `tran_id` there. While ABA Pay is not set up → 503 `PAYMENT_UNAVAILABLE`, and 2.2 does not offer it.
- KHQR expires in 30 minutes, after about 3 minutes with AnajakPay, and with ABA Pay as soon as the QR of PayWay says so, but never later than 30 minutes. Store `expires_at`, and never calculate it in the frontend.
- If player invalid → do NOT create order, do NOT generate QR.
- Guest checkout needs no account. With the session of a customer (2.8), the order is saved with the `user_id` of this customer. A `user_id` in the body is ignored.
- A browser on a page of the shop must send the CSRF token (2.8), also for a guest. Otherwise → 419 `CSRF_TOKEN_MISMATCH`.

---

### 2.4 Poll Order Status (public)
```
GET /api/orders/t/{public_token}
```

**Path params**
- `public_token`: the UUID from the answer to `POST /api/orders`

An order cannot be read by its order number: anyone could guess the number. `GET /api/orders/{order_number}` was removed in v1.8 and answers 404.

**Success 200 — pending_payment**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "pending_payment",
    "game": "mlbb",
    "package_name": "56 Diamonds",
    "delivery_type": "api_direct",
    "player_id": "123456789",
    "zone_id": "1234",
    "player_name": "ProGamerKH",
    "amount_usd": "0.99",
    "amount_khr": 4000,
    "payment": {
      "method": "bakong",
      "qr_string": "000201010212...",
      "qr_image_url": "https://...",
      "deeplink_url": null,
      "expires_at": "2025-01-01T12:30:00Z"
    },
    "supplier_ref": null,
    "delivered_pin": null,
    "created_at": "2025-01-01T12:00:00Z",
    "paid_at": null,
    "completed_at": null
  }
}
```

**Success 200 — paid / processing**

Same fields as `pending_payment`, without the `payment` block.

**Success 200 — completed (API direct delivery)**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "completed",
    "supplier_ref": "SMLE-XYZ-123",
    "paid_at": "2025-01-01T12:01:30Z",
    "completed_at": "2025-01-01T12:01:33Z"
  }
}
```

**Success 200 — completed (Roblox gift card, only at `/orders/t/{public_token}`)**
```json
{
  "data": {
    "order_number": "TKH-20250101-0002",
    "status": "completed",
    "supplier_ref": "PIN-12",
    "delivered_pin": "ABCD-1234-5678",
    "paid_at": "2025-01-01T12:01:30Z",
    "completed_at": "2025-01-01T12:01:50Z"
  }
}
```
- `delivered_pin` is the code that the customer redeems at `https://www.roblox.com/redeem`. It is `null` when an admin has sent the code to the customer in another way.
- The answers at `/orders/t/{public_token}` have `Cache-Control: no-store`. The frontend shows the code, but never saves it on the device.
- An order for Robux Send (`delivery_type` = `api_direct`) has no code.

**Success 200 — manual_review**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "manual_review",
    "paid_at": "2025-01-01T12:01:30Z",
    "note": "We are processing your order manually. Please wait."
  }
}
```

**Success 200 — failed**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "failed",
    "failure_reason": "payment_expired",
    "note": "Payment was not received in time. Please create a new order."
  }
}
```

**Failure 404**
```json
{
  "error": {
    "code": "ORDER_NOT_FOUND",
    "message": "Order not found"
  }
}
```

**Backend notes**
- **Live check:** the address with the `public_token` first asks the payment gateway about an order whose payment is still open: at most every 5 seconds per order at Bakong and every 3 seconds at AnajakPay and PayWay (every 10 seconds after `expires_at`), with one try of 3 seconds. After a failed try, no order of this gateway is asked about in this way for 30 seconds. So a payment is found within seconds even when no scheduler is running, and a problem at the gateway never breaks this answer. The address with the order number does not ask, because these numbers can be guessed. The mock is never asked.
- Expiry on poll: a `pending_payment` order past its `expires_at` is set to `failed` with `failure_reason = payment_expired` under a row lock, then the failed shape is returned.
- A `failed` order with `failure_reason = payment_expired` can still become `paid` or `manual_review`, when a payment is found after `expires_at` (Section 4.2) or a webhook arrives late. The frontend should tell customers who have already paid to wait instead of paying again.
- A `failed` order with another `failure_reason` was paid. The customer gets the money back from an admin, so the frontend must send them to the support.
- Guest access (no auth). A wrong or unknown token gets the same 404 as an unknown order number.
- The browser keeps the token together with the last order (`localStorage`), so a customer who returns from the bank app finds the order again.
- Frontend poll interval: 3s after each answer. The rate limit allows 60 requests per minute and order. After a 429, the frontend waits for `Retry-After`.
- The frontend stops polling when the order is `completed`, `manual_review` or `failed` for another reason than `payment_expired`, 5 minutes after `expires_at`, or 5 minutes after it first saw the payment. After that, the customer can check again with a button.
- The frontend shows its own texts and never `note`, because the note of an expired order tells customers to create a new order. A customer who already paid must not do that.
- Never return `cost_price`, `cost_price_snapshot`, `supplier_sku`, `backup_sku`, `raw_payload`, `md5_hash`.

---

### 2.5 Health Check (for monitoring)
```
GET /healthz
```
Not under `/api`: the address is `https://<your-domain>/healthz`.

**Success 200**
```json
{ "status": "ok", "checks": { "database": "ok", "redis": "ok" } }
```
**Failure 503**: the same shape with `"status": "fail"` and `"fail"` at the part that does not work. The reason is only in the application log (`health.failed`).

---

### 2.6 Read a Roblox PIN (public, with the token of the order, deprecated)

**Deprecated since v1.5:** the order status by `public_token` (2.4) has the code. This endpoint still works for older clients.

```
POST /api/orders/{order_number}/pin
```
**Request**
```json
{ "public_token": "<public_token from the answer to POST /api/orders>" }
```
**Success 200**
```json
{ "data": { "order_number": "TKH-20250101-0001", "code": "ABCD-1234-5678", "value_usd": "10.00" } }
```
**Failure 404** `ORDER_NOT_FOUND`: wrong token, unknown order, or an order without a PIN yet. The answer is always the same, so it tells a stranger nothing.

- It is a `POST` with the token in the body, because addresses end up in logs. The status address (2.4) does contain the token, so the production Nginx masks it in its log.
- Limit: `20 requests / minute / IP`, with its own counter.
- `value_usd` is `null` for a card in Robux.
- The customer can read the PIN again as often as needed, here and in 2.4. The frontend keeps the token, but never the code, on the device for about 24 hours or until the next order.

---

### 2.7 Live Robux Stock (public)
```
GET /api/stock/roblox
```
**Success 200**
```json
{
  "available_robux": 14500,
  "max_order_robux": 5000,
  "status": "in_stock",
  "updated_at": "2026-12-29T03:15:00Z",
  "is_live": true,
  "also_available": [],
  "routes": {
    "instant_transfer": { "available_robux": 14500, "max_order_robux": 5000, "status": "in_stock", "updated_at": "2026-12-29T03:15:00Z", "is_live": true, "also_available": [] },
    "group_payout": { "available_robux": 122280, "max_order_robux": 50000, "status": "in_stock", "updated_at": "2026-12-29T03:15:00Z", "is_live": true },
    "gamepass": { "available_robux": null, "max_order_robux": 14206, "status": "in_stock", "updated_at": "2026-12-29T03:15:00Z", "is_live": true }
  }
}
```
- `routes` has the stock of every route, also of those that are not on sale. The other fields are those of Instant Transfer, for older pages.
- `available_robux` of `gamepass` is always `null`: Limblox does not say how many Robux it has for gamepasses, only the largest order.
- `status`: `in_stock`, `low_stock` (5,000 Robux or less) or `out_of_stock`.
- `max_order_robux` is the most that one order can have now, because one seller has to send all of it. A larger package is out of stock, also when `available_robux` would be enough. `null` when it is not known.
- `also_available` (only Instant Transfer): amounts such as `[400, 800]` that customers can order although the pool is too small for them. Do not call them sold out. They arrive in minutes and not in seconds. While there is one, `status` is not `out_of_stock`.
- Everybody can read this answer, so it never says who the supplier is. Only the admin panel does.
- The frontend may act on the number, for example to disable a package, **only when `is_live` is `true`**. It is `false` when the last check failed, is too old or never ran, and when Topix delivers Robux. Then the sale goes on as usual.
- `updated_at` is the time of the last good check. It is `null`, and `available_robux` is `0`, before the first check.
- The answer is cached for 30 seconds and comes from the saved stock checks. This request never asks the supplier. A stock check and a delivery by Limblox clear the cache, so a new number is seen at once.
- The shop asks every 2 minutes, on the Robux form and next to the packages. The admin panel asks every minute.
- Limit: `300 requests / minute / IP`, with its own counter.

---

### 2.8 Customer Accounts (session cookie)

An account is optional. It uses Laravel Sanctum with an HttpOnly session cookie, not a token. The browser first gets a CSRF token, and sends it with every `POST`:
```
GET /sanctum/csrf-cookie        → 204, sets the cookie XSRF-TOKEN
X-XSRF-TOKEN: <decoded value of the cookie XSRF-TOKEN>
```
After a 419 `CSRF_TOKEN_MISMATCH`, get a new cookie and send the request once more.

```
POST /api/auth/register
```
```json
{ "name": "Sok", "email": "sok@example.com", "password": "at-least-8", "password_confirmation": "at-least-8" }
```
`name` and `email` have at most 255 characters. `email` is saved in lower case and must be new. `password` has at least 8 characters and at most 72 bytes. Every other field is ignored, so nobody can choose a role or a balance. **201**, and the customer is logged in.

```
POST /api/auth/login
```
```json
{ "email": "sok@example.com", "password": "at-least-8" }
```
**200**. A wrong email address, a wrong password and the account of an admin all get the same **401** `UNAUTHENTICATED` (`Invalid credentials`). An admin can only use `POST /admin/login`, which checks the 2FA code. After 5 wrong attempts in a minute → 429 `RATE_LIMITED` with `Retry-After`.

```
GET /api/auth/me
```
**200**, or **401** `UNAUTHENTICATED` for a guest.

Register, login and `me` have the same answer:
```json
{ "data": { "id": 7, "name": "Sok", "email": "sok@example.com" } }
```

```
POST /api/auth/logout
```
**200** `{ "ok": true }`. The session and the "remember me" cookie end.

- Only pages of `SANCTUM_STATEFUL_DOMAINS` (`Origin` or `Referer`) get a session. Register and login from anywhere else → 403 `FORBIDDEN`.
- Only `/api/auth/*`, `/api/my/*` and `POST /api/orders` know the session. Admin routes and webhooks never start one, so the cookie alone gets a 401 there. As a second protection, `role:admin` refuses every session, also that of an admin (403).

| Setting | Values | Meaning |
|---|---|---|
| `SANCTUM_STATEFUL_DOMAINS` | domains without a scheme, separated by commas | Pages that may use the session. In production, the domain of the shop. The default is `localhost` and `127.0.0.1`, with and without port 5173, and the host of `APP_URL` |
| `CORS_ALLOWED_ORIGINS` | origins with a scheme, separated by commas | Other origins that may read the API in a browser, with the headers `Date` and `Retry-After`. Empty means none. A `*` is ignored. The default is `http://localhost:5173` |
| `SESSION_DOMAIN` | a domain with a dot, for example `.piphoptopup.com.de` | Only when the shop and the API are on two subdomains, as in production. Without it, the page of the shop cannot read the CSRF token, and every `POST` answers 419. Empty: only the host of the API gets the cookies |
| `SESSION_HTTP_ONLY`, `SESSION_SAME_SITE` | `true`, `lax` | JavaScript cannot read the session cookie, and other websites cannot send a `POST` with it |

---

### 2.9 My Orders (customer session)
```
GET /api/my/orders?page=1
```
**Success 200**: the orders of this customer, newest first, 20 per page
```json
{
  "data": [
    {
      "order_number": "TKH-20250101-0001",
      "status": "completed",
      "game": "mlbb",
      "package_name": "56 Diamonds",
      "player_id": "123456789",
      "zone_id": "1234",
      "player_name": "ProGamerKH",
      "amount_usd": "0.99",
      "amount_khr": 4000,
      "created_at": "2025-01-01T12:00:00Z",
      "completed_at": "2025-01-01T12:03:10Z"
    }
  ],
  "meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 }
}
```
- `zone_id` and `completed_at` can be `null`. A guest → 401 `UNAUTHENTICATED`.
- The list never has the `public_token`, a PIN, a cost, a supplier or a failure reason. The answer has `Cache-Control: no-store`.

---

## 3. Game-Specific Lookup Endpoints

### 3.1 MLBB Lookup (Phase 1)
```
POST /api/mlbb/lookup
```

**Request**
```json
{
  "user_id": "123456789",
  "zone_id": "1234"
}
```

**Validation**
- `user_id`: required, string, digits only, 6–15 chars
- `zone_id`: required, string, digits only, 2–5 chars
- **Auto-strip:** if client sends `"123456789 (1234)"` → backend splits into `user_id=123456789`, `zone_id=1234`.

**Success 200**
```json
{
  "valid": true,
  "ign": "ProGamerKH",
  "user_id": "123456789",
  "zone_id": "1234",
  "region": "KH"
}
```

**Failure 422**
```json
{
  "error": {
    "code": "INVALID_PLAYER",
    "message": "Player ID or Zone ID not found"
  }
}
```

**Backend notes**
- `MlbbService::lookupPlayer()`.
- Cache result 5 minutes per `user_id+zone_id`.
- Timeout 10s → 503 `LOOKUP_UNAVAILABLE`.
- `region` can be `null`, because Smile.one and Topix do not send it. It is for display only.
- `MLBB_LOOKUP_DRIVER=mock` (default) is for dev and test only. In production it is refused with 503 `LOOKUP_UNAVAILABLE`.
- `MLBB_LOOKUP_DRIVER=topix` asks Topix (`/checkid` with the game `mlbb`), see 7.1.
- `MLBB_LOOKUP_DRIVER=smileone` is **unverified** (see 7.1). `MLBB_LOOKUP_DRIVER=nexus` always answers 503 `LOOKUP_UNAVAILABLE`, because The Nexus has no player lookup.

---

### 3.2 Free Fire Lookup (Phase 2)
```
POST /api/freefire/lookup
```

**Request**
```json
{
  "uid": "1234567890"
}
```

**Validation**
- `uid`: required, string, digits only, 6–15 chars
- Free Fire and Free Fire MAX share the same UIDs, so one UID works for both. `server` is always `freefire`.

**Success 200**
```json
{
  "valid": true,
  "nickname": "FFProKH",
  "uid": "1234567890",
  "server": "freefire",
  "region": "KH"
}
```

**Failure 422**
```json
{
  "error": {
    "code": "INVALID_PLAYER",
    "message": "Player UID not found"
  }
}
```

**Backend notes**
- `FreeFireService::lookupPlayer()`.
- Region detection: `KH` / `SG` / `MY` / `PH` (display only, do not block).
- Cache 5 minutes per `uid`.
- Timeout 10s → 503 `LOOKUP_UNAVAILABLE`.
- `FREE_FIRE_LOOKUP_DRIVER=mock` (default) returns `FFPlayer` + the last 4 digits of the UID with region `KH`, and rejects every UID that starts with `000`. It is for dev and test only. In production it is refused with 503 `LOOKUP_UNAVAILABLE`.
- `FREE_FIRE_LOOKUP_DRIVER=topix` asks Topix (`/checkid` with the game `freefire_sg`), see 7.1. `region` is then `null`.

---

### 3.3 Roblox Lookup (Phase 3, only for Robux)
```
POST /api/roblox/lookup
```
Robux cannot be taken back, so customers must see their own account before they pay. `POST /api/orders` does the same check again. A gift card works for every account and needs no lookup.

**Request**
```json
{
  "username": "CoolKid123"
}
```

**Validation**
- `username`: required, string, 3–20 letters and digits, one underscore allowed, not at the start or the end
- An `@` at the start is removed, because Roblox shows usernames like that. `POST /api/orders` does not do this, so send it the `username` of the answer.

**Success 200**
```json
{
  "valid": true,
  "user_id": 123456789,
  "username": "CoolKid123",
  "display_name": "CoolKid",
  "has_verified_badge": false,
  "avatar_url": "https://tr.rbxcdn.com/...",
  "created_at": "2020-01-01T00:00:00Z",
  "account_age_days": 2549,
  "account_age_years": 6
}
```
| Field | Meaning |
|---|---|
| `username` | The name that the account has now. Roblox also finds an account by a previous name, so it can differ from the request |
| `avatar_url` | Round picture of the face, 150 × 150. `null` when Roblox has no finished picture or does not answer in time. The account is valid all the same |
| `created_at`, `account_age_days`, `account_age_years` | The age of the account, not of the player |

**Failures**
| Code | HTTP | When |
|---|---|---|
| `VALIDATION_FAILED` | 400 | The username breaks the rules above |
| `INVALID_PLAYER` | 422 | No account has this name. The message is `Roblox username not found` |
| `ACCOUNT_BANNED` | 422 | Roblox has closed the account. The message is in Khmer: `គណនី Roblox នេះត្រូវបានបិទ (Banned) មិនអាចទិញបានទេ` |
| `ACCOUNT_NOT_ELIGIBLE` | 422 | Topix cannot deliver to this account, or Limblox's Instant Transfer quote says the account cannot receive the Robux now (`age_check_required` or `receive_limit_exceeded`). The message is `This Roblox account cannot receive Robux` |
| `LOOKUP_UNAVAILABLE` | 503 | Roblox or Topix does not answer, or the driver is `mock` in production |

**What this lookup cannot know:** Roblox does not publish whether an account is Roblox Kids, Roblox Select or not age-checked ("Unchecked"), and not how many Robux it may receive. So `valid` is no promise that the delivery works. The page must tell customers to look at this themselves before they pay.

**Backend notes**
- `RobloxService::lookupPlayer()`. Cache 5 minutes per `username`.
- `RobloxProfileService` reads the public API of Roblox, without a key: `POST https://users.roblox.com/v1/usernames/users`, then `GET https://users.roblox.com/v1/users/{id}` and `GET https://thumbnails.roblox.com/v1/users/avatar-headshot` at the same time. It waits up to 5 seconds for an answer, and up to 3 seconds for the picture.
- On 24 December 2026, Roblox allowed 30 profiles per minute for the IP address of our server. Above that, the lookup and new orders for Robux answer 503 until the next minute. An account that is still in the cache needs no request.
- `ROBLOX_LOOKUP_DRIVER=mock` (default) accepts every username, without a picture. It does not find names that start with `000`, and names that start with `banned` are banned. It is for dev and test only. In production it is refused with 503 `LOOKUP_UNAVAILABLE`.
- `ROBLOX_LOOKUP_DRIVER=topix` asks Roblox, and then Topix (`/checkid` with the game `robux_viaid`) about the `username` of the answer. See 7.1.
- `ROBLOX_LOOKUP_DRIVER=roblox` only asks Roblox. Use it with `ROBLOX_SUPPLIER_DRIVER=limblox`: Limblox then checks the recipient with a quote before the payment. With Topix, an account that Topix refuses is then only noticed after the payment.
- The numeric Roblox user ID of every Robux Send order is saved in `orders.roblox_user_id`. Limblox delivers by this number, and Limblox refuses the order while `ROBLOX_LOOKUP_DRIVER=mock`, because the mock lookup invents the ID.

### 3.4 Roblox Groups (Phase 3, only for Robux by Group Payout)
```
POST /api/roblox/groups
```
**Request** `{ "username": "Builder_KH" }`
**Success 200**
```json
{
  "can_receive": false,
  "max_robux": 0,
  "waiting": [{ "name": "Big Studio", "eligible_at": "2027-01-05T20:00:00Z" }],
  "to_join": [{ "name": "Style Savvy", "url": "https://www.roblox.com/communities/34241253", "wait_days": 14, "eligible_at": "2027-01-14T05:00:00Z" }]
}
```
- Roblox lets a group send Robux only to somebody who has been a member for 3 to 14 days. The page asks this before the customer can choose a package.
- `max_robux` is the most that one group can send to this account now. `waiting` are groups that the account has joined, with the day when they can pay it. `to_join` has up to 3 groups. `eligible_at` there is the day for somebody who joins now.
- Groups that are more expensive than the highest price of our Group Payout packages are left out: we could not buy from them, so nobody should wait for them.
- Everybody can read this answer, so it has no price of the supplier and never says who it is.
- **Errors:** the same as 3.3, and 503 `DELIVERY_UNAVAILABLE` while this route is not on sale. A problem with the question is 503 `LOOKUP_UNAVAILABLE` and never `can_receive: false`.
- Limits: 10 requests / minute / IP, and 40 questions per minute for all customers together, because Limblox counts them together with those about paid orders. The answer about an account is kept for 1 minute.
- In mock mode nobody is asked: names that start with `new` are in no group, names that start with `wait` still have to wait.

---

## 4. Payment Confirmation

A payment is found by polling (Section 4.2). The webhooks of AnajakPay (Section 4.4) and ABA PayWay (Section 4.6) are optional and only make the app ask sooner. All of them call `PaymentConfirmationService`, so the case table and the `failure_reason` values in Section 4.1 apply everywhere.

There is no webhook for Bakong. `POST /webhook/bakong` was removed in v1.8: we found no such webhook in the material of Bakong, and the endpoint trusted a signature formula of our own without asking the bank.

### 4.1 What a Payment Does to an Order

The first matching case counts. All of it happens in one `DB::transaction()` with `lockForUpdate()` on the order. A payment for an unknown order changes nothing and alerts the admin.

| Case | Transaction `status` | Order | Job |
|---|---|---|---|
| Same `external_ref` and same `transaction_hash` already stored | none | unchanged | none |
| Same `external_ref` stored with another `transaction_hash` (customer paid twice) | `duplicate_payment` | status unchanged, flagged | `NotifyAdminJob` |
| `pending_payment`, amount matches | `verified` | `paid`, `paid_at = now` | `FulfillOrderJob`, and `SendOrderTelegramNotificationJob` after the commit |
| `pending_payment`, amount differs from `amount_usd` or `amount_khr` | `amount_mismatch` | `manual_review`, flagged | `NotifyAdminJob` |
| `failed` or `manual_review` (late payment), or `pending_payment` when the payment was made or found too late (4.2) | `late_payment` | `manual_review`, flagged when the amount is wrong | `NotifyAdminJob` |
| `paid`, `processing` or `completed` without a stored payment | `duplicate_payment` | status unchanged, flagged | `NotifyAdminJob` |

**Flagged** means `orders.payment_mismatch_flag = true`: we received more or less money than was due, and an admin has to settle the difference (Section 5.4.1). A line in `orders.payment_mismatch_notes` says what was received. An order that is already paid keeps its status, so its delivery goes on.

The first payment is stored with `external_ref = order_number`. A second payment is stored with `external_ref = order_number:transaction_hash`, because the column is unique.

**`failure_reason` values**
| Value | Order status | Meaning |
|---|---|---|
| `payment_expired` | `failed` | Not paid before `expires_at` |
| `late_payment` | `manual_review` | Paid after `expires_at`, or found too late to know (4.2) |
| `amount_mismatch` | `manual_review` | Paid amount or currency does not match the order |
| `supplier_failed` | `manual_review` | The supplier refused the order or could not deliver it. Nothing was delivered |
| `supplier_failed` | `failed` | Topix accepted the order and then reported that it could not deliver it (4.3). Nothing was delivered. **Pay the money back to the customer** |
| `out_of_stock` | `manual_review` | The same, because the supplier or our PIN stock has nothing left. Also when the sellability guard stops a paid order before it is sent: its package is out of stock, and no supplier has the order |
| `supplier_check_unavailable` | `manual_review` | A paid order that the sellability guard stopped before it was sent, because the stock could not be verified: old data, a failed check, a mapping that is not verified, a package that was switched off, or a live quote that failed. No supplier has the order; an admin delivers it or pays the money back |
| `unsupported_value` | `manual_review` | Roblox: the SKU of the package has no gift card value |
| `delivery_unclear` | `manual_review` | The supplier has the order or may have it. It can still be delivered, so look at the orders in our account at the supplier (`fulfillment_supplier`) before you deliver by hand or pay the money back |

An order already in `manual_review` keeps its first `failure_reason`. Guests do not see `failure_reason` for `manual_review` orders.

**Backend notes**
- Every stored payment keeps the answer of the gateway in `transactions.raw_payload`.
- The same payment can be confirmed many times, so the idempotency guard is mandatory. When a job cannot be queued, nothing is saved, and the next check confirms the payment again.
- Fulfillment happens in the queue job.

### 4.2 Payment Polling (primary)

We found no webhook in the Bakong material we could read, and no webhook reaches a computer at home. So the backend asks the payment gateway itself. This is a backend command, not an endpoint. The frontend only polls `GET /api/orders/t/{public_token}`.

```
php artisan payments:poll-pending      # scheduled every 10 seconds
```
- Each run first marks overdue `pending_payment` orders as `failed` with `failure_reason = payment_expired`.
- It then checks up to 50 orders of each gateway, oldest first (Bakong, AnajakPay, ABA PayWay): `pending_payment` orders, and `payment_expired` orders. The next run continues where the last one stopped.
- **An order stays with the gateway that made its QR** (`orders.payment_method`), also when `BAKONG_DRIVER` or `ABA_DRIVER` changes while customers are paying. Only the mock takes over the open orders of Bakong, for development.
- An expired order is checked for 15 more minutes from the first clear "not paid" of the gateway after `expires_at` (`orders.unpaid_confirmed_at`), and never longer than 24 hours. No answer is not "not paid": so an outage of the gateway or of the scheduler does not lose a payment.
- AnajakPay asks Bakong itself, so it can hear late about a payment. That is why its "not paid" is not the last word: after the 15 minutes, every run asks again about one of its expired orders, chosen at random, until 24 hours after `expires_at`.
- A payment found after `expires_at` is a normal payment when Bakong says that it was made before (`createdDateMs`): the order becomes `paid` and is delivered. AnajakPay and PayWay name no clear time. Nobody can pay an expired QR, so their payments count as made before when they are found at most 15 minutes after `expires_at`. Otherwise it takes the `late_payment` case. `expires_at` itself does not change.
- One failed check is logged and does not stop the others. When a gateway itself does not answer, the run skips its other orders, and the next run starts with the next order. The orders of the other gateways are still checked. The admin gets one alert per hour (`payment_gateway_down`, or `payment_access_denied` for a wrong key).
- An answer that we cannot read, such as "paid" without an amount, is never "paid" and never "not paid". The admin gets one alert for each such order (`unreadable_payment`), because its customer may have paid.
- Running it again, or at the same moment as a webhook, never records a payment twice.
- A payment with a wrong amount flags the order and alerts the admin (see "Flagged" in Section 4.1).
- **Limitation: polling alone cannot prevent or fully detect a double payment.** Bakong is asked per QR and only until the order is paid. A second payment of the same QR after that is not noticed. Two orders that the customer pays by mistake are two correct payments. Compare the statements of the Bakong account and of ABA PayWay with `transactions` regularly.

**Bakong request**
```
POST {BAKONG_API_URL}/v1/check_transaction_by_md5
{ "md5": "<md5 of the full KHQR string>" }
```
- The hash is `md5(orders.qr_string)`.
- `transactions.md5_hash` holds the QR hash for polled payments and the signature for webhook payments. `raw_payload.source` is `polling` for polled payments.

- **Unconfirmed:** the official NBC document could not be read, and third-party packages only suggest that the hash is made from the QR string.
- This and all other launch blockers are in `PRD-Phase1-MLBB.md`.

**Driver result** (`PaymentInterface::verifyTransaction`)
```json
{
  "found": true,
  "external_ref": "TKH-20250101-0001",
  "amount": "4000",
  "currency": "KHR",
  "transaction_hash": "abc123...",
  "paid_at": "2025-01-01T12:01:30Z",
  "raw": { }
}
```
When no payment exists, `found` is `false` and the other fields except `raw` are `null`. `paid_at` is a date object with the time at the bank, or `null` when it is unknown. Any other gateway error must throw an exception, so that it is not taken for "unpaid".

**`PaymentConfirmationService` result:** `{ "status": "...", "handled_case": "..." }`
| `status` | `handled_case` |
|---|---|
| `ok` | `paid`, `amount_mismatch`, `late_payment`, `duplicate_payment`, `already_processed` |
| `not_found` | `unknown_order` |
| `invalid` | `invalid_payload` (nothing is stored) |

### 4.3 Topix Webhook and Order Check

This is about the delivery and not about the payment. Topix accepts an order at once and tells us the result later, usually within 3 minutes. Until then, the order stays in `processing`.

```
POST /api/webhooks/topix
X-Topix-Signature: t=1766577690,v1=5f0c...
```
Enter this address in the Config tab of the Topix account: `https://<your-domain>/api/webhooks/topix`.

**Request body (from Topix)**
```json
{
  "order_reference": "TOPUKH-TKH-20250101-0001-3fa8c1d2e4b5",
  "order_status": "successful",
  "message": "Order completed"
}
```
- `order_reference` is the reference that we sent with the order (`orders.fulfillment_request_ref`). The name `reference` is accepted too, because Topix uses it in its answers.
- Other fields of the body are ignored.

**Signature**
```
v1 = hex(HMAC-SHA256("<t>.<raw body>", TOPIX_WEBHOOK_SECRET))
```
- `t` is the time in Unix seconds. A request is refused when `t` is more than 300 seconds away from our clock, so the clock of the server must be right.
- While `TOPIX_WEBHOOK_SECRET` is empty, every webhook is rejected with 401. The order check below still finds the results.

**Backend does (strict order):**
1. Check the signature → missing, wrong or too old → **401** `WEBHOOK_INVALID_SIGNATURE`. Nothing is read or changed.
2. Validate the body → **400** `VALIDATION_FAILED`.
3. Find the order by its reference → **404** `ORDER_NOT_FOUND`, also when the order belongs to another supplier. An order without a supplier is accepted, because Topix may deliver an order that it has refused at first.
4. Lock the order and handle the case below. Return **200** `{ "ok": true }`.

| `order_status` | Our order is | What happens |
|---|---|---|
| `successful` | `paid`, `processing` or `manual_review` | `completed` |
| `successful` | `failed`, or `completed` by hand | Unchanged. The admin gets one alert, because the money may be on its way back or the order may be delivered twice |
| `successful` | `manual_review` with `supplier_failed` | `completed`. The admin gets one alert, because the first message said that nobody has the order |
| `error` or `cancelled` | `paid` or `processing` | `failed` with `supplier_failed`. The admin gets an alert to pay the money back |
| `error` or `cancelled` | `manual_review` with `delivery_unclear` | Stays there with `supplier_failed`. The admin gets an alert |
| `pending` or an unknown word | any | Unchanged |
| any | any other case | Unchanged |

The same report can arrive many times: only the first one changes the order. The webhook gets a **2xx** only when the queue has accepted the alert that this table asks for, now or before. Otherwise it gets a **500**. The change of the order stays saved, and the next report queues the alert.

**The four states of an alert about a supplier report** (`AlertQueue`, also for Limblox in 4.5)

| State | What it means | Where it is | What can go wrong |
|---|---|---|---|
| Reserved | One process is queueing the alert. Other reports about the order wait for it | The row lock of the order | The process dies: MySQL ends the lock, and the next report queues the alert. Nothing has to expire |
| Queued | The queue has accepted the job | A key in the cache, for one day | The key is lost or cannot be read: the alert is queued again. So an alert can arrive twice |
| Delivered | Telegram has accepted the message | `orders.telegram_fulfillment_notified_at` for `FAILED`, `DELIVERY UNCLEAR` and `DELIVERED`. The other alerts (`NotifyAdminJob`) save nothing | Nobody knows whether the admin has read it |
| Failed | The job has used all its tries | `failed_jobs` and the application log | **Nobody sends it again.** Look at `php artisan queue:failed` |

**Queued is not delivered.** A 2xx says nothing about Telegram. And an alert that could not be queued depends on another report: Topix sends a report again only after 10 and 60 seconds, so after a longer outage only the application log has it (`supplier.late_delivery`, `supplier.late_acceptance`, `topix.report`). After an outage of Redis, look for these lines.

**Gift card in Robux:** no report has the code. For `successful`, the app first asks Topix for it (`/track_order`, field `voucher`), and saves it encrypted for this order only. While there is no code, the order does not change, and the webhook gets a **500**, because Topix then sends it again after 10 and 60 seconds. An order is never `completed` without its code, except when an admin does it (5.4).

The question needs the number of the order at Topix. When an order in `manual_review` has no number, because the answer to our request was lost, the webhook gets a **200**, the order stays there with `delivery_unclear`, and the admin gets one alert to take the code from our Topix account. **The order is never sent again to learn the number.**

**Order check, so that nobody has to wait for the webhook**
```
php artisan topix:poll-pending      # scheduled every 10 seconds
```
- It asks Topix (`/track_order`) about the orders that are in `processing`, and handles the answer like a webhook. When it finds a failure and the alert cannot be queued, it does not ask about this order again: the webhook of Topix has to bring the alert. So orders are also completed on a computer that the webhook cannot reach.
- It asks about at most 2 orders per run, which is 12 per minute. The next run continues where the last one stopped. Topix allows 20 requests per minute for all questions together, and the rest is for customers who are ordering.
- When Topix does not answer, it stops until the next run.
- After 20 minutes without a result, the order goes to `manual_review` as `delivery_unclear`. For Robux, this takes 8 days. A webhook that arrives after that still completes the order.

### 4.4 AnajakPay (optional gateway)

AnajakPay (KHQRPay, <https://anajakpay.com>) builds the KHQR and tells us when it was paid. The money goes straight to the bank account that is connected to our profile there. `BAKONG_DRIVER=anajakpay` uses it for all new orders with a Bakong KHQR. ABA Pay does not use it since v1.18 (4.6).

| Setting | Meaning |
|---|---|
| `ANAJAKPAY_BASE_URL` | `https://anajakpay.com` (default) |
| `ANAJAKPAY_API_KEY` | The "Profile ID" in the portal. It is a part of every address, so the log and the alerts show `***` in its place |
| `ANAJAKPAY_SECRET_KEY` | The "Secret Key". It signs our requests and their webhooks |
| `ANAJAKPAY_TIMEOUT` | Seconds until a request counts as failed (default 10). A check while a customer waits ends after 3 |
| `BAKONG_ACCOUNT_ID` | The account that must get the money. A QR for another account is refused |

**Sources:** their documentation needs a login. This section follows their public page `llms.txt`, the example on their home page, and since 2026-12-30 their page about the callback. Before the first customer, run `php artisan payments:check-gateway` and pay one cheap order yourself.

**Create a QR**, one try, before the order is saved
```
POST {ANAJAKPAY_BASE_URL}/api/{ANAJAKPAY_API_KEY}/payment-gateway/v1/payments/qr-api      (form)
transaction_id  TKH-20250101-0001-k3x9ab      orders.payment_ref: order number and 6 random characters
amount          0.99
success_url     {APP_URL}/api/webhooks/anajakpay
remark          TKH-20250101-0001
currency        USD                           not a part of the hash
hash            sha1(secret + transaction_id + amount + success_url + remark)
```
- Only `data.qr` of the answer is used. The page draws the picture itself.
- **The QR is read before a customer sees it.** It must be a whole KHQR (CRC) with only one account, pay into `BAKONG_ACCOUNT_ID`, in USD, and exactly `amount_usd`. It must not have expired, and no other order may have it. Otherwise → 503 `PAYMENT_UNAVAILABLE`, nothing is saved, and the admin gets an alert.
- `expires_at` is the time in the QR, or 3 minutes when it has none.

**Ask for the payment** (4.2)
```
POST .../v1/payments/check-trans              (form)
transaction_id, hash = sha1(secret + transaction_id)
```
| Answer | Meaning |
|---|---|
| `responseCode` 0 and `data.status` `success`, with an amount in USD or KHR | Paid. `data.amount` is compared with the order |
| `data.status` `pending`, `failed` or `expired`, or a message such as "Transaction Not Found" | Not paid |
| Another status, or another message about the transaction | Not understood: `unreadable_payment`. The other orders are still checked |
| Any other `responseCode`, for example "Merchant Profile Not Found" | Wrong keys: `payment_access_denied` |
| 429 | The same, and nothing at all is sent for as long as `Retry-After` says (60 seconds without it) |
| 5xx, no answer | The gateway is down: `payment_gateway_down`. Never "not paid" |

**Limit:** AnajakPay takes 50 requests a minute for the whole account, new QRs and checks together. We count them, and skip a check when too many were sent in this minute: after 20 those of `payments:poll-pending`, after 40 those of the open pages and webhooks. So 10 new orders a minute always have room. A skipped check is no error, and the next run starts with this order.

**Webhook**
```
POST /api/webhooks/anajakpay
{ "req_time": "...", "transaction_id": "TKH-20250101-0001-k3x9ab", "amount": 0.99, "status": "SUCCESS", "hash": "..." }

hash = hex(SHA-256(secret + req_time + transaction_id + amount + status))
```
Enter `https://<your-domain>/api/webhooks/anajakpay` as the webhook address in their portal.

1. Check the hash → missing or wrong → **401** `WEBHOOK_INVALID_SIGNATURE`. An amount such as 12.50 is accepted in the hash as `12.5` too, and a status in small letters as `SUCCESS`.
2. Validate the body → **400** `VALIDATION_FAILED`.
3. Find the order by its `payment_ref`. An unknown one is only logged, and nothing is asked about an order that is already paid.
4. Ask AnajakPay as above. **A webhook alone never marks an order as paid**, and its amount and status are not used.
5. Return **200** `{ "received": true }` in every case, as their page wants. When AnajakPay could not be asked, `payments:poll-pending` asks about this order in every run again.

On a computer at home, no webhook arrives. The payment is then found by the open page within about 3 seconds, and by the scheduler within 10.

---

### 4.5 Limblox Webhook

This is about the delivery and not about the payment. Enter `https://<your-domain>/api/webhooks/limblox` on the Developer page of Limblox with the five order events (`order.created`, `order.awaiting_eligibility`, `order.completed`, `order.failed`, `order.refunded`). The signing secret goes into `LIMBLOX_WEBHOOK_SECRET`.

```
POST /api/webhooks/limblox
webhook-id: msg_...
webhook-timestamp: 1798365600
webhook-signature: v1,<base64 HMAC-SHA256>
```
`webhook-signature` is `v1,` and the standard base64 of `hash_hmac('sha256', "{webhook-id}.{webhook-timestamp}.{raw body}", LIMBLOX_WEBHOOK_SECRET, true)`. The key is the whole secret, including `whsec_` and not decoded. Only the raw body is signed.

1. Check the three headers, the time (at most 5 minutes from now, in the past or the future) and the signature, in constant time, before the body is parsed → missing, old or wrong → **401** `WEBHOOK_INVALID_SIGNATURE` and a log line. An empty `LIMBLOX_WEBHOOK_SECRET` refuses every request.
2. Validate the body (`event` is required) → **400** `VALIDATION_FAILED`.
3. A test event (`"test": true`) is answered **200** and ignored. An event without `data.order.id`, and an event of an order that is not ours, gets **200** and a log line.
4. Find the order by `fulfillment_ref` = `data.order.id`. When no order has this number, read `GET /orders/{id}` and find the order by its `externalId` (our order number). It must have been sent to a supplier, and its Roblox user ID must be the same. Then the number is saved, and the event is handled as below. A saved number does not prove that the admin was told, because another event may have saved it and then failed. When the order was sent to Topix, it does not change, and the admin gets an alert to look at both suppliers.
5. **The event is only a hint.** Its status is never used, because it is the status when the event was sent. The order is always read again with `GET /orders/{id}`.
   - An order in `paid` or `processing`: `FulfillOrderJob` is dispatched and reads the status, as it does after every wait. Then the order is read again from the database. When the worker has given up in the meantime, the event is handled as below, so it gets a 2xx only when the alert is in the queue.
   - An order in `manual_review`: the status is read at once. `completed` completes the order with the short `reference` as `supplier_ref` and the real price as the cost of the try. `failed` changes the reason `delivery_unclear` to `supplier_failed` and queues the message `FAILED`. Every other status changes nothing when the reason is `delivery_unclear`. But when the message `DELIVERY UNCLEAR` is neither at Telegram nor in the queue, for example because the queue was down when the worker gave up, it is queued now. With another reason, the admin has read that nobody has the order: an alert is queued first, and only then the reason becomes `delivery_unclear`. No event completes an order when Limblox itself does not say `completed`.
   - An order that is `failed`, or that an admin has completed by hand: the order does not change. When Limblox says `completed`, the admin gets one alert. When Limblox is still working on it, the admin gets one alert about that.
   - Any other order: nothing changes.
6. Return **200** `{ "ok": true }`. A problem while reading the order is logged and answered with **500**, because Limblox then sends the event again. An alert that cannot be queued also gives **500**, and the next event queues it, see "The four states of an alert" in 4.3. How often Limblox repeats an event is not documented, so this is no promise.

There is no table for events. A repeated or out-of-order event is safe: the row lock and the status in `FulfillmentService` make every step run once. Retries of one delivery keep the same `webhook-id`, and a new event or a manual replay never changes a settled order.

### 4.5.1 GameCore Webhook

```
POST /api/webhooks/gamecore
X-Webhook-Timestamp: 1798365600
X-Webhook-Signature: sha256=<hex HMAC-SHA256>
```
The address goes with every order (`callbackUrl`), when `APP_URL` starts with `https://`. There is nothing to enter at GameCore. The HMAC is over `{timestamp}.{raw body}` with `GAMECORE_WEBHOOK_SECRET`.

- Without the secret → **503**, so GameCore repeats the event. A wrong or old signature → **401**, and GameCore never repeats that event.
- Only `data.orderCode` is read. The event is a hint like the one of Limblox, and the same rules count: the order is read again with `GET /b2b/orders/{code}`, and a repeated event changes nothing. The code of a gift card in the event is never used or logged.

### 4.6 ABA PayWay (ABA Pay)

ABA Pay goes directly to ABA PayWay, the payment gateway of ABA Bank (<https://developer.payway.com.kh>). The money goes to the account of our merchant profile there. Orders with `payment_method: aba_khqr` use it, whatever `BAKONG_DRIVER` says. Only `BAKONG_DRIVER=mock` replaces it with the mock.

| Setting | Meaning |
|---|---|
| `ABA_DRIVER` | `payway` (default), or empty to turn ABA Pay off. Open orders are still checked |
| `PAYWAY_BASE_URL` | `https://checkout-sandbox.payway.com.kh` (default) or `https://checkout.payway.com.kh`. Production refuses the sandbox |
| `PAYWAY_MERCHANT_ID` | The merchant ID from ABA Bank |
| `PAYWAY_API_KEY` | Signs every request. PayWay calls it the "public key", but it is a **secret**: the log, the alerts and the errors show `***` in its place |
| `PAYWAY_CALLBACK_URL` | `https://<your-domain>/api/webhooks/payway`. PayWay must have this domain in its whitelist |
| `PAYWAY_SUCCESS_URL` | Where PayWay sends a customer who has paid on a page of PayWay. May be empty |

While `ABA_DRIVER`, the merchant ID, the key or the callback address is empty, customers can only choose the Bakong KHQR (2.2), and an order with `aba_khqr` answers 503 `PAYMENT_UNAVAILABLE`.

**Not confirmed yet**
- The facts below come from a copy (mirror) of the documentation of PayWay, not from PayWay itself.
- On 2026-12-30 the sandbox answered with status 502. No request was accepted and **no payment was made yet**. Before customers can choose ABA Pay, run `php artisan payments:check-gateway --aba` and pay one cheap order yourself.
- PayWay documents no signature for its webhook, and not in which form the webhook of a purchase arrives.
- `payment_option` is `abapay_khqr_deeplink`, because it is the only one that is documented to answer with JSON. `abapay_khqr` answers with an HTML page.

**Create a payment**, one try, before the order is saved
```
POST {PAYWAY_BASE_URL}/api/payment-gateway/v1/payments/purchase      (multipart/form-data)
req_time              20250101120000                now, in UTC
merchant_id           XXX
tran_id               202501010001-k3x9ab           orders.payment_ref, at most 20 characters
amount                0.99
type                  purchase
payment_option        abapay_khqr_deeplink
return_url            base64(PAYWAY_CALLBACK_URL)
continue_success_url  PAYWAY_SUCCESS_URL
currency              USD
lifetime              30                            minutes until expires_at, at least 3
hash                  base64(HMAC-SHA512(the values, PAYWAY_API_KEY))
```
- **Order of the hash:** `req_time`, `merchant_id`, `tran_id`, `amount`, `items`, `shipping`, `firstname`, `lastname`, `email`, `phone`, `type`, `payment_option`, `return_url`, `cancel_url`, `continue_success_url`, `return_deeplink`, `currency`, `custom_fields`, `return_params`, `payout`, `lifetime`, `additional_params`, `google_pay_token`, `skip_success_page`. The values stand next to each other without a separator. A field that we do not send counts as empty. `return_url` is used as its base64 text.
- `tran_id` is the digits of the order number and 6 random characters. So an order number from another database never finds a payment of this one.
- Of the answer, `qr_string` (also accepted as `qrString`) and `abapay_deeplink` are used. A success has `status.code` `"00"`, `"0"` or `0`.
- **The QR is read before a customer sees it.** It must be a whole KHQR (CRC), in USD, and exactly `amount_usd`. It must not have expired, and no other order may have it. Otherwise → 503 `PAYMENT_UNAVAILABLE`, nothing is saved, and the admin gets an alert. The account in the QR is not compared with a setting, because PayWay chooses it for our merchant ID.
- `expires_at` is the time in the QR, but never later than 30 minutes.

**Ask for the payment** (4.2)
```
POST {PAYWAY_BASE_URL}/api/payment-gateway/v1/payments/check-transaction-2      (JSON)
{ "req_time": "20250101120030", "merchant_id": "XXX", "tran_id": "202501010001-k3x9ab", "hash": "..." }

hash = base64(HMAC-SHA512(req_time + merchant_id + tran_id, PAYWAY_API_KEY))
```
| Answer | Meaning |
|---|---|
| `data.payment_status` `APPROVED`, with `payment_amount` and `payment_currency` USD or KHR | Paid. The amount is compared with the order |
| `PENDING`, `DECLINED`, `CANCELLED`, or `status.code` 6 (not found) | Not paid |
| `PRE-AUTH`, although its `payment_status_code` is 0 too: the bank only holds the money | Not understood: `unreadable_payment`. The other orders are still checked |
| `REFUNDED`, another status, an unknown error code, or `APPROVED` without an amount or a currency | The same. The admin has to look at the order |
| No `payment_status` | `payment_status_code` decides: 0 approved, 2 pending, 3 declined, 4 refunded, 7 cancelled. Without both: `unreadable_payment` |
| `status.code` 5 (hash), 8 (merchant profile) or 401, or HTTP 401 | Wrong key or merchant: `payment_access_denied` |
| `status.code` 11, 429 or 503, HTTP 429 or 5xx, no JSON, no answer | The gateway is down: `payment_gateway_down`. Never "not paid" |

- A new payment has other codes for a wrong setting: 1 (hash), 6 (our domain is not in the whitelist), 23 (payment option not enabled), 26 (merchant profile), 81 (the return URL is not in the whitelist). They are `payment_access_denied` too. Every other error is `payment_gateway_down`.
- `payment_status_code` is never read when there is a `payment_status`.
- PayWay takes no money after `lifetime`, so a payment counts as made in time when it is found at most 15 minutes after `expires_at` (4.2).
- A problem of PayWay neither hides nor pauses the Bakong KHQR, and the other way round. The alerts name the gateway `payway`.

**Webhook**
```
POST /api/webhooks/payway
{ "tran_id": "202501010001-k3x9ab", "apv": "123456", "status": "0" }
```
**This request has no signature, so anybody can send it, and nothing in it is trusted.** It is only a reason to ask PayWay.

1. While ABA Pay is off, every request answers **503** `PAYMENT_UNAVAILABLE`. Open orders are still found by the polling.
2. Validate the body: `tran_id` is a text of at most 20 characters → otherwise **400** `VALIDATION_FAILED`. The other fields are ignored.
3. Find the order with ABA Pay by its `payment_ref`. An unknown one, or one of another gateway, is only logged. Nothing is asked about an order that is already paid.
4. Ask PayWay as above, at most once in 3 seconds about the same order. **A webhook alone never marks an order as paid.**
5. Return **200** `{ "received": true }` in every other case. When PayWay could not be asked, `payments:poll-pending` asks about this order in every run again.

**The sandbox takes no real money**, but reports orders as paid. So:
- Production does not offer ABA Pay while `PAYWAY_BASE_URL` is the sandbox.
- An order that was paid in the sandbox never reaches Topix, Limblox, Smile.one, The Nexus or FazerCards, and never gets a code from our PIN stock. It goes to `manual_review` as `supplier_failed`, and an admin cannot send it there or give it a code either. The payment remembers the sandbox (`raw_payload.raw.sandbox`), so this is still true after `PAYWAY_BASE_URL` has changed to the real address.
- While `PAYWAY_BASE_URL` is the sandbox, this is true for every order with a QR of PayWay, also for one that was paid at the real address before.
- `TOPIX_ALLOW_MOCK_PAYMENTS=true` sends such orders to Topix anyway, and only to Topix.

---

## 5. Admin Endpoints (auth required)

**URL:** the paths in this section are relative to the base URL. `GET /admin/orders` is `http://localhost/api/admin/orders`. Paths without `/api` are the pages of the React admin panel.
**Auth:** Laravel Sanctum Bearer token + `middleware(['auth:sanctum', 'role:admin'])` on every endpoint except `POST /admin/login`.
```
Authorization: Bearer <token>
```
- The token comes from `POST /admin/login` (see 5.1) and is valid for 12 hours. It cannot be renewed. The admin logs in again.
- The role is checked on every request. An admin who loses the role loses access at once.

**No token, or a token that expired or was revoked: 401**
```json
{ "error": { "code": "UNAUTHENTICATED", "message": "Please log in" } }
```
**Valid token of a user who is not an admin: 403**
```json
{ "error": { "code": "FORBIDDEN", "message": "You are not allowed to do this" } }
```

**All admin responses except logout are wrapped in `{ "data": ... }`.**

**Cost and profit** follow the same rule in every admin endpoint:
- `cost_usd` is the cost at the time of the order (`orders.cost_price_snapshot`). An order without a snapshot uses the current `packages.cost_price`.
- `profit_usd` = `amount_usd` - `cost_usd`. It is negative when the order was sold below its cost.
- The amounts are added and subtracted as decimal strings (bcmath), never as floats.

### 5.1 Admin Login and Logout
```
POST /admin/login
```
**Request**
```json
{ "email": "admin@topupkh.com", "password": "secret", "two_factor_code": "123456", "remember_device": true }
```
`two_factor_code` is optional for admins without 2FA. An admin whose 2FA is confirmed must send the current 6-digit code, except on a trusted device and in mock mode; a missing or wrong code answers the same 401 as a wrong password. The token of an owner who has sent a valid code carries the `owner:2fa` ability, which 5.14 needs. No other token gets it.

**Trusted device:** `remember_device: true` (optional) together with a valid code sets the cookie `topupkh_trusted_device` for 30 days: encrypted, `HttpOnly`, `SameSite=Lax`, only for `/api/admin/login`. With this cookie, the same admin needs no code in the same browser. The time does not start again with a login without a code. A code that is sent must still be right. The database has only hashes of the token and of the browser name without version numbers (`trusted_devices`). A login without a code cannot route orders (5.14), because routing spends money.

`php artisan admin:trusted-devices-revoke <email>` forgets all devices of an admin and ends every open login. A new password and `admin:two-factor-confirm` do the same.

**Mock mode** (`SERVICE_MODE=mock`, but never with `APP_ENV=production`) asks for no code at the login and in 5.14.
**Success 200**
```json
{
  "data": {
    "user": { "id": 1, "name": "Admin", "email": "admin@topupkh.com", "role": "admin" },
    "token": "..."
  }
}
```
**Failure 401**
```json
{ "error": { "code": "UNAUTHENTICATED", "message": "Invalid credentials" } }
```
A wrong password, an unknown email and a user who is not an admin all get this same answer.
The first admin comes from `AdminUserSeeder` (see `ARCHITECTURE.md` Section 11). No endpoint creates admins or changes a password.
**Other errors:** 400 `VALIDATION_FAILED`, 429 `RATE_LIMITED`.

Owner and 2FA setup is done on the server with the console (D5): `php artisan admin:owner <email>`, then `php artisan admin:two-factor-setup <email>` and `php artisan admin:two-factor-confirm <email> <code>`. The owner and confirm commands end every open login of that admin.

```
GET /admin/login
```
What the login page has to ask for. No login is needed, and it names no account.
**Success 200:** `{ "data": { "two_factor": "code" } }`. `code`: an admin with 2FA needs the code. `trusted_device`: this browser is trusted, so its admin needs none. `off`: mock mode.

```
POST /admin/logout
```
Revokes the token of this request. Other devices stay logged in.
**Success 200**
```json
{ "ok": true }
```

### 5.2 List Orders
```
GET /admin/orders?status=completed&game=mlbb&from=2025-01-01&to=2025-01-31&page=1&per_page=20
```
**Query params (all optional)**
| Param | Values |
|---|---|
| `status` | any of the 6 order statuses |
| `game` | `mlbb` \| `freefire` \| `roblox` |
| `from` / `to` | `YYYY-MM-DD`, days in Cambodia of `created_at`, both days included. `to` must not be before `from` |
| `page` / `per_page` | default 1 / 20 (max 100) |
| `order_number` | exact match |

The newest order comes first. A filter with a wrong format returns 400 `VALIDATION_FAILED`.

**Success 200**
```json
{
  "data": [
    {
      "id": 1,
      "order_number": "TKH-20250101-0001",
      "status": "completed",
      "game": "mlbb",
      "package_name": "56 Diamonds",
      "delivery_type": "api_direct",
      "player_id": "123456789",
      "zone_id": "1234",
      "player_name": "ProGamerKH",
      "amount_usd": "0.99",
      "amount_khr": 4000,
      "cost_usd": "0.80",
      "profit_usd": "0.19",
      "supplier_ref": "SMLE-XYZ-123",
      "payment_mismatch_flag": false,
      "created_at": "2025-01-01T12:00:00Z",
      "completed_at": "2025-01-01T12:01:33Z"
    }
  ],
  "meta": {
    "current_page": 1,
    "per_page": 20,
    "total": 45,
    "last_page": 3
  }
}
```
- `zone_id`, `player_name`, `supplier_ref` and `completed_at` can be `null`.
- An order that is not completed shows the profit it would make. Only completed orders count in the report (see 5.7).
- The list never contains `raw_payload`.

### 5.3 View Order (detail)
```
GET /admin/orders/{id}
```
**Success 200**
```json
{
  "data": {
    "id": 7,
    "order_number": "TKH-20250101-0007",
    "status": "manual_review",
    "game": "mlbb",
    "package_name": "56 Diamonds",
    "delivery_type": "api_direct",
    "player_id": "123456789",
    "zone_id": "1234",
    "player_name": "ProGamerKH",
    "amount_usd": "0.99",
    "amount_khr": 4000,
    "cost_usd": "0.80",
    "profit_usd": "0.19",
    "supplier_ref": null,
    "payment_mismatch_flag": false,
    "created_at": "2025-01-01T12:00:00Z",
    "completed_at": null,
    "primary_sku": "MLBB-DIA-56",
    "failure_reason": "late_payment",
    "payment_mismatch_notes": null,
    "payment_method": "bakong",
    "expires_at": "2025-01-01T12:30:00Z",
    "paid_at": "2025-01-01T12:35:10Z",
    "updated_at": "2025-01-01T12:35:10Z",
    "age_verified": false,
    "fulfillment_method": null,
    "fulfillment_supplier": null,
    "fulfillment_ref": null,
    "fulfillment_request_ref": null,
    "pin": null,
    "fulfillment_attempts": [],
    "transactions": [
      {
        "id": 5,
        "gateway": "bakong",
        "external_ref": "TKH-20250101-0007",
        "md5_hash": "d41d8cd98f00b204e9800998ecf8427e",
        "amount": "4000.00",
        "currency": "KHR",
        "status": "late_payment",
        "raw_payload": { "transaction_hash": "..." },
        "created_at": "2025-01-01T12:35:10Z"
      }
    ]
  }
}
```
- The first fields are the same as in the list (5.2).
- `primary_sku` says which product the customer has ordered (7.1).
- `failure_reason`: `payment_expired`, `late_payment`, `amount_mismatch`, `supplier_failed`, `out_of_stock`, `supplier_check_unavailable`, `unsupported_value`, `delivery_unclear` or `null` (see 4.1).
- `fulfillment_method` is `api_direct` or `pin_stock`. It is `null` until the order is delivered.
- `fulfillment_supplier` is who delivered: `topix`, `nexus`, `smileone`, `fazercards`, `stock` or `mock`. A real supplier is already set before we send it the order, and it stays set while this supplier may have the order. It is `null` again when the supplier has clearly refused the order.
- `fulfillment_ref` is the number that the supplier gave to the order, for example `NXB-A1B2C3D4E5`. Search for it in the account at the supplier.
- `fulfillment_request_ref` is the reference that we gave to the order at Topix. It is saved before the request, so search for it when `fulfillment_ref` is `null`. It is `null` for the other suppliers.
- `pin` is `null`, or `{ "id": 12, "masked_code": "****5678", "status": "used" }` for a gift card.
- `fulfillment_attempts[]` has every try to deliver: `id`, `method`, `status` (`success` or `failed`), `error_message`, `cost_usd`, `supplier_ref`, `created_at`. With a real supplier, `error_message` starts with `INVALID_KEY`, `OUT_OF_STOCK`, `TIMEOUT` or `UNKNOWN`, and it never contains a key or a code.
- `transactions[]` has every payment of the order. `amount` is a string with 2 decimals in the paid currency, KHR included. `status`: `verified`, `late_payment`, `duplicate_payment` or `amount_mismatch`.
- `payment_mismatch_flag`: the order has an open payment problem. `payment_mismatch_notes`: its history, one entry per line, or `null` when there never was one. The times in the notes are Cambodian time.
- `md5_hash` and `raw_payload` are only for admins.

**Failure 404** `ORDER_NOT_FOUND`.

### 5.4 Update Order Status (manual)
```
PATCH /admin/orders/{id}/status
```
**Request**
```json
{ "status": "completed", "note": "Manual fulfillment via supplier portal" }
```
**Allowed transitions:** `manual_review → completed | failed`. Everything else is rejected.
**Success 200**
```json
{ "data": { "order_number": "...", "status": "completed", "updated_at": "..." } }
```
**Failure 422** (the order is not in manual review, or the new status is not allowed)
```json
{
  "error": {
    "code": "VALIDATION_FAILED",
    "message": "Cannot change an order from completed to failed. Only manual_review can become completed or failed."
  }
}
```
**Other errors:** 400 `VALIDATION_FAILED` (unknown status, a note that is too long, or no note for `delivery_unclear`), 404 `ORDER_NOT_FOUND`.

- For a top-up (`delivery_type` = `api_direct`), this endpoint only records what the admin did. It delivers nothing and refunds nothing.
- **Gift card in Robux from Topix (`RBX-PIN-1000 Robux`):** our stock has no such cards. When the order has its code already, `completed` shows it to the customer. Without a code, `completed` only records what the admin did, so send the code to the customer first.
- **Gift card in USD (`RBX-PIN-10`):** `completed` takes a PIN from the stock, and the customer can read it at once. Without one, the answer is 422 `PIN_OUT_OF_STOCK`, or 503 `DELIVERY_UNAVAILABLE` for wrong settings, and the order does not change. It never buys a PIN. `failed` puts a reserved PIN back into the stock.
- **`delivery_unclear`:** look at the order in our account at the supplier first. When it was delivered after all, `completed` is right. For a gift card in USD, add the code from FazerCards to our stock before that (5.8), because `completed` only takes codes from there.
- `completed` sets `completed_at` to the current time. The order then counts in the report of that day.
- `supplier_ref` and `failure_reason` do not change, so the order still shows why it needed a review.
- `note` is up to 500 characters. It is **required for `delivery_unclear`** (400 `VALIDATION_FAILED` without it) and optional for every other order. For an unclear order, say what our account at the supplier shows. It is not stored in the database and no endpoint returns it. The application log has it as `admin.order.status_changed`, with the order number, the old and the new status, and the admin id.
- The order row is locked during the change. When two admins decide at the same moment, the first one wins and the second one gets the 422.

#### 5.4.1 Settle a Payment Problem
```
PATCH /admin/orders/{id}/payment-mismatch
```
**Request**
```json
{ "note": "Sent 4000 riel back to the customer" }
```
`note` is required, up to 500 characters. It is stored and only shown to admins.
**Success 200**
```json
{
  "data": {
    "order_number": "TKH-20250101-0007",
    "payment_mismatch_flag": false,
    "payment_mismatch_notes": "[2025-01-01 19:40] Received another payment of 4000.00 KHR (transaction abc123).\n[2025-01-01 20:05] Settled by admin #1: Sent 4000 riel back to the customer",
    "updated_at": "2025-01-01T13:05:00Z"
  }
}
```
**Errors:** 422 `VALIDATION_FAILED` when the order has no open payment problem, 400 `VALIDATION_FAILED` without a note, 404 `ORDER_NOT_FOUND`.

- This works for every order status and does not change the status. An order in manual review also needs its decision (5.4).
- The endpoint only records what the admin did. It moves no money.
- A further payment opens the problem again.

### 5.5 List and Edit Packages
```
GET /admin/packages?game=mlbb
```
Returns all packages of a game with their cost price, inactive packages included. `game` is required.
**Success 200**
```json
{
  "data": [
    {
      "id": 3,
      "game_id": 1,
      "name": "56 Diamonds",
      "primary_sku": "MLBB-DIA-56",
      "backup_sku": null,
      "delivery_type": "api_direct",
      "cost_price": "0.80",
      "sell_price_usd": "0.99",
      "sell_price_khr": 4000,
      "badge_note": null,
      "is_active": true
    }
  ],
  "game": { "id": 1, "slug": "mlbb", "name": "Mobile Legends: Bang Bang" }
}
```
Each item is an **admin package object**. The other package endpoints return the same object. With `game=roblox`, `game` also has `robux_paused` (5.9).
**Errors:** 400 `VALIDATION_FAILED` without `game`, 404 `GAME_NOT_FOUND`.

```
PATCH /admin/packages/{id}
```
**Request** (any subset)
```json
{
  "name": "56 Diamonds",
  "cost_price": "0.85",
  "sell_price_usd": "1.29",
  "is_active": true,
  "badge_note": "New",
  "primary_sku": "MLBB-DIA-56",
  "backup_sku": "MLBB-DIA-56-BK"
}
```
| Field | Rule |
|---|---|
| `name`, `primary_sku` | text, 1 to 255 characters |
| `backup_sku`, `badge_note` | text up to 255 characters, or `null` |
| `cost_price` | `0` to `9999.99`, at most 2 decimals |
| `sell_price_usd` | `0.01` to `9999.99`, at most 2 decimals |
| `is_active` | `true` or `false` |

Any other field is ignored. `sell_price_khr` is calculated from the USD price.
**Success 200** → `{ "data": <admin package object> }`.
**Errors:** 400 `VALIDATION_FAILED` with the problem of each field in `details`, 404 `PACKAGE_NOT_FOUND`.

- A new price or cost only affects new orders. Existing orders keep their price and their cost.
- A price below the cost is accepted. The admin panel shows it as a loss.

### 5.6 Create Package (Phase 1+)
```
POST /admin/packages
```
**Request**
```json
{
  "game_id": 1,
  "name": "172 Diamonds",
  "primary_sku": "MLBB-DIA-172",
  "backup_sku": null,
  "delivery_type": "api_direct",
  "cost_price": "2.40",
  "sell_price_usd": "2.99",
  "badge_note": null,
  "is_active": true
}
```
- `backup_sku` and `badge_note` can be left out. `is_active` is `true` by default.
- The game and the `primary_sku` decide the `delivery_type`: a Roblox package is a gift card (`pin_stock`), except when its SKU starts with `robux_viaid:`. Everything else is `api_direct`. A new SKU (5.5) decides again. The field can be left out, and only `api_direct` is accepted.
- **Roblox SKU:** the number in `RBX-PIN-10` is the value of a gift card in USD from our own stock. `RBX-PIN-1000 Robux` is a gift card with 1000 Robux, which the app buys from Topix. `robux_viaid:100` sends 100 Robux through the supplier of Robux Send: `ROBLOX_SUPPLIER_DRIVER`, or `SUPPLIER_DRIVER` when it is empty. A package with any other SKU cannot be sold (503 `DELIVERY_UNAVAILABLE`).
- **SKUs for a real supplier:** see 7.1. They are not checked here. A package with a wrong one cannot be sold (503 `DELIVERY_UNAVAILABLE`).
- All other rules are the same as in 5.5.

**Success 201** → `{ "data": <admin package object> }`.
**Errors:** 400 `VALIDATION_FAILED`, 404 `GAME_NOT_FOUND` when `game_id` does not exist.

### 5.7 Daily Profit Report
```
GET /admin/reports/daily?date=2025-01-01
```
`date` is required and has the format `YYYY-MM-DD`. Anything else returns 400 `VALIDATION_FAILED`.
**Success 200**
```json
{
  "data": {
    "date": "2025-01-01",
    "currency": "USD",
    "orders_completed": 12,
    "orders_manual_review": 1,
    "orders_failed": 0,
    "revenue_usd": "23.88",
    "cost_usd": "16.70",
    "profit_usd": "7.18",
    "by_game": {
      "mlbb": { "orders": 12, "revenue_usd": "23.88", "profit_usd": "7.18" }
    }
  }
}
```
| Field | Which orders |
|---|---|
| `orders_completed`, `revenue_usd`, `cost_usd`, `profit_usd`, `by_game` | status `completed`, and `completed_at` is on this day |
| `orders_manual_review`, `orders_failed` | this status now, and `created_at` is on this day |

- `revenue_usd` is the sum of `amount_usd`. `cost_usd` is the sum of the costs (see the rule at the top of Section 5). `profit_usd` is the difference.
- **Rounding:** every amount is a string with 2 decimals. The stored amounts have 2 decimals too and are added exactly, so nothing is rounded.
- `orders_failed` includes orders that expired without a payment.
- An order that an admin settles as `completed` counts on the day of that decision. It then no longer counts in `orders_manual_review`.
- `by_game` is `{}` when no order was completed on this day.
- A day runs from midnight to midnight in Cambodia (see Section 1, Days).

### 5.8 Roblox PIN Stock

A code is never returned in full. `masked_code` shows the last 4 characters.

#### List PINs
```
GET /admin/roblox/pins?status=available&value_usd=10&page=1&per_page=20
```
All query params are optional. `status`: `available`, `reserved`, `used` or `void`.

**Success 200**
```json
{
  "data": [
    {
      "id": 12,
      "masked_code": "****5678",
      "value_usd": "10.00",
      "status": "used",
      "order_id": 7,
      "order_number": "TKH-20250101-0007",
      "used_at": "2025-01-01T12:00:00Z",
      "created_at": "2025-01-01T11:00:00Z"
    }
  ],
  "stock": [
    { "value_usd": 5, "available": 20, "is_low": false },
    { "value_usd": 10, "available": 2, "is_low": true }
  ],
  "meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 }
}
```
- `stock` has one entry per value with an active package, whatever the filters are. `is_low` means fewer than 5.
- A code that was bought from Topix or FazerCards is in this list too. It belongs to its order from the start, so it is never `available`.
- `value_usd` is `null` for a card in Robux from Topix. These cards are never part of `stock`, because the app buys each of them for one order.

#### Add PINs
```
POST /admin/roblox/pins
```
**Request**
```json
{ "value_usd": 10, "codes": ["ABCD-1234-5678", "EFGH-1234-5678"] }
```
- `value_usd` must be the value of an active package.
- `codes`: 1 to 500 codes with 8 to 40 letters, digits or dashes each. When one of them is wrong, nothing is saved. `details` then names its place in the list, for example `codes.1`.

**Success 201**
```json
{ "data": { "added": 1, "skipped": 1 } }
```
- `skipped`: codes that were ever added before, used ones included. Dashes and letter case do not matter.

### 5.9 Routes of Robux
```
GET /admin/roblox/routes
```
**Success 200** (one entry for each route, always in this order, shortened)
```json
{
  "data": [
    {
      "route": "gamepass",
      "name": "Gamepass",
      "is_paused": true,
      "min_robux": 25,
      "packages": { "total": 12, "active": 12 },
      "status": "IN_STOCK",
      "quantity": null,
      "max_per_order": 14206,
      "cost_usd": "8.5700",
      "observed_at": "2026-12-31T05:00:00Z",
      "is_stale": false
    }
  ]
}
```
`cost_usd` is about what 1,000 Robux cost us: the lowest price for Instant Transfer, the price of the groups that have most of the stock for Group Payout (a customer cannot choose the group), and a quote for 1,000 Robux for Gamepass.

```
PATCH /admin/roblox/routes/{route}
```
**Request** `{ "is_paused": false }`. **Success 200:** the list from above. The packages stay as they are, but when all packages of the route are inactive, a start switches all of them on. Orders that exist already are still delivered. `group_payout` and `gamepass` are stopped after the migration. `instant_transfer` is the same switch as `PATCH /admin/roblox/robux` below.

```
POST /admin/roblox/routes/{route}/prices
```
**Request** `{ "markup_percent": "10" }`, from 0 to 200 with up to 2 decimals.
**Success 200** `{ "data": { "created": 8, "updated": 0, "without_price": [20000], "routes": [ ... ] } }`
- Every package of the route gets the price that Limblox asks now as `cost_price`, and this price plus the markup, rounded up to cents, as `sell_price`. Other routes do not change.
- A route without packages gets them, with the amounts of Instant Transfer from the minimum of the route. Their mappings are verified, because the SKU was made from the route.
- `without_price` are amounts that nobody can send now. Their old price stays.
- One question to Limblox, for Gamepass one for each package. Limit: 3 requests / minute.
- **Errors:** 400 `VALIDATION_FAILED`, 404 for an unknown route, 503 `SUPPLIER_CHECK_UNAVAILABLE` when Limblox does not answer. Then nothing has changed.
- `admin_audit_logs` keeps `robux_route.paused` and `robux_route.prices_set`.

**Pause Instant Transfer** (the older address)
```
PATCH /admin/roblox/robux
```
**Request**
```json
{ "robux_paused": true }
```
`robux_paused` is required. `true` stops the sale, `false` starts it again.
**Success 200**
```json
{ "data": { "robux_paused": true } }
```
**Errors:** 400 `VALIDATION_FAILED`, 404 `GAME_NOT_FOUND` when the database has no Roblox.

- While the sale is paused, `robux_send.in_stock` (2.1) is `false`, and a new order for Robux answers 503 `DELIVERY_UNAVAILABLE`.
- A pause does not change the packages, and gift cards stay on sale. Orders that exist already can still be paid and are delivered.
- The start does not change them either, so a package that an admin has switched off stays off. But when **all** packages with a `robux_viaid:` SKU are inactive, there is nothing to sell, and so `false` switches all of them on. This also works when nobody has paused the sale.
- The application log keeps every change with the ID of the admin (`admin.robux.paused`).

#### Products of GameCore
```
GET /admin/roblox/gamecore
POST /admin/roblox/gamecore/sync
POST /admin/roblox/gamecore/products/{id}/link
PATCH /admin/roblox/gamecore/products/{id}      { "is_paused": false }
POST /admin/roblox/gamecore/prices              { "kind": "card", "markup_percent": "10" }
```
**Success 200,** the same for all of them. `prices` also has `updated`, the number of packages with a new price:
```json
{ "data": { "is_enabled": true, "products": [
  { "id": 7, "product_id": 170452955, "name": "30 AUD", "kind": "card", "amount": "30 AUD", "regions": ["AU"], "problem": null,
    "cost_usd": "20.4800", "status": "IN_STOCK", "observed_at": "2026-12-31T05:00:00Z", "is_stale": false, "is_started": false,
    "packages": [ { "id": 50, "name": "30 AUD Gift Card", "primary_sku": "RBX-PIN-30 AUD", "is_active": true, "sell_price_usd": "22.53" } ],
    "has_package": true }
] } }
```
- `kind`: `card`, `top_up` (Robux by username), or `null` for a product that we cannot order. Then `problem` is `delivery_type`, `fields` or `amount`.
- `sync` asks GameCore for the list, at most 6 times / minute. New products are paused. 503 `SUPPLIER_CHECK_UNAVAILABLE` when GameCore does not answer or is switched off.
- `link` links the product to the packages with the same amount. A card without a package gets one, with `SUPPLIER_MARKUP_PERCENT`. 404 `PACKAGE_NOT_FOUND` when there is no Instant Transfer of this amount.
- `PATCH` starts or stops the sale. The start also verifies the mappings. 404 `MAPPING_NOT_FOUND` without a package.
- `prices`: cards get the price of GameCore plus the markup, rounded up to cents. For `top_up` a sell price is only raised, because Limblox delivers most of the time. `cost_usd` already contains the 5 % of GameCore.

See [integrations/gamecore.md](integrations/gamecore.md).

### 5.10 Suppliers and Mappings
A mapping says which product of a supplier a package is. The app makes it from `primary_sku`, and never from the display name. **It only describes:** what customers can buy and who delivers it does not depend on a mapping.

```
GET /admin/suppliers
```
**Success 200** (one entry for each supplier, shortened)
```json
{
  "data": [
    {
      "code": "limblox",
      "name": "LimbLox",
      "balance": { "balance_usd": "9.93", "checked_at": "2026-12-31T05:00:00Z", "low_balance_usd": "5.00", "is_low": false, "is_counted": false },
      "capabilities": [
        { "name": "stock_quantity", "status": "verified", "evidence": "GET /instant/stock, a pool that all customers share. Documentation only, no real answer yet" }
      ],
      "mappings": [
        { "state": "unverified", "total": 17 },
        { "state": "verified", "total": 0 },
        { "state": "disabled", "total": 0 }
      ]
    }
  ]
}
```
- `capabilities` always has the same 12 names. `status` is `verified`, `not_supported`, `unknown` or `not_tested`. The list is part of the code (`SupplierCapabilities`), and no request asks a supplier.

- `balance` is our money there from the last check. `balance_usd` and `checked_at` are `null` before the first one.

```
PATCH /admin/suppliers/{code}
```
**Request** `{ "low_balance_usd": "5.00" }`: below this amount the admin gets an alert (5.12). `{ "balance_usd": "50.00" }` only for a supplier with `is_counted: true` (GameCore): it cannot tell us the balance, so the owner enters it, and every order is subtracted. For the others → 400. **Success 200:** the new `balance`. **Errors:** 400 `VALIDATION_FAILED`, 404 `SUPPLIER_NOT_FOUND`. The new limit counts at once. When a lower limit ends an alert, no message says that the money is back.

```
GET /admin/inventory/mappings?supplier=limblox&state=unverified&game=roblox&page=1&per_page=20
```
All filters are optional. `per_page` is 1 to 100.
**Success 200**
```json
{
  "data": [
    {
      "id": 5,
      "supplier": "limblox",
      "package": { "id": 40, "name": "100 Robux", "game": "roblox", "primary_sku": "robux_viaid:100", "delivery_type": "api_direct", "is_active": true },
      "product_code": "instant_transfer",
      "is_shared_pool": true,
      "pool_units": 100,
      "state": "unverified",
      "has_duplicate": false,
      "region": null,
      "note": null,
      "verified_by": null,
      "verified_at": null
    }
  ],
  "meta": { "current_page": 1, "per_page": 20, "total": 1, "last_page": 1 }
}
```
- `product_code` is the product as the supplier writes it. At Topix, it is the game and the denomination: `mlbb:86`, `roblox:1000 Robux`.
- **LimbLox has one stock of Robux for all of its customers.** So all packages have the same product, `is_shared_pool` is `true`, and `pool_units` is how many Robux one sale takes from the pool. For other products it is `null`.
- `has_duplicate`: another package on sale is the same product in the same amount.
- Gift cards in USD and SKUs that neither Topix nor LimbLox knows have no mapping.

```
PATCH /admin/inventory/mappings/{id}
```
**Request**
```json
{ "state": "verified", "primary_sku": "robux_viaid:100", "region": "Global", "note": "Checked in the price list" }
```
- `state` is `unverified`, `verified` or `disabled`. `primary_sku` is the SKU that the admin has seen. `region` (50 characters) and `note` (500) are optional, and a missing one is removed.
- **Success 200:** `{ "data": { ... } }` with the mapping as in the list.
- **Errors:** 400 `VALIDATION_FAILED`, 404 `MAPPING_NOT_FOUND`, 409 `MAPPING_OUTDATED` when the package has another SKU by now. Then nothing changes.
- A new SKU (5.5) makes the mapping `unverified` again and removes its region and note, because the admin has checked another product. A SKU without a supplier removes the mapping.
- `admin_audit_logs` keeps every change with the admin, and the values before and after it. A mapping that is new and unverified is not a change.
- `php artisan inventory:map-packages` makes the mappings of packages from before v1.9, and after a change of a SKU in the database. It can run at any time and keeps what an admin has decided.

### 5.11 Stock Monitoring and History
What the last checks of the suppliers have saved. **Nothing here changes what customers can buy:** checkout reads no stock status before Phase 4.

The stock status of a product is kept apart from the health of the supplier API. A healthy supplier can be sold out.

| Stock status | Meaning |
|---|---|
| `IN_STOCK` | The supplier positively confirmed a quantity above the low-stock limit (LimbLox only) |
| `LOW_STOCK` | A verified quantity is at or below the limit. For LimbLox: 5,000 Robux of the shared pool (decision D9) |
| `OUT_OF_STOCK` | The supplier confirmed that nothing is available: the pool is 0 or cannot fill any order, or the product is missing from a good price list of Topix |
| `UNKNOWN` | No current evidence: a product of Topix is in its price list, which does not say that it is in stock (decision D1) |
| `API_ERROR` | The last check failed or its answer was unusable. **Never `OUT_OF_STOCK`.** The last good quantity and cost stay, and are old |

| Supplier health | Meaning |
|---|---|
| `HEALTHY` | The latest checks of all scopes succeeded |
| `DEGRADED` | One scope failed (not 3 times in a row), or one of the price lists of Topix failed while another works |
| `UNAVAILABLE` | Three failed checks in a row, or a rejected key |
| `UNKNOWN` | No check for longer than the freshness window (and 1 hour after a failure), so an old answer proves nothing |

- **LimbLox has one stock of Robux that all its customers share.** The quantity is never a number of packages. `exceeds_pool` marks a package whose amount is larger than the largest order that the pool can fill now.
- A product is **fresh** while its last good answer is younger than the limits: Topix 90 minutes, LimbLox 5 minutes. Older data is stale.
- **A failed check of Topix never blocks the shop.** An empty list, a list with no usable price, or one that suddenly misses more than half of our products in that game (at least 5) for 20 minutes in a row is a failed check. A price list that is still missing them after 20 minutes is true.

```
GET /admin/inventory/summary
```
**Success 200** (shortened)
```json
{
  "data": {
    "is_automatic": false,
    "suppliers": [
      {
        "code": "limblox",
        "name": "LimbLox",
        "health": "HEALTHY",
        "last_error": null,
        "last_attempt_at": "2026-12-28T12:00:00Z",
        "last_success_at": "2026-12-28T12:00:00Z",
        "latency_ms": 310,
        "is_syncing": false,
        "fresh_minutes": 5,
        "counts": [{ "status": "IN_STOCK", "total": 1 }],
        "stale": 0,
        "pool": {
          "status": "IN_STOCK",
          "reason": "shared_pool",
          "quantity": 14500,
          "max_per_order": 5000,
          "cost_usd": "5.8000",
          "observed_at": "2026-12-28T12:00:00Z",
          "attempted_at": "2026-12-28T12:00:00Z",
          "is_stale": false,
          "low_stock": 5000,
          "route": "instant_transfer",
          "name": "Instant Transfer",
          "is_paused": false
        },
        "pools": [ ... ]
      }
    ]
  }
}
```
- `pools` has the stock of the three routes of Robux in the shape of `pool`, also before there is a package. `pool` is Instant Transfer. `quantity` of `gamepass` is always `null`. Topix has no pools. https://limblox.com/live shows the sum of all routes.
- `is_automatic` is `INVENTORY_SYNC_ENABLED` of the server. `pool` is `null` for Topix. For Topix, `counts` has one entry for each status.
- `cost_usd` of a pool is about the price of 1,000 Robux, because every package takes another amount, see 5.9.

```
GET /admin/inventory/items?q=&supplier=&game=&status=&freshness=fresh|stale&page=1&per_page=20
```
**Success 200:** `{ "data": [ ... ], "meta": { "current_page", "per_page", "total", "last_page" } }`. One row for each mapping, problems first. `q` matches the name or SKU of the package, or the product code.
```json
{ "id": 5, "supplier": "limblox", "package": { "id": 40, "name": "500 Robux", "game": "roblox", "primary_sku": "robux_viaid:500", "is_active": true },
  "product_code": "instant_transfer", "is_shared_pool": true, "pool_units": 500, "exceeds_pool": false, "mapping_state": "unverified",
  "status": "IN_STOCK", "reason": "shared_pool", "quantity": 14500, "max_per_order": 5000, "cost_usd": "5.8000",
  "observed_at": "2026-12-28T12:00:00Z", "attempted_at": "2026-12-28T12:00:00Z", "is_stale": false }
```
- `quantity` and `cost_usd` are `null` when the supplier does not give them. `observed_at` is the last good answer and `attempted_at` the last question.

```
GET /admin/inventory/history?q=&supplier=&status=&from=&to=&page=1&per_page=20
```
**Success 200:** like the items. One row for each **change**: a new status, a new price of a product with a stock of its own, or a new quantity of the pool (at most one row per 10 minutes). `previous_status` and `status`, `reason`, `quantity`, `cost_usd`, `packages` (names), and `observed_at`. `kind` is `status`, `cost` or `quantity`. Rows are kept for 90 days.

```
GET /admin/inventory/trends?range=24h|7d
```
**Success 200:** `pool` (quantity of the shared pool, `null` when a check failed), `low_stock` (5,000), and `checks`: one entry per hour (6 hours for `7d`) with the number of checks, failed checks and the average latency in milliseconds for each supplier (`latency_ms` is `null` without a successful check).

```
GET /admin/suppliers/{code}/runs?ids[]=1&ids[]=2
```
**Errors:** 404 `SUPPLIER_NOT_FOUND`, 400 `VALIDATION_FAILED`. Up to 10 ids. Without ids, the latest 20 runs.

```
POST /admin/suppliers/{code}/refresh
```
**Success 202** `{ "data": [ { "id": 1, "scope": "mlbb", "status": "queued", "is_manual": true, ... } ] }`. Topix has four runs (one for each price list), LimbLox three (one for each route). The work runs on the `low` queue, so paid orders go first. A result arrives through `GET /admin/suppliers/{code}/runs`.
**Errors:** 404 `SUPPLIER_NOT_FOUND`, 409 `SYNC_IN_PROGRESS` while a check of this supplier is open, 429 `RATE_LIMITED` (once per minute and supplier, for all admins together).
- The same rules as the scheduler: no key → skipped (`not_configured`); the supplier asked us to wait → skipped (`supplier_asked_to_wait`); Topix with 12 or fewer of its 20 questions left in the minute → skipped (`rate_budget`), so that the polling of paid orders keeps its share.
- A run that was queued or running for more than 5 minutes is given up (`interrupted`) and can no longer change anything.
- **The scheduler** dispatches these jobs when `INVENTORY_SYNC_ENABLED=true`: one price list of Topix per minute, each every 30 minutes; the three routes of LimbLox every minute, as jobs of their own. After a failure the wait doubles (Topix from 5 to 30 minutes, LimbLox from 1 to 15), and a rejected key is tried once an hour. The scheduler only queues jobs.

### 5.12 Alerts
Durable alerts for the admin panel and Telegram. **The database alert is the source of truth:** Telegram is a second channel, and a failed or lost Telegram message never removes the alert. Resolving an alert never changes an order, a payment or a supplier delivery.

| Type | Severity | Opened when |
|---|---|---|
| `low_stock` | `MEDIUM` | A fresh pool of LimbLox is at or below 5,000 Robux |
| `out_of_stock` | `HIGH` | A fresh pool of LimbLox cannot fill any order, or a product of Topix is missing from a fresh price list |
| `stock_restored` | `LOW` | The product or the pool that had an open stock alert is available again |
| `supplier_degraded` | `HIGH` | One price list of Topix fails, or fewer than 3 LimbLox checks fail in a row |
| `supplier_unavailable` | `CRITICAL` | 3 failed checks in a row (for LimbLox, of every route), or a rejected key |
| `supplier_recovered` | `LOW` | A supplier that was degraded or unavailable works again |
| `sync_failure` | `MEDIUM` | A stock check of one price list fails. Resolves itself when the same price list succeeds |
| `order_stuck` | `CRITICAL` | An order is `paid` or `processing` longer than `INVENTORY_STUCK_ORDER_MINUTES` (default 25). Resolves itself when the order leaves those statuses |
| `low_balance` | `HIGH` | Our balance at Topix or LimbLox is below its limit (5.10). Sent again after 6 hours, at once when it has lost 1 USD more since the last message, and at once when it falls below 1 USD |
| `balance_restored` | `LOW` | The balance is at or above the limit again. Sent once |

**Balances** are read every 5 minutes, after every order at the supplier, and when a customer wants a package that costs more than we have there. The last case also sends `low_supplier_balance` at once, at most once per hour. The messages about a balance are in Khmer and English. The time of the last message is in the database and not in Redis, so a cleared cache sends nothing twice. A stopped route of Robux opens no stock alert.

Statuses: `OPEN`, `ACKNOWLEDGED`, `RESOLVED`, `SUPPRESSED` (reserved). **One active alert per problem at a time** (`open_key`, unique in the database): repeated unchanged observations update the same alert (`last_seen_at`), and a reminder is sent at most once per `INVENTORY_ALERT_COOLDOWN_MINUTES` (default 60). Information alerts (`stock_restored`, `supplier_recovered`) are not reminded. The stock alert of a product stays open during a failed check (`API_ERROR`); it is not turned into anything else.

**Telegram deliveries** (`notification_deliveries`): written together with the alert in one transaction with status `PENDING`, then sent by `DeliverAlertNotificationJob` on the `default` queue (one of the existing single queue worker's queues). Status is `PENDING`, `DELIVERED` or `FAILED`; `attempts`, `last_attempt_at`, `delivered_at`, `last_error` and `next_attempt_at` are kept. A failed message is not lost: the scheduler runs `alerts:sweep` every minute, which queues again every row that is due (a `429` waits `retry_after` seconds; other failures wait 1, 2, 4 ... minutes, at most 60). No database lock is open during the Telegram request, and the bot token is never stored in `last_error`.

```
GET /admin/alerts?status=&severity=&type=&supplier=&package_id=&q=&from=&to=&page=1&per_page=20
```
**Success 200:** `{ "data": [ Alert ], "meta": { "current_page", "per_page", "total", "last_page" } }`, newest first. `q` matches the name or SKU of the package, or the order number. `from` and `to` are days in Cambodia and compare with `detected_at`.
```json
{
  "id": 12,
  "type": "out_of_stock",
  "severity": "HIGH",
  "status": "OPEN",
  "supplier": "limblox",
  "package": { "id": 40, "name": "100 Robux", "game": "roblox", "primary_sku": "robux_viaid:100" },
  "supplier_product": { "id": 3, "product_code": "instant_transfer", "is_shared_pool": true },
  "order": { "id": 5, "order_number": "TKH-20250101-0007", "status": "processing" },
  "context": { "supplier": "limblox", "product_code": "instant_transfer", "status": "OUT_OF_STOCK", "reason": "shared_pool", "quantity": 0, "is_shared_pool": true },
  "detected_at": "2026-12-28T12:00:00Z",
  "last_seen_at": "2026-12-28T12:01:00Z",
  "acknowledged_at": null,
  "acknowledged_by": null,
  "resolved_at": null,
  "resolved_by": null,
  "resolution_note": null,
  "delivery": { "status": "DELIVERED", "attempts": 1, "next_attempt_at": null, "last_attempt_at": "2026-12-28T12:00:02Z", "delivered_at": "2026-12-28T12:00:02Z" }
}
```
- Relations may be `null`: a shared pool alert has no package; an order alert has an order and a package.
- `context` only has safe facts. The shape depends on the type: stock alerts have `status`, `previous_status`, `reason`, `quantity`, `is_shared_pool`; supplier health alerts have `health`, `previous_health`, `last_error`; `sync_failure` has `scope`, `error_category`, `consecutive_failures`; `order_stuck` has `order_number`, `order_status`, `paid_at`, `age_minutes`, `supplier`.
- `delivery` is the newest Telegram delivery, or `null`.

```
GET /admin/alerts/summary
```
**Success 200:** `{ "data": { "open": 2, "acknowledged": 1, "critical_open": 1, "low_balances": [ { "code": "topix", "name": "Topix", "balance_usd": "4.12", "low_balance_usd": "5.00" } ] } }`. `low_balances` are the suppliers whose balance is below the limit, for the warning on every page. `open` is the count of `OPEN` alerts (not yet acknowledged), `critical_open` of `OPEN` alerts with severity `CRITICAL`.

```
GET /admin/alerts/{id}
```
**Success 200:** the alert as in the list, plus `deliveries`: every delivery, newest first, with `id`, `channel` (`telegram`), `status`, `attempts`, `next_attempt_at`, `last_attempt_at`, `delivered_at`, `last_error`, `created_at`.
**Errors:** 404 `ALERT_NOT_FOUND`.

```
PATCH /admin/alerts/{id}/acknowledge
```
No body. **Success 200:** the alert as in the detail, with status `ACKNOWLEDGED`, `acknowledged_at` and `acknowledged_by`. Acknowledging again returns the same alert. **Errors:** 404 `ALERT_NOT_FOUND`, 409 `ALERT_STATE_INVALID` when the alert is resolved or suppressed.

```
PATCH /admin/alerts/{id}/resolve
```
**Request** `{ "note": "Stock is back in the price list." }`: `note` is required, at most 500 characters.
**Success 200:** the alert as in the detail, with status `RESOLVED`, `resolved_at`, `resolved_by` and `resolution_note`. The alert no longer holds its `open_key`, so a new problem of the same kind opens a new alert.
**Errors:** 400 `VALIDATION_FAILED`, 404 `ALERT_NOT_FOUND`, 409 `ALERT_STATE_INVALID`.
- Every acknowledgement and resolution writes a row to `admin_audit_logs` (`alert.acknowledged`, `alert.resolved`, with the admin and the values before and after). Automatic openings and resolutions by the system write `alert.auto_resolved` with no admin.
- Neither action changes an order, a payment or a supplier delivery.

### 5.13 Action Center
One operational feed of active alerts (`OPEN`, `ACKNOWLEDGED`) and orders that need an admin, with internal notes and a timeline. **It never changes an order, a payment or a supplier delivery.** An order status, a payment problem or a supplier binding only changes by the explicit order actions of 5.4 and 5.5.

Item types:
- **Alert** (`item_type: alert`, id `alert-{id}`): every alert of 5.12.
- **Order** (`item_type: order`, id `order-{id}`): an order with `payment_mismatch_flag` (`order_payment_mismatch`, `HIGH`), or in `manual_review` (`order_manual_review`; `CRITICAL` when `failure_reason` is `delivery_unclear`, otherwise `HIGH`), or `paid`/`processing` for longer than `INVENTORY_STUCK_ORDER_MINUTES` without an active alert linked to it (`order_unresolved_delivery`, `CRITICAL`). An order that has an active alert (`order_stuck`) appears only as that alert.

Issue status: `OPEN`, `ACKNOWLEDGED`, `RESOLVED`, `SUPPRESSED` (alerts), and for an order issue the last acknowledgement or resolution (no action yet = `OPEN`). A new issue type of the same order starts `OPEN` again (for example, after a payment mismatch is settled, the order is still in `manual_review`). `title`, `description` and `next_step` are Khmer texts from the server. `age_minutes` is the live age since `detected_at` (alerts: `detected_at`; order issues: `updated_at`, or `paid_at` for an unresolved delivery).

```
GET /admin/action-center/summary
```
**Success 200:**
```json
{
  "data": {
    "active": 5, "open": 3, "acknowledged": 2,
    "by_severity": { "CRITICAL": 1, "HIGH": 2, "MEDIUM": 1, "LOW": 1 },
    "by_item_type": { "alert": 3, "order": 2 },
    "by_type": { "out_of_stock": 1, "order_manual_review": 1 }
  }
}
```
`active` counts unresolved issues (`OPEN` and `ACKNOWLEDGED`).

```
GET /admin/action-center/issues?status=&severity=&item_type=&q=&page=1&per_page=20
```
- `status`: `ACTIVE` (default), `OPEN`, `ACKNOWLEDGED`, `RESOLVED`, `SUPPRESSED`, `ALL`.
- `severity`: `CRITICAL`, `HIGH`, `MEDIUM`, `LOW`. `item_type`: `alert`, `order`. `q`: order number, player, package, SKU, product code, supplier or title.
- Order: severity first (`CRITICAL` to `LOW`), then the oldest first.
**Success 200:** `{ "data": [ Issue ], "meta": { "current_page", "per_page", "total", "last_page" } }`.
```json
{
  "id": "alert-12",
  "item_type": "alert",
  "type": "out_of_stock",
  "severity": "HIGH",
  "status": "OPEN",
  "title": "អស់ពីស្តុក",
  "description": "…",
  "next_step": "…",
  "detected_at": "2026-12-28T12:00:00Z",
  "age_minutes": 32,
  "supplier": "limblox",
  "package": { "id": 40, "name": "100 Robux", "game": "roblox", "primary_sku": "robux_viaid:100" },
  "supplier_product": { "id": 3, "product_code": "instant_transfer", "is_shared_pool": true },
  "order": null,
  "context": { "supplier": "limblox", "product_code": "instant_transfer", "status": "OUT_OF_STOCK", "reason": "shared_pool", "quantity": 0, "is_shared_pool": true },
  "acknowledged_at": null, "acknowledged_by": null,
  "resolved_at": null, "resolved_by": null, "resolution_note": null,
  "notes_count": 0
}
```
- For an order issue, `package` and `order` are set, `supplier_product` is `null`, and `context` has `order_number`, `order_status`, `failure_reason`, `payment_mismatch_flag`, `paid_at` and `fulfillment_supplier`.

```
GET /admin/action-center/issues/{issue}
```
**Success 200:** the issue as in the list, plus `timeline`: oldest first, entries `{ "id", "kind", "actor", "body", "created_at" }`. `kind` is `opened`, `note`, `acknowledged`, `resolved` or `auto_resolved`; `actor` is the admin name or `ប្រព័ន្ធ`; `body` is the note or resolution note. It combines internal notes (`admin_issue_notes`), alert transitions and `admin_audit_logs`.
**Errors:** 404 `ISSUE_NOT_FOUND`.

```
POST /admin/action-center/issues/{issue}/notes
```
**Request** `{ "body": "Called the supplier." }`: `body` is required, at most 2000 characters.
**Success 201:** `{ "data": <issue detail> }`. Writes `admin_issue_notes` and `admin_audit_logs` (`issue.note_added`). A note is allowed on a resolved issue too.

```
PATCH /admin/action-center/issues/{issue}/acknowledge
```
No body. **Success 200:** `{ "data": <issue detail> }` with status `ACKNOWLEDGED`. Acknowledging twice returns the same issue. For an alert it is the acknowledgement of 5.12.
**Errors:** 400 `VALIDATION_FAILED`, 404 `ISSUE_NOT_FOUND`, 409 `ISSUE_STATE_INVALID`.

```
PATCH /admin/action-center/issues/{issue}/resolve
```
**Request** `{ "note": "Checked with the supplier." }`: `note` is required, at most 500 characters.
**Success 200:** `{ "data": <issue detail> }` with status `RESOLVED`, `resolved_at`, `resolved_by` and `resolution_note`. For an alert it is the resolution of 5.12 together with the note.
**Errors:** 400 `VALIDATION_FAILED`, 404 `ISSUE_NOT_FOUND`, 409 `ISSUE_STATE_INVALID`.
- Every acknowledgement and resolution of an order issue writes `admin_issue_notes` (with `action` `acknowledged` or `resolved` and safe metadata) and `admin_audit_logs` (`issue.acknowledged`, `issue.resolved`). For an alert it is `alert.acknowledged` and `alert.resolved`.
- **No order, transaction or supplier field changes** by any Action Center action. The response never contains a key or a token.

### 5.14 Manual-first Supplier Routing
Owner-only, manual approval before any alternative supplier order is sent (decisions D3, D4 and D5; spec section 11). **No automatic failover and never two supplier orders.** Both endpoints need the feature flag `INVENTORY_ROUTING_ENABLED=true` (default `false`) and the `owner.routing` middleware: the signed-in admin must be the owner (`users.is_owner`), must have confirmed 2FA (`users.two_factor_confirmed_at`), and the token must carry `owner:2fa` (5.1). Mock mode only asks for the owner, not for 2FA. Otherwise the answer is 403 `ROUTING_DISABLED`, `ROUTING_OWNER_ONLY` or `ROUTING_2FA_REQUIRED`. Every decision and its result are written to `admin_audit_logs` (`routing.approved`, `routing.outcome`, and `routing.revalidation_failed` when no order was sent); evidence never contains a supplier key or token.

**D3 — which orders may be routed**
Only paid orders in `processing` or `manual_review` that were never submitted or bound to a supplier: `boundSupplier()` is null, there is no `fulfillment_supplier`, `fulfillment_request_ref`, `fulfillment_ref`, `supplier_ref` or `fulfillment_method`, no row in `fulfillment_attempts`, no unsettled `payment_mismatch_flag`, no `delivery_unclear`, and no active routing decision. Refused, timed-out or ambiguous supplier attempts keep their reference or attempt and are never eligible again.

**Candidates**
Only `package_supplier_mappings` with state `verified` for an active Topix or LimbLox supplier are compared, using saved data only. A candidate is eligible when it is not the preferred supplier, the supplier health is `HEALTHY`, its stock data is fresh and available for this package (Topix listed; LimbLox fresh pool enough for `pool_units` and `max_per_order`), both the cost and margin are known, and `cost <= amount_usd` (USD). Evidence includes health, availability and freshness, cost and currency, expected margin, verified mapping, and delivery constraints. A Robux order to Topix says `notice_code: up_to_7_days` and `requires_customer_consent: true`; Limblox says `5_60_seconds`. Balance and live recipient/price checks run at approval, outside the database transaction.

```
GET /admin/orders/{id}/routing-candidates
```
**Success 200:** `{ "data": { "enabled": true, "order": { "id", "order_number", "status", "package_name", "primary_sku", "game", "amount_usd", "preferred_supplier" }, "eligibility": { "eligible", "code", "reasons", "message" }, "active_decision": Decision|null, "candidates": [ Candidate ] } }`.
`eligibility.reasons` may have `not_paid`, `status_not_eligible`, `already_sent_or_bound`, `attempt_exists`, `payment_mismatch`, `delivery_unclear`, `routing_exists`, `package_missing`. A candidate has `mapping_id`, `supplier: { code, name }`, `supplier_sku`, `region`, `is_preferred`, `eligible`, `ineligible_reasons`, `health`, `availability: { status, quantity, max_per_order, observed_at, is_fresh, fresh_minutes }`, `cost_usd`, `currency`, `expected_margin_usd`, `delivery: { notice_code, requires_customer_consent }`, `mapping: { verified_at, pool_units }`. `ineligible_reasons` may have `preferred_supplier`, `health_unknown`, `health_degraded`, `health_unavailable`, `stock_stale`, `api_error`, `out_of_stock`, `pool_too_small`, `cost_unknown`, `margin_negative`. An order that is not eligible still answers 200 with its reasons.
**Errors:** 401 `UNAUTHENTICATED`, 403 `FORBIDDEN`/`ROUTING_DISABLED`/`ROUTING_OWNER_ONLY`/`ROUTING_2FA_REQUIRED`, 404 `ORDER_NOT_FOUND`.

```
POST /admin/orders/{id}/routing-decisions
```
**Request**
```json
{
  "supplier": "topix",
  "package_supplier_mapping_id": 3,
  "confirmed": true,
  "customer_consent_note": "Customer agreed: Topix can take up to 7 days."
}
```
- `supplier`: `topix` or `limblox`; `package_supplier_mapping_id`: the verified mapping of this package and supplier; `confirmed`: must be true (required for every approval).
- **D4:** for a `robux_viaid:*` order routed to Topix, `customer_consent_note` is required, non-empty and at most 1000 characters (Topix can take up to 7 days; Limblox is 5–60 seconds). Optional otherwise.
**Success 201:** `{ "data": Decision }`.
```json
{
  "id": 1, "order_id": 7, "order_number": "TKH-20251229-0007",
  "status": "submitted", "outcome_code": "accepted",
  "supplier": "topix", "supplier_name": "Topix", "supplier_sku": "robux_viaid:100",
  "cost_usd": "0.9000", "currency": "USD", "expected_margin_usd": "0.30",
  "customer_consent_note": "Customer agreed: Topix can take up to 7 days.",
  "approved_by": "Admin", "approved_at": "2026-12-29T12:00:00Z",
  "evidence": { "preferred_supplier": "limblox", "chosen": {}, "candidates": [], "eligibility": {}, "revalidated_at": "...", "live_revalidation": {} }
}
```
`status` is `approved`, `submitted`, `reconciliation_required`, `refused` or `failed`. `outcome_code` is `accepted`, `pending`, `reconciliation_required`, `refused` or `failed`. Only one active decision per order is allowed by the database (unique `active_order_id`), also when two approvals arrive at the same time.
- The mapping and supplier are revalidated live **outside** the database transaction before the order is locked and the decision saved. The approved supplier is then submitted once through the existing supplier driver (`SupplierClient::claim` + idempotency). A manual_review order is set to `processing` (its old reason is kept in the audit row).
- Accepted by Topix: `submitted`/`accepted`; Topix reports the result later (`topix:poll-pending` or webhook). Accepted by Limblox (order number saved): `submitted`/`pending`, and `FulfillOrderJob` asks for its status; later workers keep the routed supplier from the decision.
- **Ambiguous timeout after a claim** (or a pending answer without an order number): `reconciliation_required`, the order goes to `manual_review` with `delivery_unclear`, the admin is alerted, and nothing is retried automatically. A new approval answers 409 `ROUTING_DECISION_EXISTS`; the order stays bound to that supplier. Reconcile with the supplier or its webhook before any manual action.
- A clear refusal: `refused` (order `manual_review`, `failure_reason: supplier_failed`; the saved request reference stays, so the order cannot be routed again). A failure before any claim: `failed` with a failed attempt row.
**Errors:** 400 `VALIDATION_FAILED`, 401 `UNAUTHENTICATED`, 403 `FORBIDDEN`/`ROUTING_DISABLED`/`ROUTING_OWNER_ONLY`/`ROUTING_2FA_REQUIRED`, 404 `ORDER_NOT_FOUND`, 409 `ORDER_NOT_ROUTABLE`/`ROUTING_DECISION_EXISTS`/`ROUTING_REVALIDATION_FAILED`, 422 `ROUTING_CANDIDATE_INVALID`/`ROUTING_CONSENT_REQUIRED`.
**Admin UI:** `/admin/orders/{id}` (orders in `processing` or `manual_review`) and the order issue in the Action Center show the Khmer manual routing panel; an explicit confirmation dialog is required, with the D4 note field for Robux to Topix.

---

## 6. Postman Collection Structure

Save all requests to `postman/collection.json` with this folder structure:

```
TopUpKH/
├── Env/
│   ├── local       (base_url = http://localhost/api)
│   └── production
├── Phase 1 - MLBB/
│   ├── Public/
│   │   ├── List Games
│   │   ├── List Packages (mlbb)
│   │   ├── MLBB Lookup (success)
│   │   ├── MLBB Lookup (auto-strip "id (zone)")
│   │   ├── MLBB Lookup (invalid)
│   │   ├── Create Order
│   │   ├── Poll Order (pending → completed)
│   │   └── Poll Order (not found)
│   ├── Webhook/
│   │   ├── Bakong Confirm (valid signature)
│   │   ├── Bakong Confirm (bad signature)
│   │   ├── Topix Report (valid signature, unknown order)
│   │   ├── Topix Report (bad signature)
│   │   ├── Topix Report (older than 5 minutes)
│   │   ├── AnajakPay Report (valid hash, unknown order)
│   │   ├── AnajakPay Report (bad hash)
│   │   └── PayWay Report (unknown order)
│   └── Admin/
│       ├── Login
│       ├── Login (wrong password)
│       ├── List Orders
│       ├── View Order
│       ├── Update Order Status (manual)
│       ├── Settle Payment Problem (nothing to settle)
│       ├── List Packages (mlbb, with inactive)
│       ├── Create Package
│       ├── Edit Package
│       ├── Daily Report
│       ├── List Suppliers
│       ├── Stock Summary
│       ├── Stock Items (roblox)
│       ├── Stock History
│       ├── Stock Trends
│       ├── Refresh Stock (limblox)
│       ├── Alert Summary
│       ├── List Alerts
│       ├── Action Center Summary
│       ├── Action Center Issues
│       ├── List Mappings (unverified)
│       ├── Logout
│       └── List Orders (after logout)
├── Phase 2 - Free Fire/
│   ├── List Packages (freefire)
│   ├── Free Fire Lookup (success)
│   ├── Free Fire Lookup (invalid)
│   ├── Create Order (freefire)
│   └── Poll Order (freefire)
├── Phase 3 - Roblox/
│   ├── List Packages (roblox)
│   ├── Roblox Lookup (success)
│   ├── Roblox Lookup (auto-strip "@")
│   ├── Roblox Lookup (invalid)
│   ├── Roblox Lookup (banned)
│   ├── Login
│   ├── Add PINs
│   ├── List PINs
│   ├── Pause Robux
│   ├── List Games (Robux paused)
│   ├── Sell Robux Again
│   ├── Create Order (roblox)
│   ├── Create Order (age not confirmed)
│   ├── Poll Order (roblox)
│   ├── Show PIN (wrong token)
│   └── Show PIN (not paid yet)
└── Errors/
    ├── 400 Validation Failed
    ├── 401 Webhook Invalid Signature
    ├── 404 Order Not Found
    ├── 409 Order Already Paid
    ├── 422 Invalid Player
    ├── 429 Rate Limited
    └── 503 Lookup Unavailable
```

Environment variables per collection:
- `base_url`
- `order_number`, `public_token` (auto-set from Create Order response)
- `admin_email`, `admin_password`
- `admin_token` (auto-set from Login response)
- `package_id`
- `freefire_package_id` (auto-set from List Packages (freefire))
- `roblox_package_id` (auto-set from List Packages (roblox))
- `topix_webhook_secret` (`TOPIX_WEBHOOK_SECRET`), `anajakpay_secret_key` (`ANAJAKPAY_SECRET_KEY`). Never save them in the file

---

## 7. Integration Contract Rules

| Rule | Detail |
|---|---|
| **Exact shapes** | Frontend and backend use the exact request/response shapes above |
| **No field rename** | Any rename → update this file first, then code |
| **Breaking changes** | Bump to `API-CONTRACT-v2.md` OR mark `@deprecated` with 1-phase sunset |
| **Timestamps** | Always ISO 8601 UTC |
| **Amounts** | USD = string with 2 decimals, KHR = integer |
| **Order number** | For people: support, receipts and the bank app. It can be guessed. Never expose internal `id` |
| **Public token** | Proof that a guest owns the order. Only in the answer to `POST /api/orders` |
| **Never leak** | `cost_price`, `cost_price_snapshot`, `supplier_sku`, `backup_sku`, `raw_payload`, `md5_hash`, admin notes |
| **Idempotency** | Webhook handlers MUST be idempotent |
| **Re-validation** | Server ALWAYS re-validates player lookup before order creation |
| **PIN reveal** | Only somebody with the `public_token` gets a full PIN: `delivered_pin` in `GET /api/orders/t/{public_token}`, and the deprecated `POST /api/orders/{order_number}/pin`. The admin API only shows the last 4 characters |

### 7.1 Suppliers

`.env` decides which supplier is used. The endpoints and their shapes are always the same.

| Setting | Values | Meaning |
|---|---|---|
| `MLBB_LOOKUP_DRIVER` | `mock`, `topix`, `smileone`, `nexus` | Who finds the name of an MLBB player. `nexus` always answers 503, because The Nexus has no player lookup |
| `FREE_FIRE_LOOKUP_DRIVER` | `mock`, `topix` | Who finds the name of a Free Fire player |
| `ROBLOX_LOOKUP_DRIVER` | `mock`, `topix`, `roblox` | Who checks the account of a customer who buys Robux (3.3). `topix` asks Roblox and then Topix. `roblox` only asks Roblox; use it with `ROBLOX_SUPPLIER_DRIVER=limblox`, where Limblox checks the recipient at the quote. Gift cards never use it |
| `ROBLOX_STOCK_GROUP_URL` | a link with `https://`, or empty | The Telegram or Facebook group where customers read when Robux are back in stock (2.1) |
| `INVENTORY_SYNC_ENABLED` | `true`, `false` (default) | Whether the scheduler checks the stock of the suppliers. The button in the admin panel works without it. In mock mode it invents numbers and asks nobody |
| `INVENTORY_GUARD` | `off` (default), `log`, `enforce` | Customer out-of-stock protection (7.1): `off` does nothing, `log` only writes `inventory.guard` to the log, `enforce` blocks before the QR is created and before an order is sent to a supplier |
| `INVENTORY_ALERT_COOLDOWN_MINUTES` | a number, default `60` | An open alert that is seen again sends no new Telegram message before these minutes have passed |
| `INVENTORY_STUCK_ORDER_MINUTES` | a number, default `25` | A `paid` or `processing` order that waits longer opens an `order_stuck` alert |
| `TOPIX_LOW_BALANCE_THRESHOLD`, `LIMBLOX_LOW_BALANCE_THRESHOLD`, `GAMECORE_LOW_BALANCE_THRESHOLD` | USD, default `5.00` | Below this balance the admin gets an alert (5.12). A limit that was saved in the admin panel counts instead (5.10) |
| `INVENTORY_ROUTING_ENABLED` | `true`, `false` (default) | Manual-first supplier routing (5.14). Keep `false` until the owner has confirmed 2FA in production; the API answers 403 `ROUTING_DISABLED` while it is off |
| `ROBLOX_SUPPLIER_DRIVER` | empty, `topix`, `limblox`, `mock` | Who sends Robux Send (the SKU `robux_viaid:<amount>`). Empty (the default) means the same as `SUPPLIER_DRIVER`. `mock` delivers nothing and is refused in production. Gift cards in Robux always come from Topix |
| `SUPPLIER_DRIVER` | `mock`, `topix`, `smileone`, `nexus` | Who delivers the top-ups: MLBB and Free Fire, and Robux Send when `ROBLOX_SUPPLIER_DRIVER` is empty. `topix` delivers MLBB, Free Fire and Robux. `smileone` and `nexus` only deliver MLBB, and refuse the rest. Gift cards in Robux always come from Topix |
| `SUPPLIER_MARKUP_PERCENT` | a number, default `10` | Only for `TopixPackageSeeder`: how much the first sell price is above the price of Topix |
| `ROBLOX_PIN_DRIVER` | `mock`, `stock` | Only for gift cards in USD: whether the codes in our stock are invented or real. `mock` answers 503 in production, and everywhere else while `BAKONG_DRIVER` is not `mock`, so nobody pays real money for an invented code |
| `ROBLOX_PIN_SUPPLIER` | `stock`, `fazercards` | Only for gift cards in USD. When our stock has no code: `stock` = the gift card is sold out, `fazercards` = the app buys one for the order. Our own stock is always used first |

| Supplier | Required settings | Where the protocol comes from |
|---|---|---|
| Topix | `TOPIX_API_KEY`. Defaults: `TOPIX_BASE_URL` (`https://api.topix.one`), `TOPIX_ORIGIN` (`https://piphoptopup.com.de`) and `TOPIX_PREFIX` (`TOPUKH`). `TOPIX_WEBHOOK_SECRET` for the webhook (4.3) | Their [public documentation](https://topix.one/topix-api-docs.pdf) of 29 October 2026. Prices and the balance were read with our real account on 25 December 2026. No gift card was bought yet |
| Limblox | `LIMBLOX_API_KEY`. Default: `LIMBLOX_BASE_URL` (`https://limblox.com/api/v1`). `LIMBLOX_WEBHOOK_SECRET` for the webhook. The key needs the scopes `orders.read` and `orders.write` | Their public API guide and OpenAPI document (read 27 December 2026). Not tried with a real account yet. See `Docs/integrations/limblox/03-limblox-api-specification.md` |
| GameCore | `GAMECORE_ENABLED=true` and `GAMECORE_API_KEY`. Default: `GAMECORE_BASE_URL` (`https://api.gamecore-api.tech`). `GAMECORE_WEBHOOK_SECRET` for the webhook (4.5.1) |
| FazerCards | `FAZERCARDS_API_KEY`. `FAZERCARDS_BASE_URL` has a default | Their public OpenAPI description. Not tried with a real account yet |
| The Nexus | `NEXUS_API_KEY`. `NEXUS_BASE_URL` has a default. The key needs the scopes `products.read`, `batches.read` and `batches.create`. The last one is off in a new key | Their public OpenAPI description. Not tried with a real account yet |
| Smile.one | `SMILE_ONE_BASE_URL`, `SMILE_ONE_UID`, `SMILE_ONE_EMAIL` and `SMILE_ONE_API_KEY` | **Unverified.** Smile.one publishes no documentation for resellers. The drivers follow public clients of other shops. Before real customers use them, compare them with the documents that come with the key, and try one small order |

**Before the payment**
- Production with a mock driver → 503. A supplier without one of its required settings → 503 in every environment.
- A missing setting or a rejected key also alerts the admin on Telegram, at most once per hour and supplier.
- The Nexus and FazerCards: the order is also refused when they do not offer the product, have none left, ask more than our price or do not answer. For FazerCards, our balance there must be high enough too. A sold out gift card answers 422 `PIN_OUT_OF_STOCK`, everything else 503 `DELIVERY_UNAVAILABLE`. Their lists are kept for 10 and 5 minutes.
- Smile.one: only the form of the SKU is checked.
- Limblox: see "Limblox" below.
- Topix: see "Topix" below.

**After the payment**
- An order is sent to one supplier only, also when the settings change later, and also after a refusal. `fulfillment_supplier` is empty after a refusal, but `fulfillment_request_ref` still shows who has got the order: a UUID is the key of Limblox, everything else is a reference of Topix. The reference of one supplier is never sent to the other. **There is no way to move an order to another supplier.** It goes to `manual_review`, and an admin delivers it by hand or pays the money back (5.4).
- The only exception: an Instant Transfer that Limblox has clearly refused at the first try can go to GameCore, because nobody has it. See `RobuxFallbackService` and [integrations/gamecore.md](integrations/gamecore.md), section 3.
- FazerCards and The Nexus get the same idempotency key with every try, so a retry after a timeout never buys twice. The key is the `order_number` and a part of the hash of the `public_token`, because order numbers start again in another database.
- Topix gets an order once, see "Topix" below.
- Smile.one knows no idempotency key. The order is sent once. Every answer except a clear success goes to `manual_review` as `delivery_unclear`.
- Limblox gets its own idempotency key, a UUID v4, saved in `orders.fulfillment_request_ref` before the first request. Every try sends the same key and the same body. The order is sent to Limblox only; it never falls back to Topix, so it can never be bought twice.
- While The Nexus, FazerCards or Limblox is still delivering, the app asks again for up to 20 minutes. Topix reports the result by itself (4.3).

**Limblox (Robux by three routes)**
- Limblox delivers only Robux: `robux_viaid:<amount>` by Instant Transfer, `robux_group:<amount>` by Group Payout and `robux_gamepass:<amount>` by Gamepass (`RobuxRoute`). An order never changes to another route. It delivers only when `ROBLOX_SUPPLIER_DRIVER=limblox`. It needs `ROBLOX_LOOKUP_DRIVER=roblox`: the mock lookup invents user IDs, and Topix would still decide which accounts may buy.
- **There is no way to test with the real balance for free.** A sandbox key (`lmbx_test_…`) answers with invented successful orders and saves nothing. The app refuses it in production and everywhere while `BAKONG_DRIVER` is not `mock`. A live key is refused for an order that the mock payment driver marked as paid, and while `ROBLOX_LOOKUP_DRIVER=mock`.
- Before the customer sees the QR: the balance and the remaining daily budget of the key (`GET /balance`, kept for 1 minute) must cover the sell price of the package, and `GET /instant/quote` for this user ID and amount must answer `buyable` with a price not above our sell price. `not_eligible` gives 422 `ACCOUNT_NOT_ELIGIBLE` when the age check is not done, and 422 `ACCOUNT_RECEIVE_LIMIT` when Roblox's receive limit has been reached. `unavailable` (`no_stock`, `above_maximum`, `below_minimum`, `checkout_unavailable`) and every other problem give 503 `DELIVERY_UNAVAILABLE`. A low balance alerts the admin at most once per hour. A quote is free and not held.
- The other two routes are the same with another quote: `GET /quote` for Group Payout (`not_eligible` gives 422 `GROUP_NOT_ELIGIBLE`) and `GET /gamepass/quote` for Gamepass. When the quote names another `gamepassPriceRobux` than we told the customer, nobody can pay (503 `SUPPLIER_CHECK_UNAVAILABLE`, reported in the log).
- The order is `POST /orders/smart` with one route in `allowedRoutes` (`instant`, `group` or `gamepass`, the last one with `gamepassId`), `externalId` = our `order_number`, and `maxRatePer1k` = `amount_usd` of the order divided by the Robux and multiplied by 1,000. So the app never pays more than the customer paid. `robloxUserId` is `orders.roblox_user_id`, the numeric ID saved when the order was created. An order without this ID goes to `manual_review` and is never sent.
- The status always comes from `GET /orders/{id}`, never from the answer to the purchase. `awaiting_payment` is the transfer in progress: the job asks again after 60 seconds (then 60, 60, 120, 300, 300, 300 seconds). `completed` completes the order with the short `reference` as `supplier_ref` and the real `priceUsd` as the cost of the try.
- `failed` goes to `manual_review` as `supplier_failed`; the order keeps the Limblox ID in `fulfillment_ref`, and the error says `failureReason` and `refundState`. Failures of Instant Transfer and Gamepass are refunded to our Limblox balance automatically, never to the customer. **The money of a failed Group Payout must be claimed within 30 days:** the error has the link. An admin delivers in another way or pays the customer back.
- `payout_uncertain`, `awaiting_eligibility`, `expired`, `under_paid` and unknown statuses: the job keeps asking, then the order goes to `manual_review` as `delivery_unclear`. Never place a replacement order. An admin checks the order at Limblox first.
- `409 OrderInProgress` and `429 RateLimited` make the job wait and send the same request with the same key. No answer, `5xx`: the same request again with the same key, three tries in all, then `manual_review` as `delivery_unclear`. `409 IdempotencyConflict`, `409 ResourceConflict` and every `_tag` that we do not know are always `delivery_unclear`. `408`, `425` and every other `4xx` that is not named here count as no answer, whatever their `_tag` says. A clear refusal (`400 InvalidInput`, `402 InsufficientBalance`, `404 RecipientNotFound`, `409 PriceAboveMaxRate`, `409 NoEligibleRoute`, `422 OrderRefused`, `404 OrderNotFound`, `404 ResourceNotFound`) goes to `manual_review` as `supplier_failed` on the first try; after an earlier try without an answer it stays `delivery_unclear`. `401` and `403` are such a refusal with any answer, also one that is not readable, and they also alert the admin.
- `LimbloxService::stock()` says how many Robux LimbLox can send by a route now: `GET /instant/stock`, `GET /stock` for Group Payout, and for Gamepass a quote for 10,000,000 Robux, whose answer names the largest order (`maxRobux`). This is the stock of all its customers and not reserved for us. All three were read with the real account on 30 December 2026.
- Limblox refuses every request with an `Origin` header (`403`). The shared client adds that header only for Topix.
- To test a key, one read-only line: `curl -s -H "Authorization: Bearer $LIMBLOX_API_KEY" https://limblox.com/api/v1/balance`. The same line with `/instant/stock` shows the stock.

**Topix**
- **There is no test mode: every order spends real money.** So the app refuses to order anything while `BAKONG_DRIVER=mock`, because the mock counts orders as paid that nobody has paid (503 `DELIVERY_UNAVAILABLE`). The same is true for an order that was paid in the sandbox of PayWay (4.6). To try the whole checkout without money, set `SUPPLIER_DRIVER=mock`. For a test with your own money, set `TOPIX_ALLOW_MOCK_PAYMENTS=true`, and remove it afterwards.
- Topix only accepts requests from a domain (`TOPIX_ORIGIN`) and an IP address that are entered in the Config tab of the account. Everything else gets 403, and the admin gets an alert.
- `php artisan topix:check --game=mlbb --userid=<id> --serverid=<zone>` shows our balance, what the game needs, and the name of the player. It orders nothing. The games are `mlbb`, `freefire_sg`, `robux_viaid` (`--userid` is then the username) and `roblox` (gift cards, without a player).
- An order is only created when Topix sells the product, asks no more than our price, needs no player details that we do not ask for, and our balance is high enough. A balance that is too low alerts the admin, at most once per hour. Prices are kept for 10 minutes, the balance for 1 minute.
- The reference of an order is `TOPIX_PREFIX`, the `order_number` and a part of the hash of the `public_token`. It is saved before the request and never changes. Topix accepts every reference only once: for a second try it answers 409 with the order that it already has. The app believes this only when `/track_order` shows our `reference` for that order. Otherwise the order goes to `manual_review` as `delivery_unclear`.
- **The app sends an order to Topix only once.** Nobody has confirmed that Topix recognizes every repeat. No answer, an unreadable answer, `408`, `425`, `429`, `5xx` or a crash of the worker: the order goes to `manual_review` as `delivery_unclear`, and only a webhook of Topix or an admin settles it. A refusal (`supplier_failed`) is `400`, `402` or `404` with a readable JSON answer, and `401` or `403` with any answer, also one that is not readable. `401` and `403` also alert the admin. An order that Topix has refused is not sent again either.
- Topix allows 20 requests per minute for balance, games, fields, servers, prices and order status together. Player checks and orders do not count. Above the limit, new orders can answer 503 for a moment.

**When a supplier asks us to wait**
- Topix sends the header `Retry-After` (seconds or a date), and Limblox sends `retryAfterMs` in the JSON. The app then asks this supplier nothing until the time is over, at most 5 minutes. A new order that needs such a question answers 503 `DELIVERY_UNAVAILABLE`, as it does after the 429 itself.
- Orders and the player check of Topix never wait for this: they have limits of their own, and an order that was claimed but not sent would look like one that the supplier may have.
- A delivery job that has to ask again waits at least as long as the supplier wants.

**Customer out-of-stock protection (`INVENTORY_GUARD`)**
- `off` does nothing. `log` writes `inventory.guard` to the log and lets the order through. `enforce` blocks. Start with `log` and look at the log before `enforce`.
- **Before the QR is created** (`OrderService::createOrder()`, through `SellabilityGuard::assertCanSellAtCheckout()`): only our own tables are read, no supplier is asked. The package must be active, the mapping of the delivering supplier must be `verified`, and its stock must be fresh (Topix 90 minutes, LimbLox 5 minutes). An unverified, disabled or missing mapping is never called out of stock: it answers 503 `SUPPLIER_CHECK_UNAVAILABLE`.
  - **Topix (D1):** a product in a fresh price list (`UNKNOWN`, reason `listed`) can be bought. A product missing from it (`OUT_OF_STOCK`, reason `not_listed`) answers 409 `OUT_OF_STOCK`. Old data or a failed check (`API_ERROR`) answers 503 `SUPPLIER_CHECK_UNAVAILABLE`.
  - **LimbLox (D2):** a fresh pool that cannot fill the package (empty, too little Robux, or the largest order is smaller than the package) answers 409 `OUT_OF_STOCK`. While the pool is stale or its check failed, the live quote of `SmileOneService::assertCanDeliver()` decides, as it always did at checkout: `no_stock` → 409 `OUT_OF_STOCK`, a failed or unusable quote → 503 `SUPPLIER_CHECK_UNAVAILABLE`, `buyable` → the order continues.
- **Before an order is sent to a supplier** (`FulfillmentService::fulfill()` through `SellabilityGuard::assertCanSubmit()`): the same decision, and for a stale or failed LimbLox pool one `GET /instant/quote` for this order and recipient. An order that was already sent or claimed (`fulfillment_supplier`, `fulfillment_request_ref` or `fulfillment_ref`) is never touched. A blocked paid order goes to `manual_review` with `failure_reason` `out_of_stock` or `supplier_check_unavailable`; the order and its payment stay, and no supplier order is made. An admin delivers it or pays the money back. No database transaction is open during any supplier request.
- Gift cards in USD from our own stock are checked by the PIN stock (`PIN_OUT_OF_STOCK`), not by a mapping. A supplier without stock tracking (the mock driver, Smile One, The Nexus) is not checked by the guard.
- With `INVENTORY_GUARD=enforce`, the stock checks must be fresh: keep `INVENTORY_SYNC_ENABLED=true`, or press the button in `/admin/inventory`, and verify the mappings in `/admin/suppliers`.

**SKUs**

| Supplier | Package | `primary_sku` | `backup_sku` |
|---|---|---|---|
| Topix | MLBB | `mlbb:` and the denomination exactly as Topix writes it: `mlbb:86`, `mlbb:Weekly Elite Pack` | Not used |
| Topix | Free Fire | `freefire_sg:` and the denomination: `freefire_sg:100` | Not used |
| Topix | Robux | `robux_viaid:` and the denomination: `robux_viaid:100` | Not used |
| Limblox | Robux Send | The same `robux_viaid:<amount>` from 10 to 5000 Robux, for example `robux_viaid:100`. The driver reads the amount from it | Not used |
| Topix | Roblox gift card in Robux | `RBX-PIN-` and the denomination: `RBX-PIN-1000 Robux` | Not used |
| The Nexus | MLBB | The `id` of the product. When the product has `servers`: the `id`, a colon and the name of the server | Not used |
| Smile.one | MLBB | The product id, only digits. Every region has its own ids | Not used |
| FazerCards | Roblox | Stays `RBX-PIN-10` | `category_id:card_id` of the card to buy |

- Until a package has such an SKU, nobody can order it (503 `DELIVERY_UNAVAILABLE`).
- `GET /packages` shows the `primary_sku` as `sku` to everybody. It never shows the `backup_sku`.
- Smile.one as player lookup needs a product id of Smile.one in the `primary_sku` or the `backup_sku` of one active MLBB package, also when The Nexus delivers.
- FazerCards has Roblox cards for many countries and names most of them in Robux. Choose the card that gives the customer what the name of the package promises.
- The Nexus refuses some packages under 1 USD (`below_min_line`), and only after the payment. So test every package with one order before customers see it.
- The Nexus allows 120 requests per hour and key by default. That is enough for about 20 orders per hour. Above that, new orders answer 503 and paid ones can go to `manual_review`, so ask them for a higher limit before a promotion.

**Packages for Topix:** `php artisan db:seed --class=TopixPackageSeeder` asks Topix what it sells for MLBB, Free Fire, Robux Send and Roblox gift cards, and creates a package for each product. It only works with `SUPPLIER_DRIVER=topix`.
- New packages are **active**, so customers can buy them at once. It never starts a sale of Robux that an admin has paused (5.9).
- A package that an admin has switched off stays off. Older versions created packages inactive: it switches those on that nobody has edited since.
- **It switches every package off that Topix cannot deliver**, such as the placeholders `MLBB-DIA-86` and `FF-DIA-100`. Gift cards in USD stay on sale with `ROBLOX_PIN_DRIVER=stock`.
- The cost is the price of Topix, rounded up to a cent. The sell price is the cost and `SUPPLIER_MARKUP_PERCENT`.
- `mlbb:55`, `mlbb:165`, `mlbb:275` and `mlbb:565` get the note "First top-up bonus" (`badge_note`), which customers see on the package.
- Running it again only adds new products. It does not change the prices of packages on sale, so their cost can become too low when Topix raises a price. When Topix asks more than our sell price, the package answers 503 until an admin raises the price.
- When `ROBLOX_SUPPLIER_DRIVER` is another supplier (for example `limblox`), the seeder skips `robux_viaid` and leaves existing Robux Send packages as they are. It still adds gift cards, MLBB and Free Fire packages.

These requests only read, so they cost nothing. They show the ids:
```bash
# The Nexus: also with game=mobile-legends-exclusive and game=mobile-legends-special, and page=2 while has_more is true
curl -s -H "X-Nexus-API-Key: $NEXUS_API_KEY" 'https://thenexus.store/api/reseller/v1/products?game=mobile-legends&per_page=100'
# FazerCards: first the categories, then the cards of one category
curl -s -H "X-API-Key: $FAZERCARDS_API_KEY" 'https://api.fzr.cards/api/v2/giftcards?limit=500'
curl -s -H "X-API-Key: $FAZERCARDS_API_KEY" 'https://api.fzr.cards/api/v2/giftcards/cards?category_id=<category_id>'
```

### 7.2 Telegram Messages

| Setting | Values | Meaning |
|---|---|---|
| `TELEGRAM_BOT_TOKEN`, `TELEGRAM_ADMIN_CHAT_ID` | from @BotFather, and the ID of the chat | The bot, and the chat or group of the admins. A group has a negative number |
| `SERVICE_MODE` | `mock`, `live` | `mock`: the app does not start with a real driver, `real` for `TG_DRIVER` included, and gift cards in Robux answer `DELIVERY_UNAVAILABLE`. Gift cards in USD are sold with the invented codes of the seeder. The admin panel asks for no 2FA code (5.1). Empty means `mock`, except in production |
| `TG_DRIVER` | `log`, `real` | Empty means `real` as soon as the token and the chat ID are set. Production refuses `log` |
| `TELEGRAM_ORDER_ALERTS_ENABLED` | `true` (default), `false` | A message for every paid and every delivered order. `false` stops only these two: a failed or unclear delivery is always reported |

| Message | When | What it says |
|---|---|---|
| `PAID` | The order becomes `paid` | Order, package, player, ID, zone, amount in USD and KHR, gateway, payment reference, Bakong MD5 |
| `DELIVERED` | The order becomes `completed` by the supplier | Order, package, player, supplier and its reference. Never the code of a gift card |
| `FAILED` | The delivery failed | What to do now, then the order, the amount, the supplier that has got the order and its reference, `status`, `failure_reason` and the error |
| `DELIVERY UNCLEAR` | `failure_reason` becomes `delivery_unclear` | The same. Look at the supplier before you deliver by hand or pay the money back |

- `Payment ref` is the transaction hash of Bakong. AnajakPay and PayWay do not tell this hash, so it is `orders.payment_ref` there. `Bakong MD5` finds the payment at Bakong (`check_transaction_by_md5`). For ABA Pay nobody has confirmed that, so look for `Payment ref` at PayWay.
- Normally every message is sent once. After a crash or a lost cache, one can arrive twice. When a job has used all its tries, the message is not sent at all, see `php artisan queue:failed`. When the supplier reports another result later, that result gets its own message.
- Late, wrong and repeated payments have their own alerts and send no `PAID`.
- After a change of a setting, run `php artisan queue:restart`, because the worker reads the settings only when it starts.

---

## 8. End-to-End Sequence (Phase 1 reference)

```mermaid
sequenceDiagram
    participant F as Frontend
    participant B as Backend
    participant G as MLBB API
    participant Bak as Bakong
    participant Q as Queue
    participant S as Supplier

    F->>B: POST /api/mlbb/lookup {user_id, zone_id}
    B->>G: lookup player
    G-->>B: { ign: "ProGamerKH" }
    B-->>F: { valid: true, ign }

    F->>B: GET /api/packages?game=mlbb
    B-->>F: packages[]

    F->>B: POST /api/orders {package_id, player_id, zone_id}
    B->>B: re-validate player
    B->>Bak: generate dynamic KHQR
    Bak-->>B: { qr_string, expires_at }
    B->>S: can this package be delivered?
    B-->>F: { public_token, order_number, qr_string, expires_at }

    Note over F: user scans QR & pays

    loop every 10 seconds, until paid or clearly not paid after expiry
        B->>Bak: POST /v1/check_transaction_by_md5 (md5 of QR string)
        Bak-->>B: payment, or not found
    end
    B->>B: PaymentConfirmationService: lock + idempotency
    B->>B: order → paid
    B->>Q: dispatch FulfillOrderJob

    Q->>S: fulfill(order)
    S-->>Q: { success, supplier_ref }
    Q->>B: order → completed

    F->>B: GET /api/orders/t/{public_token} (poll)
    B-->>F: { status: completed }
    F-->>F: show success screen
```

---

## 9. End-to-End Sequence (Phase 3 — Roblox Gift Card)

```mermaid
sequenceDiagram
    participant F as Frontend
    participant B as Backend
    participant Bak as Bakong
    participant Q as Queue
    participant T as Topix
    participant DB as MySQL

    F-->>F: username + "I am 16 or older"
    F->>B: POST /api/orders {game: roblox, package_id, player_id, age_verified: true}
    alt Card in Robux
        B->>T: is the card on sale, and is our balance high enough?
    else Card in USD
        B->>DB: is a code of this value available?
    end
    B->>Bak: generate KHQR
    B-->>F: { public_token, order_number, payment }

    Note over F: user scans QR & pays

    B->>Bak: poll every 10 seconds
    Bak-->>B: payment found
    B->>Q: dispatch FulfillOrderJob

    alt Card in Robux
        Q->>T: buy the card, then ask for its code (/track_order)
        Note over B,T: no code yet: ask again every 10 seconds, or after the webhook
        T-->>B: { order_status: successful, voucher }
        B->>DB: save the code for this order, set it to reserved
    else Card in USD
        Q->>DB: lock the order, lock one available code, set it to reserved
    end
    B->>DB: order → completed and code → used, in one transaction

    F->>B: GET /api/orders/t/{public_token} (poll)
    B-->>F: { status: completed, delivered_pin }
    F-->>F: show the code, the copy button and the link to roblox.com/redeem
```

---

## 10. Version History

| Version | Date | Phase | Changes |
|---|---|---|---|
| v1.0 | Phase 1 kickoff | 1 | Initial contract: MLBB endpoints + Bakong webhook + admin |
| v1.0.1 | 2026-12-22 | 1 | Admin API: Sanctum Bearer token instead of a session, logout, package list, `amount_khr` in orders, 422 for a status change that is not allowed, rules of the daily report |
| v1.0.2 | 2026-12-22 | 1 | No change to the API. Names the error codes that Phase 1 never sends and the errors without `error.code`. The launch blockers moved to `PRD-Phase1-MLBB.md` |
| v1.1 | 2026-12-22 | 2 | Add Free Fire lookup + game-aware order validation: orders with `game: "freefire"` need no `zone_id`. No change for MLBB |
| v1.1.1 | 2026-12-23 | 2 | Add `public_token` to the answer of `POST /api/orders` and `GET /api/orders/t/{public_token}`. `GET /api/orders/{order_number}` still works, but is deprecated |
| v1.1.2 | 2026-12-23 | 2 | Days are days in Cambodia instead of UTC days: order numbers, the order filter and the daily report. The shapes do not change |
| v1.1.3 | 2026-12-23 | 2 | Orders with a wrong payment are flagged: `payment_mismatch_flag` and `payment_mismatch_notes` in the admin API, and `PATCH /admin/orders/{id}/payment-mismatch` |
| v1.1.4 | 2026-12-23 | 2 | Own rate limits for new orders, lookups and the order status. Add `GET /healthz` |
| v1.2 | 2026-12-23 | 3 | Add Roblox gift cards: `age_verified` in orders, `POST /api/orders/{order_number}/pin` with the `public_token`, `GET` and `POST /admin/roblox/pins`, delivery details in the admin order. Replaces the older plan with `pin_stocks`, `delivery_method` and a PIN in the order status |
| v1.2.1 | 2026-12-24 | 3 | Real suppliers (7.1). No new field and no new error code. `DELIVERY_UNAVAILABLE` can now answer an order of every game. New `failure_reason` `delivery_unclear`. `fulfillment_supplier` and `fulfillment_ref` are set as soon as a real supplier may have the order. `region` in the MLBB lookup can be `null` |
| v1.3 | 2026-12-24 | 3 | Topix as supplier and player lookup for MLBB, Free Fire and Robux (7.1), and `POST /api/webhooks/topix` (4.3). New fields: `delivery_types` in the games, `delivery_type` in every order, `fulfillment_request_ref` in the admin order. A Roblox package can now be `api_direct` (Robux), so look at `delivery_type` and not at the game. `delivery_time` depends on the package. A paid order can become `failed` with `supplier_failed` |
| v1.4 | 2026-12-24 | 3 | Robux Send. Add `POST /api/roblox/lookup` (3.3). It replaces the older plan with `eligible_16plus` and `account_type`, because Roblox does not publish these. Add `robux_send` in the games (2.1), and `PATCH /admin/roblox/robux` with `robux_paused` (5.9). New error code `ACCOUNT_BANNED`, and `ACCOUNT_NOT_ELIGIBLE` is now in use. In an order for Robux, `player_id` is the current username of the account and `player_name` its display name |
| v1.4.1 | 2026-12-25 | 3 | No new field. `robux_paused: false` (5.9) also switches the Robux packages on when all of them are inactive. `TopixPackageSeeder` creates Robux packages active (7.1) |
| v1.5 | 2026-12-25 | 3 | Gift cards in Robux from Topix (`RBX-PIN-1000 Robux`, 7.1). The order status by `public_token` has the code in `delivered_pin` (2.4). `POST /api/orders/{order_number}/pin` is deprecated, but still works. `value_usd` of a PIN can be `null`. New field `primary_sku` in the admin order (5.3). Topix is asked about open orders every 10 seconds instead of after 3 minutes (4.3). `TopixPackageSeeder` puts all products of Topix on sale and switches off what Topix cannot deliver. `age_verified` stands for an age of 18 for Robux Send, and still for 16 for a gift card (2.3). Reading an open order by its `public_token` also asks Bakong about it (2.4). A payment that was made in time is delivered even when it is found after `expires_at`, for example after an outage of Bakong (4.2) |
| v1.6 | 2026-12-26 | 3 | Payments with AnajakPay (`BAKONG_DRIVER=anajakpay`, 4.4), and `POST /api/webhooks/anajakpay`. No new field: `payment.method`, `payment_method` and `gateway` can now be `anajakpay`, and `expires_at` can be only 3 minutes away. An order stays with the gateway that made its QR (4.2). The `note` of an expired order no longer names 30 minutes. The frontend asks every 2.5 seconds (2.4) |
| v1.6.1 | 2026-12-26 | 3 | No new field. Telegram messages about paid, delivered and failed orders (7.2), with the setting `TELEGRAM_ORDER_ALERTS_ENABLED` |
| v1.7 | 2026-12-27 | 3 | Limblox as the supplier of Robux Send (`ROBLOX_SUPPLIER_DRIVER`, 7.1), with `POST /api/webhooks/limblox` (4.5). New error code `ACCOUNT_RECEIVE_LIMIT` (422). `delivery_time` of Robux Send is `5-60 seconds` when Limblox delivers it. New settings `LIMBLOX_BASE_URL`, `LIMBLOX_API_KEY`, `LIMBLOX_WEBHOOK_SECRET` |
| v1.8 | 2026-12-28 | 3 | Remove `POST /webhook/bakong` with `BAKONG_WEBHOOK_SECRET` (4.1), and the deprecated `GET /api/orders/{order_number}` (2.4). Payments of Bakong are found by polling, and guests read an order by its `public_token` |
| v1.8.1 | 2026-12-28 | 3 | No new field. `note` is required to settle an order with `delivery_unclear` (5.4). An order is sent to Topix only once (7.1). The Limblox webhook also finds an order by its `externalId`, and answers 500 when the order cannot be read (4.5). A webhook gets a 2xx only when its alert is in the queue (4.3, 4.5). An order never moves to another supplier (7.1) |
| v1.9 | 2026-12-28 | 3 | Suppliers and mappings in the admin API (5.10), with the error codes `MAPPING_NOT_FOUND` and `MAPPING_OUTDATED`. The app respects `Retry-After` and `retryAfterMs` of the suppliers (7.1). Nothing changes for customers |
| v1.10 | 2026-12-28 | 3 | Stock Monitoring and History in the admin API (5.11), with the error codes `SUPPLIER_NOT_FOUND` and `SYNC_IN_PROGRESS`, and the setting `INVENTORY_SYNC_ENABLED`. Nothing changes for customers |
| v1.11 | 2026-12-28 | 3 | Customer out-of-stock protection (`INVENTORY_GUARD`, 7.1). New error codes `OUT_OF_STOCK` (409) and `SUPPLIER_CHECK_UNAVAILABLE` (503), and `failure_reason` `supplier_check_unavailable`. A Limblox quote with `no_stock` answers 409 `OUT_OF_STOCK`; a failed quote or price list answers 503 `SUPPLIER_CHECK_UNAVAILABLE` instead of `DELIVERY_UNAVAILABLE` |
| v1.12 | 2026-12-28 | 3 | Durable alerts for stock, supplier health, stock checks, stuck orders and Telegram delivery, in the admin API (5.12), with the error codes `ALERT_NOT_FOUND` (404) and `ALERT_STATE_INVALID` (409), and the settings `INVENTORY_ALERT_COOLDOWN_MINUTES` and `INVENTORY_STUCK_ORDER_MINUTES`. Nothing changes for customers |
| v1.13 | 2026-12-28 | 3 | Action Center for the admin panel (5.13): one feed of active alerts and actionable orders, with internal notes and a timeline, with the error codes `ISSUE_NOT_FOUND` (404) and `ISSUE_STATE_INVALID` (409). Nothing changes for customers |
| v1.14 | 2026-12-29 | 3 | Manual-first supplier routing (5.14): owner-only, 2FA-gated `GET /admin/orders/{id}/routing-candidates` and `POST /admin/orders/{id}/routing-decisions`, with the error codes `ROUTING_DISABLED`, `ROUTING_OWNER_ONLY`, `ROUTING_2FA_REQUIRED`, `ORDER_NOT_ROUTABLE`, `ROUTING_DECISION_EXISTS`, `ROUTING_CANDIDATE_INVALID`, `ROUTING_CONSENT_REQUIRED` and `ROUTING_REVALIDATION_FAILED`. Optional `two_factor_code` on `POST /admin/login`. New setting `INVENTORY_ROUTING_ENABLED` (default `false`). Nothing changes for customers |
| v1.15 | 2026-12-29 | 3 | Optional accounts of customers with a session cookie: `/api/auth/register`, `login`, `me` and `logout` (2.8) and `GET /api/my/orders` (2.9). `POST /api/orders` accepts an `Idempotency-Key` and saves the logged-in customer (2.3). A page of the shop must send a CSRF token with `POST /api/orders`, also for a guest. New error codes `IDEMPOTENCY_KEY_REUSED` (409) and `CSRF_TOKEN_MISMATCH` (419), and the settings `SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS` |
| v1.16 | 2026-12-29 | 3 | Trusted devices for admins with 2FA (5.1): optional `remember_device` on `POST /admin/login`, the cookie `topupkh_trusted_device`, and `GET /admin/login`. Mock mode asks for no 2FA code (5.1, 5.14). Nothing changes for customers |
| v1.17 | 2026-12-29 | 3 | The customer chooses how to pay: `payment_method` (`aba_khqr` or `bakong_khqr`) in `POST /api/orders` (2.3), and `payment_methods` in `GET /api/packages` (2.2). `payment.method`, `payment_method` and `gateway` can now be `aba_khqr`. Settings `ANAJAKPAY_ABA_*` (4.4). The webhook of AnajakPay always answers 200 `{ "received": true }` after a right hash, and we send at most 50 requests a minute there. A request without the new field works as before |
| v1.18 | 2026-12-30 | 3 | ABA Pay goes directly to ABA PayWay instead of AnajakPay (4.6). New field `payment.deeplink_url` in `POST /api/orders` and the order status (2.3, 2.4), `null` when there is no link. New `POST /api/webhooks/payway`, without a signature. Settings `ABA_DRIVER` and `PAYWAY_*` replace `ANAJAKPAY_ABA_*`. Orders that were paid in the sandbox of PayWay never reach a real supplier or our PIN stock. An open ABA Pay order from before this version has a QR of AnajakPay and is not found at PayWay |
| v1.19 | 2026-12-30 | 3 | A payment of AnajakPay or PayWay that is found more than 15 minutes after `expires_at` goes to `manual_review` as `late_payment` and is not delivered automatically (4.2). `POST /api/webhooks/payway` answers 503 while ABA Pay is off (4.6). For a shop on another subdomain than the API: the setting `SESSION_DOMAIN`, and pages may read the headers `Date` and `Retry-After` (2.8) |
| v1.20 | 2026-12-31 | 3 | `max_order_robux` in `GET /api/stock/roblox` (2.7), and `pool.group_payout_robux` in `GET /admin/inventory/summary`. The shop asks for the stock every 2 minutes and the admin panel every minute. An empty Instant pool closes the Robux form before the customer enters a name |
| v1.21 | 2026-12-31 | 3 | Robux by Group Payout and Gamepass next to Instant Transfer: SKUs `robux_group:` and `robux_gamepass:`, `robux_send.routes` (2.1), `gamepass_price_robux` (2.2), `gamepass_id`, `robux_route` and `gamepass` (2.3), `POST /api/roblox/groups` (3.4), `routes` in `GET /api/stock/roblox` (2.7), and six error codes. Admin: routes with prices (5.9), `pools` instead of `pool.group_payout_robux` (5.11), balances of the suppliers with alerts (5.10, 5.12). Migration `2026_12_31_100000` |
| v1.22 | 2026-12-31 | 3 | GameCore sells Roblox gift cards and sends Robux by username while Limblox cannot (7.1, `integrations/gamecore.md`). New `also_available` in `GET /api/stock/roblox` (2.7), `takes_minutes: true` in an order of Instant Transfer that GameCore delivers (2.3, 2.4), `POST /api/webhooks/gamecore` (4.5.1), `/admin/roblox/gamecore` (5.9), and `is_counted` and `balance_usd` of a supplier (5.10). Lists that filter by `supplier` also take `gamecore` |

---

*Maintainer: [your name]*
*Related docs: `PRD.md`, `ARCHITECTURE.md`, `CONVENTIONS.md`*
```

---

## ✅ អ្វីដែលបានបន្ថែមក្នុងកំណែពេញលេញនេះ

| ផ្នែក | មាតិកា |
|---|---|
| **Section 2.1** | `GET /api/games` — endpoint ថ្មីសម្រាប់ list games |
| **Section 2.3** | Request body សម្រាប់ **Phase 2 + Phase 3** ទាំងអស់ |
| **Section 2.4** | Response សម្រាប់ **completed / manual_review / failed** |
| **Section 2.6** | អាន PIN របស់ Roblox ដោយប្រើ `public_token` (ចាស់៖ ឥឡូវ Section 2.4 មានលេខកូដរួចហើយ) |
| **Section 3** | Lookup endpoints ទាំង **៣ games** (MLBB + FF + Roblox) |
| **Section 3.3** | Roblox lookup សម្រាប់ Robux៖ ឈ្មោះ រូបភាព និងអាយុគណនី |
| **Section 4.3** | Webhook របស់ Topix និងការពិនិត្យការបញ្ជាទិញដោយស្វ័យប្រវត្តិ |
| **Section 4.4** | AnajakPay៖ បង្កើត KHQR ពិនិត្យការបង់ប្រាក់ និង webhook |
| **Section 4.6** | ABA PayWay (ABA Pay)៖ បង្កើតការបង់ប្រាក់ ពិនិត្យការបង់ប្រាក់ webhook និងច្បាប់របស់ sandbox |
| **Section 5** | Admin endpoints ទាំងអស់ (login, orders, packages, reports, PIN stock) |
| **Section 5.8** | PIN stock management (list, add) សម្រាប់ Phase 3 |
| **Section 5.9** | ផ្អាកលក់ Robux ឬបើកលក់វិញ |
| **Section 5.10** | អ្នកផ្គត់ផ្គង់ និងទំនិញដែលត្រូវនឹងកញ្ចប់នីមួយៗ |
| **Section 5.11** | ពិនិត្យស្តុក ប្រវត្តិស្តុក និងការពិនិត្យដោយដៃ |
| **Section 5.12** | ការជូនដំណឹងដែលរក្សាទុក ការផ្ញើតាម Telegram និងការទទួលស្គាល់ ឬដោះស្រាយ |
| **Section 5.13** | មជ្ឈមណ្ឌលសកម្មភាព (Action Center)៖ បញ្ហាទាំងអស់ក្នុងកន្លែងតែមួយ កំណត់ចំណាំ និងប្រវត្តិ |
| **Section 6** | Postman collection structure ពេញលេញ (all phases + errors) |
| **Section 7.1** | អ្នកផ្គត់ផ្គង់ (Topix, FazerCards, The Nexus, Smile.one)៖ ការកំណត់ក្នុង `.env` និង SKU |
| **Section 8–9** | Sequence diagrams សម្រាប់ Phase 1 និង Phase 3 |
| **Section 10** | Version history |

---

## 📌 ចំណាំសំខាន់

1. **Phase 1 only** → Agent អាន Sections 1, 2, 3.1, 4, 5.1–5.7 តែប៉ុណ្ណោះ
2. **Phase 2** → បន្ថែម 3.2 និង Free Fire request body ក្នុង 2.3
3. **Phase 3** → បន្ថែម 2.6, 3.3, 5.8, 5.9 និង age_verified
4. **Errors** → ប្រើ `error.code` enum តែប៉ុណ្ណោះ (កុំបង្កើតថ្មីដោយគ្មានការកែ file នេះ)

តើអ្នកចង់ឱ្យខ្ញុំសរសេរ **`ROADMAP.md`** (week-by-week schedule) ឬ **`.gitignore`** ពេញលេញបន្ថែមទេ?