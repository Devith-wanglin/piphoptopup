# 04 Roblox fulfillment architecture: the proposal

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

## Summary

The label of each point is in the section that explains it.

- **Nothing new is built around the order engine.** A Limblox order goes through the same steps as a Topix order: the same job, the same claim, the same three statuses, the same Telegram messages (sections 2 and 3).
- **One new setting decides:** `ROBLOX_SUPPLIER_DRIVER`. It is empty by default, and then everything stays as it is today (section 4).
- **Two new classes:** `LimbloxService` makes the HTTP calls. `LimbloxSupplierDriver` turns an order into a request and an answer into a result (section 5).
- **One new column:** `orders.roblox_user_id`. Limblox needs the numeric Roblox user ID, and an order stores only the username (section 7).
- **Before the payment,** two checks protect the customer and the shop: the balance at Limblox and a quote for this recipient (section 8).
- **The status comes only from `GET /orders/{id}`.** A webhook, when it comes, is only a hint (sections 10 and 12).
- **Gift cards and the other games do not change.** `mlbb` and `freefire` stay on Topix (section 4).

Everything about the repository in this document has the label `Verified from repository`. Everything about Limblox has the label `Verified from official Limblox documentation`, and [03](03-limblox-api-specification.md) has the evidence. The design itself is a proposal. How the code works today is in [01](01-current-roblox-topix-analysis.md).

## 1. What the owner's specification asks for

Section 7 of the owner's specification asks to reuse the existing provider abstraction if it is suitable. It is suitable. The repository already has all the parts that the specification lists:

| Responsibility in the specification (section 7) | What exists today | Changed by this design |
|---|---|---|
| Existing payment service: source of truth for the payment | `PaymentConfirmationService`, `PaymentPollingService`, the webhook controllers | Not at all |
| Roblox fulfillment service: coordinates the delivery | `FulfillmentService` and `FulfillOrderJob` | One line: the fallback name of the supplier comes from the dispatcher. And two optional arguments for a late result (second pull request) |
| Limblox API client: HTTP, authentication, parsing | `SupplierClient` (every request) and new: `LimbloxService` | Additions to the client, no change for Topix |
| Roblox provider mapping: order to request, status to status | new: `LimbloxSupplierDriver` | New |
| Webhook handler: verifies and processes events | new: `LimbloxWebhookSignature`, `LimbloxOrderService`, request and controller | New, second pull request |
| Queue jobs: provider requests and safe status checks | `FulfillOrderJob` | Not at all |

So no second order engine, no second status system and no second queue are needed. The existing diamond path stays separate: `MlbbService` and `FreeFireService` and their drivers are not touched.

## 2. The parts and how an order flows

```mermaid
flowchart TD
    C[Customer in the React shop] -->|POST /api/orders| OS[OrderService]
    OS -->|1. looks up the username| RL[RobloxService with RobloxLookupDriver]
    OS -->|2. assertCanDeliver package + user ID| D[SmileOneService: dispatcher]
    D -->|roblox on Topix| TD[TopixSupplierDriver]
    D -->|roblox on Limblox| LD[LimbloxSupplierDriver]
    LD -->|GET /balance, GET /instant/quote| LS[LimbloxService]
    OS -->|3. saves the order with roblox_user_id| DB[(MySQL)]
    OS -->|QR| C
    C -->|pays| PG[AnajakPay KHQR]
    PG -->|webhook or polling| PS[PaymentConfirmationService]
    PS -->|paid| DB
    PS -->|dispatches| J[FulfillOrderJob]
    J -->|fulfill| FS[FulfillmentService]
    FS -->|claim, then deliver| D
    TD -->|Topix API| T[Topix]
    LD -->|POST /orders/smart with Idempotency-Key| LS
    LS -->|SupplierClient| L[Limblox API]
    J -->|asks again after 60 s and more| FS
    LD -->|GET /orders/{id}| LS
    FS -->|completed or manual_review| DB
    FS -->|Telegram| TG[Admin chat]
```

An order goes through these steps:

1. **Order.** The customer types a Roblox username. `RobloxService` looks it up and gets the numeric user ID (`backend/app/Services/Games/RobloxService.php:45-57`). The order is saved with this ID (section 6).
2. **Check before the payment.** `OrderService` calls `assertCanDeliver()` (`backend/app/Services/Orders/OrderService.php:96-98`). The dispatcher gives the call to the driver of the Robux packages (section 4). For Limblox, the driver checks the balance and asks for a quote (section 7). Only then does the customer get the QR.
3. **Payment.** Not changed. The customer pays by KHQR. The payment is confirmed by webhook or polling, as today.
4. **Delivery.** `PaymentConfirmationService` dispatches `FulfillOrderJob` after the payment. The job calls `FulfillmentService::fulfill()`, which calls `SmileOneService::fulfill()` (`backend/app/Services/Orders/FulfillmentService.php:249-256`). The dispatcher gives the order to the same driver as in step 2.
5. **Result.** The driver reports the result through the three exceptions that the job already knows (section 3). The order becomes `completed` or `manual_review`, and Telegram gets the same message as today.

## 3. The engine stays as it is

`FulfillOrderJob` and `FulfillmentService` do not change their rules. `Verified from repository`

| Rule | Where | Meaning for a Limblox order |
|---|---|---|
| A supplier gets the order only once | `SupplierClient::claim()` (`backend/app/Services/Supplier/SupplierClient.php:144-158`) | Before the first request, `fulfillment_supplier` is `limblox` and `fulfillment_request_ref` is the idempotency key |
| Three exceptions at most | `FulfillOrderJob` (`backend/app/Jobs/FulfillOrderJob.php:25`) | Three answers without a result lead to `manual_review` |
| Seven waits at most | `FulfillOrderJob` (`backend/app/Jobs/FulfillOrderJob.php:23`) | The job asks again after 60, 60, 60, 120, 300, 300 and 300 seconds |
| A wait is a try too | `FulfillOrderJob` (`backend/app/Jobs/FulfillOrderJob.php:30`) | Ten tries in total |
| An order with a supplier is unclear | `FulfillmentService::failureReason()` (`backend/app/Services/Orders/FulfillmentService.php:217-224`) | As long as `fulfillment_supplier` is set, a failure has the reason `delivery_unclear` |
| The claim stops a second delivery | `SmileOneService::fulfill()` (`backend/app/Services/Supplier/SmileOneService.php:67-70`) | An order that went to one supplier is never sent to another |
| Backoff after an exception | `FulfillOrderJob` (`backend/app/Jobs/FulfillOrderJob.php:37`) | 10 and 30 seconds, then the third try |

The driver talks to the job with three kinds of exception:

| Exception | Meaning | What the job does |
|---|---|---|
| `DeliveryPendingException` | The supplier has the order or may have it. No result yet | Waits, then asks again. No exception is counted |
| `PermanentSupplierException` | Trying again cannot help | Fails at once. The order goes to `manual_review` |
| Any other exception | Unknown | Counts as one of the three exceptions |

The Limblox driver uses only these three, like `TopixSupplierDriver`. [05](05-payment-to-fulfillment-workflow.md) has the exact rule for each answer of Limblox.

## 4. The switch: one setting for Roblox only

**Proposal.** A new environment key `ROBLOX_SUPPLIER_DRIVER`, read into `services.roblox.supplier_driver`.

| Value | Meaning |
|---|---|
| Empty (the default) | The same supplier as `SUPPLIER_DRIVER`, which is `topix` in production today. So merging the code changes nothing |
| `topix` | Robux Send goes to Topix, whatever `SUPPLIER_DRIVER` says |
| `limblox` | Robux Send goes to Limblox |
| `mock` | The mock driver, for development and tests |

`SUPPLIER_DRIVER` keeps deciding for `mlbb` and `freefire`. Only the dispatcher reads the new key.

**How the dispatcher decides.** Proposal: one small private method in `SmileOneService` that returns the supplier name for a package. It returns the Roblox setting for a package with the SKU `robux_viaid:<amount>`, and the global setting for everything else.

- `driverFor()` (`backend/app/Services/Supplier/SmileOneService.php:86-105`) and `fulfill()` (`backend/app/Services/Supplier/SmileOneService.php:62-81`) both use this method.
- Both must use it. The name in `fulfill()` (line 65) is compared with `fulfillment_supplier` of the order (lines 67–70). If only `driverFor()` knew the new key, the second try of every Limblox order would be refused as an order of another supplier. `Verified from repository`
- The fallback lives in `SmileOneService` and not in `config/services.php`. The tests set the global supplier at run time (`backend/tests/Support/FakesTopix.php:33-34`). `Verified from repository`
- The method accepts a package without a game. `backend/tests/Feature/Services/SmileOneServiceTest.php:55-60` builds such a package. `Verified from repository`
- `SmileOneService::GAMES` (`backend/app/Services/Supplier/SmileOneService.php:37-41`) gets `limblox` with only the game `roblox`. So a wrong global `SUPPLIER_DRIVER=limblox` refuses the other games before the payment, and never sends them to Limblox. `Verified from repository`

**Why a second key, and not `SUPPLIER_DRIVER=limblox`.** The owner wants Robux on Limblox and the other games on Topix. One global key cannot say that. The pause of Robux already exists (`backend/routes/api.php:55`), so the change of the supplier needs no new page. `Verified from repository`

## 5. The new classes

All three are new. Each has one responsibility.

| Class | Responsibility | Like |
|---|---|---|
| new: `backend/app/Services/Suppliers/LimbloxService.php` | The HTTP calls and their answers: `GET /balance`, `GET /instant/quote`, `POST /orders/smart`, `GET /orders/{id}`. It knows the paths, the scopes and the shapes of the answers. It makes no decision about an order | `TopixService` |
| new: `backend/app/Services/Suppliers/LimbloxSupplierDriver.php` | Implements `SupplierInterface`. Turns an order into a request and an answer into a result: the claim, the idempotency key, the price ceiling, the mapping of the statuses, the three exceptions | `TopixSupplierDriver` |
| new: `backend/app/Interfaces/RecipientCheckInterface.php` | The check of one recipient before the payment (section 8) | `PinSupplierInterface` (a small interface for one job) |

The owner's names are `LimbloxDriver` and `TopixDriver`. The repository names such classes `TopixSupplierDriver`. The documents use the names of the repository.

`LimbloxSupplierDriver` has the two methods of `SupplierInterface` (`backend/app/Interfaces/SupplierInterface.php:21, 36`):

- `assertCanDeliver(Package)`. Throws when this package cannot be delivered right now.
- `fulfill(Order)`. Delivers the order or throws one of the three exceptions.

Its `fulfill()` has one rule from the interface: a real driver must call `SupplierClient::claim()` before the request (`backend/app/Interfaces/SupplierInterface.php:24-28`). It does, in its own request method, like `TopixSupplierDriver::submit()` (`backend/app/Services/Suppliers/TopixSupplierDriver.php:79-109`).

## 6. Additions to the client `SupplierClient`

Every request to a supplier goes through `SupplierClient` (`backend/app/Services/Supplier/SupplierClient.php:21-24`). The design adds to it and changes nothing for Topix. `Verified from repository`

| Addition | Why |
|---|---|
| The required setting `LIMBLOX_API_KEY` in `REQUIRED_SETTINGS` (line 34) | Then `assertConfigured()` refuses a missing key before the payment (lines 86–103) |
| The header `Authorization: Bearer <key>` for Limblox | Limblox wants the word `Bearer` before the key. `KEY_HEADERS` (line 49) send a raw key |
| An optional argument for extra headers in `post()` (lines 125–133) | The driver sends `Idempotency-Key` |

What does not change:

- The `Origin` header is added for Topix only (lines 273–276). Limblox refuses a request with an `Origin` header with `403 Forbidden`. `Verified from official Limblox documentation` So this must stay as it is.
- `SupplierClient::order()` (lines 178–217) is not used for Limblox. It sends our own key format in `Idempotency-Key` (line 191), and Limblox demands a UUID v4. It also removes the claim after every 4xx (lines 195–199), and that would be wrong for `409 OrderInProgress`, `409 IdempotencyConflict` and `429`. And it turns every other exception into a permanent one (lines 212–216), so the job could not wait. `Verified from repository`
- The driver reads `_tag` and `reason` of an error itself. It passes the statuses that it reads to `post()` in the existing `$accept` argument (line 129). `SupplierClient::errorText()` (lines 244–252) only knows `code`, `error` and `message`. `Verified from repository`

## 7. Identity: the numeric Roblox user ID

Limblox takes only the numeric Roblox user ID, never the username. `Verified from official Limblox documentation` ([03](03-limblox-api-specification.md), section 15)

The repository already has the number:

- `RobloxProfileService` asks Roblox and gets `id` (`backend/app/Services/Games/RobloxProfileService.php:100-108`).
- `RobloxLookupDriver` gives it back as `user_id` (`backend/app/Services/Games/Lookup/RobloxLookupDriver.php:30`).
- `OrderService::verifyPlayer()` runs the lookup again for the order, because a client could send any ID (`backend/app/Services/Orders/OrderService.php:214-225`). It keeps `username` as `player_id` and drops the number.

`Verified from repository`

**Proposal.** One new nullable column `orders.roblox_user_id`, an unsigned big integer.

- `OrderService` gives the number to the supplier check (line 97) and saves it with the order (line 224).
- The number is saved when the order is created and is not looked up again after the payment. The customer paid for this account.
- `zone_id` is not used for it. `zone_id` is for games with a server.
- An order without the number is never sent to Limblox. It goes to `manual_review`. So no real Robux can go to a stranger.
- The lookup driver for Roblox is `roblox` when Roblox runs on Limblox, not `topix`. With `topix`, Topix would still decide which accounts may buy, and a problem at Topix would stop the sale. `Verified from repository` ([01](01-current-roblox-topix-analysis.md), section 6)

The column, its migration and the reasons are in [06](06-database-impact-analysis.md).

## 8. Checks before the payment

Before the customer sees the QR, `OrderService` calls `assertCanDeliver()` (`backend/app/Services/Orders/OrderService.php:96-98`). For Limblox, this runs five checks. `Verified from repository` for the lines, `Verified from official Limblox documentation` for the calls.

| Check | How | If it fails |
|---|---|---|
| 1. Settings present | `SupplierClient::assertConfigured()` (`backend/app/Services/Supplier/SupplierClient.php:86-103`) | 503. The admin gets the existing alert `SupplierAccessDenied` |
| 2. Guards | Section 9 | 503 |
| 3. Balance and daily budget | `GET /balance`, kept for one minute. The sell price of the package, which is the most that an order can cost, must be at most both `balanceUsd` and `dailyRemainingUsd` | 503. The admin gets the existing alert `LowSupplierBalance`, at most once per hour |
| 4. The recipient can get this amount | `GET /instant/quote` for this user ID and this amount | Section 8.1 |
| 5. The price is not above our sell price | `priceUsd` of the quote against `sell_price` of the package | 503 |

`TopixSupplierDriver::assertCanDeliver()` checks the price and the balance in the same way today (`backend/app/Services/Suppliers/TopixSupplierDriver.php:50-58`). It has no check for the recipient, because Topix takes the username. `Verified from repository`

### 8.1 The recipient check

`SupplierInterface::assertCanDeliver()` takes a package and no player (`backend/app/Interfaces/SupplierInterface.php:21`). So that `TopixSupplierDriver` and the interface stay untouched:

- the Limblox driver implements a second small interface, new: `backend/app/Interfaces/RecipientCheckInterface.php`;
- `SmileOneService::assertCanDeliver()` gets an optional second argument with the Roblox user ID, and it calls the check only when the driver has the interface.

One trap. `SmileOneService::assertCanDeliver()` turns every exception into 503 `DELIVERY_UNAVAILABLE` (`backend/app/Services/Supplier/SmileOneService.php:48-57`). `AccountNotEligibleException` must pass through it, so that the customer reads 422 `ACCOUNT_NOT_ELIGIBLE`. The page already has a Khmer text for this code that names the age check (`frontend/src/locales/km.js:245`). `Verified from repository`

| Answer of `GET /instant/quote` | What the customer gets |
|---|---|
| `buyable`, and the price is not above our sell price | The QR |
| `buyable`, and the price is above our sell price | 503 `DELIVERY_UNAVAILABLE` |
| `not_eligible`, `age_check_required` | 422 `ACCOUNT_NOT_ELIGIBLE` |
| `not_eligible`, `receive_limit_exceeded` | 422 `ACCOUNT_NOT_ELIGIBLE`. The third pull request adds a Khmer text about the receive limit |
| `unavailable`, any reason | 503 `DELIVERY_UNAVAILABLE` |
| Any other answer, or no answer | 503 `DELIVERY_UNAVAILABLE` |

A quote is free but not held. Stock and price can change between the quote and the payment. `Verified from official Limblox documentation` The order itself is protected by the price ceiling (section 10.1).

## 9. Guards

Four guards stop the shop from sending real Robux for a payment that nobody made, or with a key that lies.

| Guard | Rule | Like |
|---|---|---|
| a. Sandbox key | A key that starts with `lmbx_test_` answers with invented successful orders. The driver refuses it in production, and everywhere while real payments are active | `SmileOneService` refuses the mock driver in production (`backend/app/Services/Supplier/SmileOneService.php:90-95`) |
| b. Mock payment | A live key is refused for an order that the mock payment driver marked as paid | `TopixSupplierDriver::assertReady()` (`backend/app/Services/Suppliers/TopixSupplierDriver.php:118-126`) |
| c. Mock lookup | A live key is refused while `ROBLOX_LOOKUP_DRIVER` is `mock`. The mock invents a user ID (`backend/app/Services/Games/Lookup/MockRobloxDriver.php:29`), and real Robux would go to a stranger | New |
| d. No key | Without `LIMBLOX_API_KEY`, orders answer 503 and the admin gets the existing alert | `SupplierClient::assertConfigured()` (`backend/app/Services/Supplier/SupplierClient.php:98-102`) |

`Verified from repository` for the lines. Guard a rests on the Sandbox documentation of Limblox: "Sandbox responses are deterministic, stateless examples." `Verified from official Limblox documentation` (guide, section Sandbox)

## 10. The purchase and its protection

### 10.1 The request

The driver sends `POST /orders/smart` with these fields:

| Field | Value | Why |
|---|---|---|
| `robloxUserId` | `orders.roblox_user_id` | Limblox takes only the number |
| `robux` | The amount from the SKU `robux_viaid:<amount>` | The SKU stays, so the pause switch, the stock badge, the 2-Step note, the admin page and a way back keep working |
| `maxRatePer1k` | `amount_usd` of the order, divided by the Robux, times 1,000 | The price ceiling. It comes from the order and never from a setting, because a repeat with the same key must have the same body |
| `allowedRoutes` | `["instant"]` | Instant Transfer only |
| `externalId` | Our order number | Comes back in every later read |

Header `Idempotency-Key`: a UUID v4 that the driver makes for the order. `Verified from official Limblox documentation` ([03](03-limblox-api-specification.md), sections 5 to 7)

### 10.2 The idempotency key

- The driver saves the key in the existing unique column `orders.fulfillment_request_ref`, together with the claim (`fulfillment_supplier = limblox`), before the first request. It uses `SupplierClient::claim()`, which saves extra columns in the same statement (`backend/app/Services/Supplier/SupplierClient.php:144-149`).
- The driver does this under the row lock (`LimbloxSupplierDriver::reserve()`). It checks the status of the order again, and then uses only the key that is saved. So two workers with the same order send the same key, and an order that an admin has settled is not sent.
- Every repeat sends the same key and the same body.
- A lock cannot tell whether a request without an answer has arrived. That is why the key of Limblox, and not the lock, protects against a second delivery.
- `public_token` is also a UUID v4 (`backend/app/Models/Order.php:64-67`), but it is a secret and opens the order page. It is never sent.
- `Order::idempotencyKey()` is not a UUID (`backend/app/Models/Order.php:76-79`). Limblox would refuse it.

`Verified from repository`

### 10.3 After the purchase

- `orders.fulfillment_ref` gets `order.id` of Limblox. Only admins see this column.
- The answer to the purchase gives only the `id`. The status always comes from `GET /orders/{id}`, because the documentation says different things about the status in a repeated answer ([03](03-limblox-api-specification.md), section 12).
- After the purchase the driver throws the existing `DeliveryPendingException`. The job asks again after 60 seconds and more (section 3). This is the pattern of `TheNexusSupplierDriver`. No new command and no new schedule.
- So a customer usually sees the result a little more than one minute after the payment, although the transfer itself takes seconds. The webhook (section 12) shortens this.

The rule for every answer of `POST /orders/smart` and `GET /orders/{id}` is in [05](05-payment-to-fulfillment-workflow.md), sections 4 and 5.

## 11. What a guest may see

`orders.supplier_ref` is part of the public order status (`backend/app/Services/Orders/OrderService.php:169-178`). Order numbers can be guessed, so anyone can read it.

- Limblox has order pages with the order ID in the address, for example `https://limblox.com/order/instant/{id}`. Who can open them is not known. `Unresolved / requires provider confirmation` (L-9)
- So the driver returns the short `order.reference` as `supplier_ref`, like `K5J9H3G7` in the official example. The `id` stays in `fulfillment_ref`, which only admins see.
- The API contract forbids showing a supplier name or a cost price to a guest (`Docs/API-CONTRACT.md`, the section Never expose to guest frontend, line 130). `Verified from repository`

## 12. The webhook (second pull request)

The owner decides whether the webhook is part of the first release (O-7). Proposal: directly after it, before the sale opens for everybody.

| Part | Name | Responsibility |
|---|---|---|
| Route | `POST /webhooks/limblox` in `backend/routes/api.php`, next to the Topix webhook (line 40) | The address that Limblox calls |
| Signature | new: `backend/app/Services/Suppliers/LimbloxWebhookSignature.php` | Checks the signature and the time over the raw body, before anything is parsed. Like `TopixWebhookSignature` |
| Request | new: `backend/app/Http/Requests/LimbloxWebhookRequest.php` | Checks the signature first. Like `TopixWebhookRequest` |
| Controller | new: `backend/app/Http/Controllers/Api/LimbloxWebhookController.php` | Answers `2xx` fast |
| Handler | new: `backend/app/Services/Suppliers/LimbloxOrderService.php` | Finds our order and starts the status read |

The event is only a hint:

1. An event with `test: true` is answered with `2xx` and ignored.
2. The handler finds the order by `fulfillment_ref` = `data.order.id` together with `fulfillment_supplier = limblox`. When no order has this number, it reads `GET /orders/{id}` and finds the order by its `externalId`. An order that is not ours gets `2xx` and a log line. When the read fails, the answer is `500`, so that Limblox sends the event again.
3. The status in the event is never used. The guide says of an event:

> `data.order` reports status when the event was sent.

  `Verified from official Limblox documentation` (guide, section Order webhooks)
4. For an order in `processing`, the handler starts `FulfillOrderJob`, which reads `GET /orders/{id}`.
5. For an order in `manual_review`, and for one that an admin has settled, the handler reads `GET /orders/{id}` itself and uses the existing `completeReported()` or `failReported()` (`backend/app/Services/Orders/FulfillmentService.php:135-215`). So a late result arrives by itself, as long as Limblox sends an event.
6. When the admin has read that nobody has the order, or has settled it, and Limblox is still working on it, `SupplierClient::reportUnderway()` queues an alert. The reason of a refused order becomes `delivery_unclear` only after that, so an event that is not final never hides the refusal. When the order is already `delivery_unclear`, the same method queues the message of the worker again if it was lost.
   Two events can overlap: one saves the number of the order, but cannot queue its alert. The other one still goes through `settle()`, because a saved number does not prove that the admin was told. So it queues the alert, or gets a `500` too.
7. When an alert cannot be queued, the answer is `500`. The number and the times of the retries of Limblox are not documented (L-5), so the alert can still be lost in a long outage. Then only the application log has it.
8. No table for events. The row lock and the status make every step safe to repeat.

**An order never moves between Topix and Limblox.** `Order::boundSupplier()` reads the first supplier from `fulfillment_supplier`, and after a refusal from the saved reference: a UUID is a key of Limblox, everything else is a reference of Topix. `SupplierClient::claim()` checks it under the row lock. So a new `ROBLOX_SUPPLIER_DRIVER` only counts for orders that nobody has got yet.

Two additions in `FulfillmentService`, with optional arguments so that Topix keeps calling the methods without them:

- `completeReported()` writes `fulfillment_ref` into the public `supplier_ref` (`backend/app/Services/Orders/FulfillmentService.php:148-151`). That would show the Limblox ID to customers. It gets an optional argument for the short reference.
- The same method uses our planned cost (`backend/app/Services/Orders/FulfillmentService.php:281`). It gets an optional argument for the real price.

`Verified from repository`

The signature rules and the open points about the delivery of events are in [03](03-limblox-api-specification.md), section 13.

## 13. Settings

Four new environment keys. The values stay empty in the example files.

| Key | Default | Meaning |
|---|---|---|
| `ROBLOX_SUPPLIER_DRIVER` | Empty | Section 4 |
| `LIMBLOX_BASE_URL` | `https://limblox.com/api/v1` | The base address of the API |
| `LIMBLOX_API_KEY` | Empty | The key. It lives only on the server, in `config/services.php` |
| `LIMBLOX_WEBHOOK_SECRET` | Empty | The signing secret of the webhook endpoint. Second pull request |

Three keys come with the first pull request, the fourth with the second.

**Scopes of the key.** The smallest scopes are `orders.read` and `orders.write`. The webhook endpoint is created by hand on the Developer page of Limblox, so the key needs no `webhooks.write`. `Verified from official Limblox documentation` ([03](03-limblox-api-specification.md), section 2)

**Spending limit.** The key of Limblox can spend 100 USD in any 24 hours, and the owner can set a lower cap when the key is created or edited. The alert `LowSupplierBalance` tells the admin when the balance or the daily budget is too small. `Verified from official Limblox documentation`

**Test and production.** Limblox has Sandbox keys (`lmbx_test_…`) and live keys (`sk_…`). A Sandbox key is refused by guard a whenever real payments are active (section 9). Tests never use either: they use faked answers.

**No check command.** The first test of a key is one read-only line for `GET /balance`, as `Docs/API-CONTRACT.md` already does for The Nexus and FazerCards. The owner runs it. `Verified from repository`

```sh
curl -s https://limblox.com/api/v1/balance -H "Authorization: Bearer <LIMBLOX_API_KEY>"
```

## 14. Files per pull request

Every pull request starts from `main`, and the switch stays empty. So each one can merge without changing what the shop does.

### 14.1 PR 1 `feat/limblox-driver`

Changed:

| File | Change |
|---|---|
| `backend/config/services.php` | `ROBLOX_SUPPLIER_DRIVER` under `roblox`, and a block `limblox` with `base_url` and `api_key` |
| `backend/app/Services/Supplier/SmileOneService.php` | The method for the supplier name of a package, `limblox` in `DRIVERS` and in `GAMES`, the optional second argument of `assertCanDeliver()`, and `AccountNotEligibleException` passes through |
| `backend/app/Services/Supplier/SupplierClient.php` | Section 6 |
| `backend/app/Services/Orders/OrderService.php` | Line 97 passes the user ID. Line 224 keeps it |
| `backend/app/Models/Order.php` | `roblox_user_id` in `$fillable` (line 20) |
| `backend/app/Services/Orders/FulfillmentService.php` | Line 290: the fallback name for the mock comes from the dispatcher |
| `backend/database/seeders/TopixPackageSeeder.php` | One condition at line 41: it skips Robux Send while Roblox is not on Topix. Otherwise a run for new `mlbb` products could put new Robux packages with Topix prices on sale |
| `backend/phpunit.xml` | The new keys with empty test values |
| `backend/.env.example`, `.env.production.example` | The new keys with empty values |
| `backend/app/Services/Games/Lookup/RobloxLookupDriver.php` | The comment at line 13, which warns against this driver |
| `Docs/API-CONTRACT.md` | The new keys, the new rule and the new error cases |

New:

| File | Content |
|---|---|
| new: `backend/app/Services/Suppliers/LimbloxService.php` | Section 5 |
| new: `backend/app/Services/Suppliers/LimbloxSupplierDriver.php` | Section 5 |
| new: `backend/app/Interfaces/RecipientCheckInterface.php` | Section 8.1 |
| One migration | `orders.roblox_user_id`, nullable, unsigned big integer |
| new: `backend/tests/Support/FakesLimblox.php` | Faked answers of Limblox for the tests |
| Test files | [08](08-testing-and-regression-plan.md) |

### 14.2 PR 2 `feat/limblox-webhook`

Changed:

| File | Change |
|---|---|
| `backend/routes/api.php` | `POST /webhooks/limblox`, next to line 40 |
| `backend/app/Services/Orders/FulfillmentService.php` | Two optional arguments of `completeReported()` (section 12) |
| `Docs/API-CONTRACT.md` | The webhook |

New:

| File | Content |
|---|---|
| new: `backend/app/Services/Suppliers/LimbloxWebhookSignature.php` | Section 12 |
| new: `backend/app/Services/Suppliers/LimbloxOrderService.php` | Section 12 |
| new: `backend/app/Http/Requests/LimbloxWebhookRequest.php` | Section 12 |
| new: `backend/app/Http/Controllers/Api/LimbloxWebhookController.php` | Section 12 |
| Test files | [08](08-testing-and-regression-plan.md) |

### 14.3 PR 3 `feat/limblox-checkout-texts`

Changed:

| File | Change |
|---|---|
| `backend/app/Services/Games/PackageService.php` | The delivery time for Robux (line 52). Today it says up to 7 days |
| `backend/app/Exceptions/AccountNotEligibleException.php` | A second case with its own code, for the receive limit |
| `frontend/src/locales/km.js` | Texts about delivery time, pending Robux and the gamepass (lines 136 and 137), and the receive limit |
| `frontend/src/locales/kmAdmin.js` | The help text of the SKU (lines 170 and 171). It says today that Robux go through Topix |
| `frontend/src/pages/Checkout/RobuxNotice.jsx` | The notice before the payment |
| `frontend/src/utils/robux.js` | The comments at lines 12 and 15, which name Topix |
| `frontend/src/pages/Checkout/Roblox/RobuxForm.jsx` | The comment at line 85 |
| `Docs/UI-TEXT.md`, `Docs/PRD-Phase3-Roblox.md`, `Docs/ARCHITECTURE.md`, `Docs/DEPLOYMENT.md` | The documents that describe the old behaviour |

The owner chooses who approves the new texts (O-11).

### 14.4 Not changed at all

`TopixSupplierDriver`, `TopixService`, `TopixCatalog`, `TopixOrderService`, `TopixWebhookSignature`, `TopixPinSupplier`, the Topix commands, `TopixWebhookRequest`, `TopixWebhookController`, `RobloxPinDriver`, `PinStockService`, `MlbbService`, `FreeFireService` and their lookup drivers, everything about payments, `FulfillOrderJob`, `OrderNotificationService`, `SendOrderTelegramNotificationJob`, `SupplierInterface`, the existing migrations, the Docker and Nginx files.

The Telegram classes read the supplier name and the reference from the order. So Limblox orders appear correctly in the admin chat by themselves (`backend/app/Services/Orders/OrderNotificationService.php:18-38`). `Verified from repository`

Nginx already passes `/api/` and `/webhook/` to Laravel (`docker/nginx/production.conf:57`). `Verified from repository`

## 15. Rejected alternatives

| Alternative | Why not |
|---|---|
| `SUPPLIER_DRIVER=limblox` for everything | Limblox has no MLBB and no Free Fire. The other games must stay on Topix |
| A new column `supplier` on `packages` | A second place that decides the supplier. Then a package and the setting could disagree. One setting is enough for one game |
| `SupplierClient::order()` for the purchase | It sends our own key format, removes the claim after every 4xx, and makes every exception permanent (section 6) |
| `POST /instant/orders` | It needs a quote first and takes no `externalId`. A changed price refuses the order. `POST /orders/smart` gives the same route with a price ceiling and our own reference |
| A group payout, or a gamepass | A group only pays members of 3 to 14 days. A failed group payout is not refunded automatically. Gamepass Robux stay pending for days ([02](02-limblox-api-capability-matrix.md), section 2) |
| `allowSplit` | It fills an amount with several orders. For packages of up to 5,000 Robux it adds risk and no benefit |
| A new command or a schedule for Limblox orders | `FulfillOrderJob` already waits and asks again. A second mechanism could read and write the same order at the same time |
| `zone_id` for the Roblox user ID | `zone_id` is for games with a server. A wrong use of it would confuse every report and every test |
| Looking the number up again after the payment | The customer paid for the account that they saw. A username can change its owner. The number is saved with the order |
| A table for webhook events | The row lock and the status of the order make every step safe to repeat. A table adds a second truth |
| Trusting the status in a webhook event | The guide says that an event reports the status when it was sent. So it can be old. `GET /orders/{id}` is the truth |
| The final status `failed` for a delivery that Limblox reports as failed | An admin cannot change an order in `failed` any more (`backend/app/Services/Admin/AdminOrderService.php:135-137`). The owner's specification asks for a safe retry or a manual review. So the order goes to `manual_review`. The owner decides (O-6) |
| Limblox gift cards instead of ours | They add balance at Limblox, not at Roblox ([02](02-limblox-api-capability-matrix.md), section 5) |
| A second order after an uncertain outcome | The status `payout_uncertain` says: "Don't place a replacement order." `Verified from official Limblox documentation` (guide, section Order statuses). And a new idempotency key can create a second order |
| `GET /orders/{id}/recovery` for a replacement | It is documented, but it is not needed in the first release. An admin decides about a replacement by hand |

## 16. How the specification is met

### 16.1 Section 7: responsibilities

| Responsibility wanted | How it is met |
|---|---|
| The payment service stays the source of truth | No payment code changes. The job runs only after `PaymentConfirmationService` marked the order as paid |
| A Roblox fulfillment service that coordinates | `FulfillmentService` and `FulfillOrderJob`, as today |
| A Limblox client for HTTP, authentication and parsing | `LimbloxService` over `SupplierClient` |
| A mapping from our order to the request and from their status to ours | `LimbloxSupplierDriver`. The mapping is in [05](05-payment-to-fulfillment-workflow.md), section 4 |
| A webhook handler that verifies and processes | Section 12, second pull request |
| Queue jobs for provider requests and safe checks | `FulfillOrderJob`, as today |
| The diamond path stays separate and unchanged | `MlbbService`, `FreeFireService` and their drivers are not touched. The switch is read only for Robux Send |
| No duplicate classes | No second engine, no second status system, no second queue |

### 16.2 Section 8: configuration

| Requirement of the specification | How it is met |
|---|---|
| 1. Never place the key in React or Vite variables | The key is read only in `backend/config/services.php`. Nothing of it goes to the frontend |
| 2. Never return the key in an API response | The key is never in a model or a resource. `SupplierClient::errorText()` replaces it with `***` (`backend/app/Services/Supplier/SupplierClient.php:251`) |
| 3. Never commit credentials | The example files have empty values. The CI job `guard` fails on text that looks like a secret |
| 4. Never paste credentials into documents | This folder has no key, only `<LIMBLOX_API_KEY>` |
| 5. Secrets in server-side configuration | The `.env` file of the server, as for Topix today |
| 6. Separate test and production credentials | Sandbox keys and live keys exist. Tests use neither and fake the answers |
| 7. Least-privilege scopes | `orders.read` and `orders.write` only |
| 8. Spending limits | The daily cap of the key at Limblox, and the alert `LowSupplierBalance` |
| 9. Redact headers and secrets from logs | Section 17 of this document, and [05](05-payment-to-fulfillment-workflow.md), section 10 |
| 10. No Roblox password or session cookie of a customer | The shop sends only the numeric user ID. It never asks for a password or a cookie. The cookies that Limblox uses belong to its sellers ([07](07-security-and-compliance-review.md)) |

More about security and compliance is in [07](07-security-and-compliance-review.md).

## 17. Logs and secrets

`SupplierClient` never puts a key into an exception (`backend/app/Services/Supplier/SupplierClient.php:21-24`), and it replaces the key with `***` in the text of an error (line 251). `Verified from repository`

For Limblox, the same rules:

- Log lines have the order number, the Limblox reference and the `_tag` of an error.
- A log line never has the `Authorization` header, the key, the `Idempotency-Key` or the public token of an order.
- The Roblox user ID is not a secret, but it is personal data. Log lines use the order number.

## 18. Switching and going back

The full procedure is in [09](09-topix-to-limblox-migration-plan.md). The idea:

1. Pause Robux on `/admin/packages?game=roblox`. This exists (`backend/routes/api.php:55`).
2. Wait until no Robux order is open without a supplier order number.
3. Set `ROBLOX_SUPPLIER_DRIVER=limblox` and `ROBLOX_LOOKUP_DRIVER=roblox`.
4. Restart the queue worker. It reads the settings only at its start.
5. Open the sale.

The way back is the same with `topix`. Orders that Topix has accepted keep being settled by the Topix poll and its webhook, because they select orders by `fulfillment_supplier` and not by the setting (`backend/app/Services/Suppliers/TopixOrderService.php:141-144`). `Verified from repository`

