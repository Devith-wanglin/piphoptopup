# 03 Limblox API specification for this integration

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

## Summary

The label of each point is in the section that explains it.

- **The design uses four calls:** `GET /balance`, `GET /instant/quote`, `POST /orders/smart` and `GET /orders/{id}` (section 1).
- **Every call needs the key in the header** `Authorization: Bearer <key>` and a scope. The smallest scopes for this design are `orders.read` and `orders.write` (section 2).
- **An order needs an `Idempotency-Key` with a UUID v4.** The same key and the same body give the same order (section 7).
- **The status comes only from `GET /orders/{id}`.** The documentation says different things about the status in a repeated answer (section 12).
- **Most errors are JSON** with `_tag`, `category`, `code`, `detail` and `retryable` (section 9).
- **A webhook exists, but it is only a hint for us.** An event never decides anything by itself (section 13).
- **Nothing here was tried with a key.** Everything comes from the documentation that Limblox published, read on 27 December 2026.

All of this document has the label `Verified from official Limblox documentation`, except the parts that have another label. The sources are the API guide at https://limblox.com/api and the API reference at https://limblox.com/api/openapi (the same document as https://limblox.com/api/v1/openapi.json). The design that uses these calls is in [04](04-roblox-fulfillment-architecture.md).

## 1. The calls that the design uses

| Call | Scope | Used for | When |
|---|---|---|---|
| `GET /balance` | `orders.read` | Our balance and the remaining daily budget of the key | Before the customer sees the QR. Kept for one minute |
| `GET /instant/quote` | `orders.read` | Whether this recipient can get this amount now, and at what price | At the order, before the QR |
| `POST /orders/smart` | `orders.write` | Buys the Robux | Once, and repeated with the same key after no answer |
| `GET /orders/{id}` | `orders.read` | The status of the order at Limblox | After the purchase, every time the job asks |

The order of the calls in one purchase:

1. Before the payment: `GET /balance` and `GET /instant/quote`.
2. After the payment: `POST /orders/smart`.
3. Then `GET /orders/{id}`, until the status is final.

The webhook of section 13 comes with the second pull request. Then an event starts the same `GET /orders/{id}`.

## 2. Base address, authentication and scopes

**Base address.** The guide and its examples use `https://limblox.com/api/v1`. The new setting `LIMBLOX_BASE_URL` has this value as its default.

**Authentication.** The key goes in a header with every request. Guide, section Authentication:

> Send the key as a bearer token with every request

The form is `Authorization: Bearer <key>`. The same section:

> Call the API only from a server.

> Any request with browser headers (`Origin` or `Sec-Fetch-Site`) gets `403 Forbidden`, so a web page can't call it.

So the shop sends no `Origin` header to Limblox. Topix needs that header, and `SupplierClient` adds it for Topix only (`backend/app/Services/Supplier/SupplierClient.php:273-276`). `Verified from repository`

**Keys.** Guide, section Get an API key:

> Live keys start with `sk_` and Sandbox keys with `lmbx_test_`.

> The secret appears only once.

> Keys can expire after 30 days, 90 days or a year, or never.

> Each key can spend up to 100 USD in any 24 hours

The owner can set another cap, from 1 to 10,000 USD, when the key is created or edited (same section).

**Scopes.** The guide has a table of eight scopes. The design needs two:

| Scope | Calls of the design that need it |
|---|---|
| `orders.read` | `GET /balance`, `GET /instant/quote`, `GET /orders/{id}` |
| `orders.write` | `POST /orders/smart` |

`GET /balance` also accepts `gift_cards.read` or `gift_cards.write`. The shop asks for neither.

**Common rules of every request.** From the guide and the reference:

- Requests and responses are JSON.
- A request with a wrong key can be limited per IP address (guide, section Rate limits).
- Every response has an `x-request-id` header. It should go into a support request (guide, section Errors).
- A live key refuses the header `x-limblox-sandbox-scenario` (guide, section Sandbox).

## 3. `GET /balance`

Scope: `orders.read`. The reference says:

> An order fits when its price is at most both `balanceUsd` and `dailyRemainingUsd`.

Official example:

```json
{"balanceUsd":"125.50","withdrawableBalanceUsd":"100.50","currency":"USD","dailySpendCapUsd":"500.00","dailySpentUsd":"61.00","dailyRemainingUsd":"439.00"}
```

| Field | Meaning |
|---|---|
| `balanceUsd` | The whole balance. It also counts balance from redeemed gift cards |
| `withdrawableBalanceUsd` | The part that can be withdrawn |
| `currency` | Always `USD` |
| `dailySpendCapUsd` | The cap of the key per 24 hours |
| `dailySpentUsd` | What the key has spent in the last 24 hours |
| `dailyRemainingUsd` | `dailySpendCapUsd` minus `dailySpentUsd` |

The balance answer has no field for the remaining time of the key.

**Use in the design.** Before the QR, the shop reads the balance and keeps it for one minute. The sell price of the package, which is the most that an order can cost, must be at most both `balanceUsd` and `dailyRemainingUsd`. If it is not, the order answers 503 and the admin gets the existing alert `LowSupplierBalance`, at most once per hour. The check is made against the sell price, because the real price is only known after the quote in section 4, and it is never above the sell price.

## 4. `GET /instant/quote`

Scope: `orders.read`. Two query parameters, both required:

| Parameter | Meaning in the reference |
|---|---|
| `robux` | Robux the recipient should receive. |
| `robloxUserId` | The recipient's numeric Roblox user ID, not their username. The quote checks with Roblox that this account can receive the Robux. |

The reference says about the quote:

> Quotes are free and not held.

> `unavailable` means Instant Transfer can't sell this amount right now.

The answer has three shapes. The field `kind` tells which one.

**`buyable`.** The amount can be sent now. Official example:

```json
{"kind":"buyable","robux":100,"priceUsd":"0.58","minRobux":10,"maxRobux":5000,"deliveryEstimate":{"deliveryMode":"instant_seconds","minSeconds":5,"maxSeconds":60,"customerSummary":"Arrives in seconds","requiresGroupJoin":false,"robloxPending":false}}
```

| Field | Meaning |
|---|---|
| `priceUsd` | The price of this amount, as a string in USD |
| `minRobux`, `maxRobux` | Any amount between these two can go to this recipient |
| `deliveryEstimate.minSeconds`, `deliveryEstimate.maxSeconds` | When the Robux arrive, counted from the answer |
| `deliveryEstimate.customerSummary` | One line in English that a shop may show to its customer |
| `deliveryEstimate.robloxPending` | Whether Roblox may hold the Robux as pending. It is `false` in the example |

**`not_eligible`.** Roblox does not let this account receive a transfer yet. `reason` is `age_check_required` or `receive_limit_exceeded`. Official example:

```json
{"kind":"not_eligible","reason":"receive_limit_exceeded","retryAfter":"2026-12-24T00:00:00.000Z"}
```

`retryAfter` is optional. The guide says, in the table of quote kinds:

> When Limblox knows when the hold ends, `retryAfter` is that time.

**`unavailable`.** Instant Transfer cannot sell this amount right now. `reason` is `checkout_unavailable`, `no_stock`, `below_minimum` or `above_maximum`. With `above_maximum`, `maxRobux` is the most this recipient can get right now. The reference has no example of this shape.

**Errors of the quote.** The reference lists these answers: `400 InvalidInput`, `401 Unauthorized`, `403 InsufficientScope`, `403 Forbidden`, `404 ResourceNotFound`, `409 ResourceConflict`, `429 RateLimited`, `500 DatabaseTransactionFailure`, `500 UnexpectedFailure`, `503 DatabaseUnavailable` and `503 ExternalDependencyUnavailable`. Their bodies are in section 9. The reference lists no `RecipientNotFound` for the quote. What the quote answers for a user ID that does not exist is not documented. `Unresolved / requires provider confirmation`

**Use in the design.** The shop asks for a quote at the order, before the customer sees the QR. The rule is that we never pay Limblox more than the customer pays us:

| Answer of the quote | What the customer gets |
|---|---|
| `buyable`, and `priceUsd` is not above our sell price in USD | The QR |
| `buyable`, and `priceUsd` is above our sell price in USD | 503 `DELIVERY_UNAVAILABLE` |
| `not_eligible`, `age_check_required` | 422 `ACCOUNT_NOT_ELIGIBLE` |
| `not_eligible`, `receive_limit_exceeded` | 422 `ACCOUNT_NOT_ELIGIBLE`. The page needs a text about the receive limit (third pull request) |
| `unavailable`, any reason | 503 `DELIVERY_UNAVAILABLE` |
| Any other answer, or no answer | 503 `DELIVERY_UNAVAILABLE` |

A quote is not held. Stock and price can change between the quote and the order. The order has its own protection: the price ceiling of section 6.


## 5. `POST /orders/smart`

Scope: `orders.write`. The reference describes the call in its first line:

> Buy Robux in one call with automatic fallback and an optional USD ceiling per 1,000 Robux.

The default of the call tries Instant Transfer first and then a group. The shop allows Instant Transfer only, with `allowedRoutes`. Guide, section Smart orders:

> Both routes can fill the order unless you restrict `allowedRoutes` to ["instant"] or ["group"].

> Smart orders never pre-order.

**Headers.**

| Header | Required | Rule |
|---|---|---|
| `Authorization` | Yes | `Bearer <key>` (section 2) |
| `Idempotency-Key` | Yes | A UUID v4. The reference says: "A UUID v4 unique to this purchase." |
| `Content-Type` | Yes | `application/json` |
| `x-limblox-sandbox-scenario` | No | Sandbox keys only. A live key refuses it |

**Body that the shop sends.** Two fields are required in the reference, `robloxUserId` and `robux`. The shop sends five:

| Field | Type and limit in the reference | What the shop sends |
|---|---|---|
| `robloxUserId` | A string of digits, or a whole number above 0 | The numeric Roblox user ID, as a string |
| `robux` | Whole number from 10 to 10,000,000 | The amount of the package, from its SKU `robux_viaid:<amount>` |
| `maxRatePer1k` | A number above 0, or nothing | Our sell price in USD per 1,000 Robux (section 6) |
| `allowedRoutes` | A list of 1 to 3 of `instant`, `group`, `gamepass` | `["instant"]` |
| `externalId` | A text of 1 to 128 characters | Our order number |

The shop does not send `strategy`, `allowSplit`, `gamepassId` and `metadata`. `externalId` comes back in every later read of the order.

Official example of the guide, section Smart orders. It is the smallest body:

```json
{"robloxUserId":"1234567","robux":1000,"maxRatePer1k":7.5,"externalId":"shop-42","metadata":{"cart":"123"}}
```

Official examples of the reference for request bodies. The first has the summary in the reference: "Prefer Instant Transfer up to $7.50 per 1,000 Robux"

```json
{"externalId":"shop-42","metadata":{"cart":"123"},"robux":100,"robloxUserId":"1234567","maxRatePer1k":7.5}
```

The second example uses the strategy `cheapest`, so it allows a group too:

```json
{"robux":1000,"robloxUserId":1234567,"strategy":"cheapest","allowedRoutes":["instant","group"]}
```

**Answers `200` and `201`.** Both have the same shape: `order` and `deliveryEstimate`, and maybe `legs` and `remainingRobux`. Official example of the reference for an Instant Transfer:

```json
{"order":{"id":"k5j9h3g7f1d4s8a2p6o0i4uy","reference":"K5J9H3G7","route":"instant_transfer","status":"awaiting_payment","robux":100,"robloxUserId":"1234567","priceUsd":"0.58","refundState":"none","group":null,"eligibleAt":null,"createdAt":"2026-12-05T18:10:00.000Z","updatedAt":"2026-12-05T18:10:00.000Z","failureReason":null,"ratePer1k":5.8,"externalId":"shop-42","metadata":{"cart":"123"}},"deliveryEstimate":{"deliveryMode":"instant_seconds","minSeconds":5,"maxSeconds":60,"customerSummary":"Arrives in seconds","requiresGroupJoin":false,"robloxPending":false}}
```

| Field of `order` | Meaning |
|---|---|
| `id` | The ID of the order at Limblox. It goes into our column `fulfillment_ref` |
| `reference` | A short reference. It is what a customer may see (`supplier_ref`) |
| `route` | `instant_transfer`, `group_payout` or `gamepass` |
| `status` | Section 8 |
| `robux`, `robloxUserId` | What was ordered and for whom |
| `priceUsd` | What the order cost, as a string in USD. It is our real cost |
| `ratePer1k` | The price per 1,000 Robux, as a number |
| `refundState` | `none` or `completed` |
| `failureReason` | Section 8 |
| `group`, `eligibleAt`, `gamepassId` | `null` for an Instant Transfer |
| `externalId`, `metadata` | What was sent with the order |
| `createdAt`, `updatedAt` | Times in ISO 8601 |

The fields `externalId`, `metadata`, `ratePer1k` and `gamepassId` can be missing. The other fields are always there.

`deliveryEstimate` says when the Robux arrive. In the example the mode is `instant_seconds`, from 5 to 60 seconds. The field `customerSummary` is one line that a shop may show to its customer; in the example it is `Arrives in seconds`.

**Other answers.** They are errors. Section 9 has the catalogue and section 10 the rule for each one.


## 6. The price ceiling `maxRatePer1k`

The ceiling is a price per 1,000 Robux. Guide, section Smart orders:

> The ceiling applies to USD per 1,000 Robux before rounding the total to cents.

> Omit `maxRatePer1k` to accept the live rate.

The shop always sends it. The rule: never pay Limblox more than the customer pays us.

- The value comes from the order itself: the amount in USD that the customer pays (`amount_usd`), divided by the Robux of the package, times 1,000. For 1,000 Robux at 8.25 USD the ceiling is 8.25.
- It never comes from a setting. A repeat with the same `Idempotency-Key` must have the same body, or Limblox answers `409 IdempotencyConflict` (section 7).
- When the lowest price at Limblox is above the ceiling, the order is refused with `409 PriceAboveMaxRate`. The body then has `bestAvailableRatePer1k` and `route` (section 9). Nothing was placed and nothing was charged.

This is the same rule that the shop has with Topix today.

## 7. Idempotency

Guide, section Retries and idempotency:

> Every order placement needs an `Idempotency-Key` header with a UUID v4, unique to that purchase.

> Store it with your own order record before you send the request.

| Situation | Answer of Limblox | What the shop does |
|---|---|---|
| First request with a key | `201`, a new order | Saves `order.id` |
| Same key, same body | `200`, the same order. Nothing is charged again | Reads the status of that order |
| Same key, another body | `409 IdempotencyConflict` | Nothing is placed. The order goes to manual review |
| No answer, a dropped connection, `5xx` | Nobody knows | Sends the same request with the same key |
| `409 OrderInProgress` | Another attempt is still running | Waits `retryAfterMs`, then sends the same request with the same key |

The reference gives the exact form of the key: a UUID v4 in lower or upper case hex digits, with `4` as the third group and `8`, `9`, `a` or `b` as the first character of the fourth group.

**What is not documented.** `Unresolved / requires provider confirmation`

- How long Limblox keeps a key (L-1). The design sends the last repeat after about 20 minutes, so a day would be enough. A longer time matters only if an admin repeats an order much later.
- Whether a refused request uses up its key (L-16). The guide says of `422 OrderRefused`: no order was placed, fix what `reason` names, quote again, and send the order with a new key. So a refused request does not create an order. Whether the same key then still works is not said.

## 8. `GET /orders/{id}` and the order object

Scope: `orders.read`. The reference says:

> Poll every few seconds while `status` is `awaiting_payment`, and stop after a few minutes if it hasn't moved; the guide's Order statuses explains each outcome.

Official example of the reference:

```json
{"id":"w8k2m4q9x1v7c3n5b6z0p2rt","reference":"W8K2M4Q9","route":"group_payout","status":"completed","robux":1000,"robloxUserId":"1234567","priceUsd":"6.10","refundState":"none","group":{"rbxGroupId":"7654321","name":"Example Group"},"eligibleAt":null,"createdAt":"2026-12-05T18:00:00.000Z","updatedAt":"2026-12-05T18:00:04.000Z","failureReason":null}
```

The example shows a group payout. An Instant Transfer has `route` `instant_transfer` and `group` `null`. The object is the same as `order` in the answer of `POST /orders/smart` (section 5).

**Statuses.** Seven values are possible for `status`. Guide, section Order statuses:

| `status` | What it means (guide) | Final? (guide) |
|---|---|---|
| `awaiting_payment` | API orders are paid from your balance when they're placed, so this means Limblox is sending the payout. | No |
| `awaiting_eligibility` | Paid pre-order. Waiting for the recipient to join `group` and for Roblox's wait to end. | No |
| `completed` | The Robux were paid out to the recipient. | Yes |
| `failed` | The Robux weren't sent. `failureReason` may say why. | Yes |
| `payout_uncertain` | Limblox can't yet prove whether the payout reached Roblox, and staff are checking. Don't place a replacement order. | Resolved by staff |
| `expired` | The order closed before it was paid. | Yes |
| `under_paid` | Too little was paid. This is for crypto checkout on the website. | Yes |

**`failureReason`.** The reference has it as a free text or `null`. The guide lists five values:

| `failureReason` | Meaning (guide) |
|---|---|
| `insufficient_group_funds` | The group had not enough Robux |
| `group_payout_listing_pause_expired` | The seller's listing was paused for over 24 hours |
| `payout_automation_blocked` | The automatic payout was blocked |
| `cancelled` | Staff cancelled the pre-order |
| `instant_transfer_not_delivered` | An Instant Transfer that Roblox never sent |

For an Instant Transfer, one value is expected: `instant_transfer_not_delivered`. The reference types the field as any text, so the shop must accept a value that it does not know.

**`refundState`.** Two values: `none` and `completed`. Guide, section Order statuses:

> Instant Transfer and Gamepass orders that can't be delivered are refunded to your balance automatically.

The same paragraph says that `refundState` becomes `completed` and that the webhook gets `order.refunded` once the money is back. An order can be `failed` with `refundState` `none` for some time. The refund always goes to our balance at Limblox, never to the customer.

**`GET /orders`** lists our orders, newest first. It has three parameters: `status`, `cursor` and `pageSize` (1 to 100). The reference says:

> Orders per page, from 1 to 100. Defaults to 25.

There is no filter by `externalId`. So the shop can find an order by our order number only by reading pages and comparing `externalId` by hand. The design does not use this call in code. It is the way for an admin to find an order when our own reference is lost ([05](05-payment-to-fulfillment-workflow.md), section 13).


## 9. Errors

Guide, section Errors:

> Errors return a JSON body. Branch on `_tag`, and for `OrderRefused` on `reason` too.

> `retryable` says whether sending the same request again can work.

Official example of the guide. It is a refusal of an order:

```json
{"_tag":"OrderRefused","category":"validation","code":"validation.invalid_input","detail":"The request input is invalid.","retryable":false,"reason":"insufficient_balance","message":"Your balance is too low to place this Order."}
```

Every error has these five fields: `_tag`, `category`, `code`, `detail` and `retryable`. Some have more.

### 9.1 Catalogue

The statuses and tags are the ones that the reference lists for the four calls. `x` marks a call that lists the answer.

| HTTP | `_tag` | `category` | `code` | `retryable` | `detail` of the reference | Balance | Quote | Smart order | Read order |
|---|---|---|---|---|---|---|---|---|---|
| 400 | `InvalidInput` | validation | `validation.invalid_input` | `false` | The request input is invalid. | x | x | x | x |
| 401 | `Unauthorized` | authentication | `auth.unauthorized` | `false` | Missing or invalid API key | x | x | x | x |
| 402 | `InsufficientBalance` | validation | `validation.invalid_input` | `false` | Top up your Limblox balance before placing this order. |  |  | x |  |
| 403 | `InsufficientScope` | authorization | `auth.forbidden` | `false` | You do not have access to perform this action. | x | x | x | x |
| 403 | `Forbidden` | authorization | `auth.forbidden` | `false` | You do not have access to perform this action. | x | x | x | x |
| 404 | `OrderNotFound` | not_found | `not_found.resource` | `false` | The requested resource was not found. |  |  | x | x |
| 404 | `RecipientNotFound` | not_found | `not_found.resource` | `false` | The requested resource was not found. |  |  | x |  |
| 404 | `ResourceNotFound` | not_found | `not_found.resource` | `false` | The requested resource was not found. | x | x | x | x |
| 409 | `IdempotencyConflict` | conflict | `conflict.resource` | `false` | This action conflicts with the current resource state. |  |  | x |  |
| 409 | `PriceAboveMaxRate` | conflict | `conflict.resource` | `false` | The lowest available rate exceeds maxRatePer1k. |  |  | x |  |
| 409 | `NoEligibleRoute` | conflict | `conflict.resource` | `false` | No allowed route can deliver this amount now. Check the recipient's eligibility or change the amount. |  |  | x |  |
| 409 | `OrderInProgress` | conflict | `conflict.resource` | `true` | This action conflicts with the current resource state. |  |  | x |  |
| 409 | `ResourceConflict` | conflict | `conflict.resource` | `false` | This action conflicts with the current resource state. | x | x | x | x |
| 422 | `OrderRefused` | validation | `validation.invalid_input` | `false` | The request input is invalid. |  |  | x |  |
| 429 | `RateLimited` | rate_limit | `rate_limit.too_many_requests` | `true` | Too many requests. Please try again shortly. | x | x | x | x |
| 500 | `DatabaseTransactionFailure` | dependency | `dependency.db_transaction_failure` | `false` | The database transaction did not complete normally. Check the current state before taking further action. | x | x | x | x |
| 500 | `UnexpectedFailure` | internal | `internal.unexpected` | `true` | The request could not be completed. Please try again. | x | x | x | x |
| 503 | `DatabaseUnavailable` | dependency | `dependency.db_failure` | `true` | A core dependency failed. Please retry. | x | x | x | x |
| 503 | `ExternalDependencyUnavailable` | dependency | `dependency.external_failure` | `true` | An external dependency failed. Please retry. | x | x | x | x |

Fields that only some errors have:

| `_tag` | More fields |
|---|---|
| `InsufficientScope` | `requiredScopes`, `missingScopes` |
| `OrderRefused` | `reason`, `message`, and sometimes `retryAfter` |
| `OrderInProgress`, `RateLimited` | `retryAfterMs`, from 1,000 to 60,000 |
| `PriceAboveMaxRate` | `bestAvailableRatePer1k`, `route` |
| `NoEligibleRoute` | `minimumRobux`, `maxRobux`, `availableRoutes` |
| `ExternalDependencyUnavailable` | `reason` and `retryAfterMs`; on smart orders also `availableRoutes` |

Official example of the reference for a price above the ceiling:

```json
{"_tag":"PriceAboveMaxRate","category":"conflict","code":"conflict.resource","detail":"The lowest available rate exceeds maxRatePer1k.","retryable":false,"bestAvailableRatePer1k":7.6,"route":"instant"}
```

Official example of the reference for an order that another attempt blocks:

```json
{"_tag":"OrderInProgress","category":"conflict","code":"conflict.resource","detail":"This action conflicts with the current resource state.","retryable":true,"retryAfterMs":10000}
```

### 9.2 Reasons of `422 OrderRefused`

The field `reason` has ten values in the reference. The guide explains them:

| `reason` | What to do (guide) |
|---|---|
| `insufficient_balance` | Top up your balance, then try again. Gift card batches need withdrawable balance. |
| `price_changed` | The rate moved after your quote. Quote again. |
| `preorder_terms_changed` | `preorderWindowDays` is missing or out of date. Quote again. |
| `below_minimum` | `robux` is under the group's `minimumPurchase`, or a gift card batch is under its minimum. |
| `recipient_not_eligible` | The group can't pay this recipient yet, the Roblox user wasn't found, or they already have an open pre-order there. Quote again with `robloxUserId`. |
| `receive_limit_exceeded` | Roblox's receive limit stops this recipient from getting an Instant Transfer, for the month, or for at least an hour and until the next 00:00 UTC (`retryAfter`, when known). Nothing was charged. Send with a group payout instead. |
| `listing_unavailable` | The group sold out, was paused or is full of pre-orders. Quote again. |
| `checkout_unavailable` | Buying is paused for now. Try again later. |
| `spend_cap_exceeded` | This key reached its spend cap, 100 USD in any 24 hours unless you set another. Nothing was charged. Wait, or raise the cap on the Developer page. |
| `other` | Read `message`. |

For a smart order with Instant Transfer only, four reasons are expected: `insufficient_balance`, `price_changed`, `receive_limit_exceeded` and `spend_cap_exceeded`. The others name groups or gift cards. The shop treats every reason in the same way: nothing was placed, so the order goes to manual review. Only the text for the admin names the reason.

## 10. What the shop does with each answer to the order request

This is the rule of the design. It comes from the tables above and from the way our order engine works ([04](04-roblox-fulfillment-architecture.md)).

| Answer | Meaning | Reaction of the shop |
|---|---|---|
| `201`, `200` | Accepted, or the order that this key has created before | Save `order.id`, then ask for the status |
| No answer, `500`, `503`, and `408`, `425` or any other status that is not in this table, whatever its `_tag` says | Nobody knows whether the order exists | Keep the claim. Repeat with the same key and the same body. After the third exception: manual review, reason `delivery_unclear` |
| `409 OrderInProgress`, `429 RateLimited` | Not decided yet, or too many requests | Keep the claim and ask again after at least 60 seconds, with the same key |
| `409 IdempotencyConflict`, `409 ResourceConflict`, or a `_tag` that we do not know | The key exists with another body, or nobody knows | Never a refusal: an order may exist. Manual review, reason `delivery_unclear` |
| `402 InsufficientBalance`, `409 PriceAboveMaxRate`, `409 NoEligibleRoute`, `422 OrderRefused`, `404 RecipientNotFound`, `400 InvalidInput` | Nothing was placed | First try: remove the claim and go to manual review, reason `supplier_failed`. After an earlier try without an answer: keep the claim, reason `delivery_unclear` |
| `401 Unauthorized`, `403 Forbidden`, `403 InsufficientScope`, `404 OrderNotFound`, `404 ResourceNotFound` | Key, setup or account is wrong | Like the line above. `401` and `403` count with any answer, also one that is not readable, and also send the existing alert `SupplierAccessDenied` |

Two notes:

1. `500 DatabaseTransactionFailure` has `retryable` `false`, and its text says: "Check the current state before taking further action." The guide says nothing about it. The design repeats the request with the same key, as for any other answer where nobody knows the state. The reason is that only the same key can give the same order. This is a decision for an open point (L-15). `Unresolved / requires provider confirmation`
2. The driver never creates a second key for an order by itself. The description of the kit that Limblox publishes for coding tools says of a saved key: "A new key can create a second order." (the README of the package `@limblox/mcp` on npm, https://www.npmjs.com/package/@limblox/mcp)


## 11. Rate limits, retries and times

Guide, section Rate limits:

> Each key can make 120 reads and 10 writes per minute across buyer, seller and webhook endpoints.

> Polling one order every few seconds stays well within the limit; for many orders, poll `POST /orders/batch-status` instead.

Ten writes a minute are also ten orders a minute at most, for all customers together. The shop will not reach this for a long time. The guide says also:

> Requests with wrong keys are also limited per IP address.

**Retries that the guide advises.** Guide, section Retries and idempotency:

> Timeout, dropped connection, `5xx` or `409 OrderInProgress`: send the same request with the same key.

The official sample code of the guide asks for an order every 5 seconds and stops after 10 minutes (guide, section Examples). The shop asks less often: 60, 60, 60, 120, 300, 300 and 300 seconds, the waits that our job already has (`backend/app/Jobs/FulfillOrderJob.php:23`). `Verified from repository`

## 12. Contradictions that matter for this design

Each row has the label `Unresolved / requires provider confirmation`. The last column says what the design does although the point is open.

| Topic | Text A | Text B | What the shop does |
|---|---|---|---|
| What a repeat with the same key returns | Guide, section Smart orders: "Replays return the original receipt." | Reference, `POST /orders/smart`: "A retry returns the same order at its original price, with its current status and refund state, and 200 instead of 201." | The status in the answer to the order request is never used. The status always comes from `GET /orders/{id}` (L-1) |
| `500 DatabaseTransactionFailure` on a purchase | Guide, section Retries and idempotency: "Timeout, dropped connection, `5xx` or `409 OrderInProgress`: send the same request with the same key." | The error has `retryable` `false`. Its text says: "Check the current state before taking further action." | Repeat with the same key, as for any unknown outcome. The shop has no other way to get the same order (L-15) |
| The key after a refusal | Guide, section Retries and idempotency, about `422 OrderRefused`: "no order was placed. Fix what `reason` names, quote again, and send the order with a new key." | The TypeScript SDK of Limblox says after a `402`: "Top up, then send it again with the same key." | The driver never makes a second key for an order. A refused order goes to manual review (L-16) |
| Time to answer a webhook | Guide, section Verify the signature: "Answer with a `2xx` within 30 seconds." | Guide, section Send a test event: "Your server didn't answer within 20 seconds." | Answer in a few seconds (L-5) |
| Smallest Instant order | Guide, section Instant Transfer: "Orders start at 10 Robux" | The page for buyers on the website, https://limblox.com/funds/instant-transfer, names 100 Robux as the smallest amount | Our smallest package is 10 Robux. The quote before the payment tells whether it can be sent |
| Balance too low | `402 InsufficientBalance` is listed for `POST /orders/smart` | `422 OrderRefused` with `insufficient_balance` is listed too, and the official example of `OrderRefused` has this reason | Both answers get the same reaction: nothing was placed |
| Who can use the API | https://limblox.com/llms.txt: "Anyone can create a key, top up and order." | Guide, section Errors, about `404 ResourceNotFound`: "The API isn't available to your account." | `404 ResourceNotFound` on an order is a problem of the account. The order goes to manual review and the admin gets an alert |
| Refund of a failed Instant order | Guide, section Order statuses: "Instant Transfer and Gamepass orders that can't be delivered are refunded to your balance automatically." | The same section: a refund whose `refundState` is still `none` must be claimed by hand within 30 days | The admin procedure checks `refundState` of every failed order ([05](05-payment-to-fulfillment-workflow.md), section 12) |
| Age rule of Roblox | https://limblox.com/about names one condition: "Roblox's one-time age check." | Roblox pages also ask for the approval of a parent for younger users ([02](02-limblox-api-capability-matrix.md), section 3) | Open point L-4 |

## 13. Webhook

The webhook is not part of the design in the first pull request. It comes with the second. Its rules are here so that the owner can decide (O-7).

**Events.** A webhook endpoint can subscribe to 14 events. Five are about orders. Guide, section Order webhooks:

| Event | Sent when (guide) |
|---|---|
| `order.created` | You place an order. |
| `order.awaiting_eligibility` | A paid pre-order starts waiting for the recipient. |
| `order.completed` | The Robux were paid out to the recipient. |
| `order.failed` | The Robux weren't sent. |
| `order.refunded` | The order's price is back in your balance. |

There is no event for `payout_uncertain`, `expired` or `under_paid`. The five order events have no schema in the reference. Only the guide has one example. `Unresolved / requires provider confirmation` (L-6)

**Body.** Official example of the guide, section Order webhooks:

```json
{"event":"order.completed","timestamp":"2026-12-05T18:02:00.000Z","webhookId":"wh_endpoint_id","data":{"timestamp":"2026-12-05T18:02:00.000Z","userId":"your_user_id","order":{"id":"m3k9x2p7q4r8s1t6v5w0y3z2","reference":"M3K9X2P7","type":"group_payout","status":"completed","robux":1000,"robloxUserId":"123456789","priceUsd":"4.50","refundState":"none","eligibleAt":null,"failureReason":null}}}
```

The guide says about the body:

> `data.order` reports status when the event was sent.

So the event can be old when it arrives. The field `type` is the route of the order. The guide says:

> Read `GET /orders/{id}` for the latest status and smart order references.

**Signature.** Guide, section Verify the signature:

> Each request has a `webhook-id` header (unique per delivery), `webhook-timestamp` (Unix seconds) and `webhook-signature` (`v1,` then a base64 HMAC-SHA256).

> Sign `{webhook-id}.{webhook-timestamp}.{raw body}` with your endpoint's whole signing secret, `whsec_` included, and compare in constant time before you parse the body.

> Reject timestamps more than 5 minutes old.

| Element | Rule |
|---|---|
| Headers | `webhook-id`, `webhook-timestamp`, `webhook-signature` |
| Signed content | `webhook-id`, a dot, `webhook-timestamp`, a dot, the raw body |
| Algorithm | HMAC-SHA256 |
| Key | The whole signing secret as text, with `whsec_`. It is not decoded from base64 |
| Encoding of the result | Base64 |
| Prefix of the header value | `v1,` |
| Time | At most 300 seconds. The official code refuses a time in the future too |
| Comparison | In constant time, before the body is parsed |

**Delivery rules.** Guide, sections Verify the signature, Send a test event and Seller and market webhooks:

> Answer with a `2xx` within 30 seconds.

> Failed deliveries are retried with backoff, so an event can arrive more than once or out of order.

> Retries of one delivery keep its `webhook-id` header, so skip an ID you already handled.

> A replay has a new delivery ID and signature, with the original event body.

> The signed body carries `"test": true` next to `event`, and its order, group and account IDs are samples, so skip fulfillment when `test` is there.

Not documented, each with the label `Unresolved / requires provider confirmation`: the number and the times of the retries, whether a repeat has a fresh timestamp (without it, every repeat after 5 minutes would fail the time check), when an endpoint is switched off after failures, and the sender addresses (L-5).

**What the shop does with an event.** Proposal:

1. The address is `POST /api/webhooks/limblox`. Nginx already passes `/api/` and `/webhook/` to Laravel (`docker/nginx/production.conf:57`). `Verified from repository`
2. The signature and the time are checked over the raw body, before anything is parsed. A wrong signature is answered with the error that the Topix webhook uses today.
3. An event with `test: true` gets a `2xx` and is ignored.
4. The order is found by `fulfillment_ref` = `data.order.id` together with `fulfillment_supplier` = `limblox`. When no order has this number, `GET /orders/{id}` is read and the order is found by its `externalId`. An order that is not ours gets a `2xx` and a log line. A `2xx` means that the alert is in the queue when one is needed, and not that Telegram has it (API-CONTRACT 4.3).
5. The event is only a hint. The handler never uses the status in the event. It reads `GET /orders/{id}` and uses the mapping of [05](05-payment-to-fulfillment-workflow.md), section 4.

The endpoint itself is created by hand on the Developer page of Limblox, or with `POST /webhooks`. So the key of the shop needs no scope for webhooks.

## 14. Sandbox

Guide, section Sandbox:

> Sandbox responses are deterministic, stateless examples.

> Changes, purchases and idempotency records are never saved.

> There are no live funds, webhooks or Roblox calls.

| Fact | Value |
|---|---|
| Key | A Sandbox key, `lmbx_test_…`, made on the same page as a live key, with the same scopes |
| Scenario | The header `x-limblox-sandbox-scenario`. It must be repeated on every request |
| Scenarios | `instant_fill` (the default), `group_fill`, `no_eligible_route`, `price_above_max_rate`, `insufficient_balance`, `code_19_refusal`, `code_6_monthly_cap`, `preorder_eligibility_wait`, `refunded`, `seller_listing_conflict` |
| What it can show | The shapes of the answers and three refusals of a smart order |
| What it cannot show | A repeated key, a webhook, `payout_uncertain`, a timeout, a `429`. Nothing is saved |

The official prompt of Limblox names a test recipient:

> Test only with lmbx_test_... in Sandbox and recipient 990001.

(https://limblox.com/developers)

The Sandbox cannot prove that our protection against a second order works. That needs faked answers in our tests.

## 15. Roblox username lookup

Limblox takes only the numeric Roblox user ID. The guide says:

> To look up an ID from a username, use Roblox's `POST https://users.roblox.com/v1/usernames/users`.

(Guide, section The recipient.)

This is a public call of Roblox, not of Limblox. Our shop already makes it: `backend/app/Services/Games/RobloxProfileService.php:26` and `backend/app/Services/Games/RobloxProfileService.php:63-68`. The answer has `id` for the account. The existing driver gives it back as `user_id` (`backend/app/Services/Games/Lookup/RobloxLookupDriver.php:30`). `Verified from repository`

The class says in a comment that Roblox does not publish the age of an account. So our own lookup cannot tell whether an account may receive Robux. Only the quote of Limblox can. `Verified from repository`

## 16. Calls that the design does not use

| Call | Why not |
|---|---|
| `POST /instant/orders` | The direct Instant order. It needs a quote first (`expectedPriceUsd`), takes no `externalId`, and a changed price refuses the order. `POST /orders/smart` gives the same route with a price ceiling and our own reference |
| `GET /instant/stock` | Shows the stock of the whole marketplace. It says nothing about one recipient. The quote does |
| `POST /orders/smart/quote` | A quote for smart orders. `GET /instant/quote` is enough for one route |
| `GET /recipients/{robloxUserId}/eligibility` | Tells which groups can pay a recipient. Only for group payouts |
| `GET /quote`, `POST /orders` | Group payout |
| `GET /gamepass/quote`, `POST /gamepass/orders` | Gamepass |
| `POST /orders/batch-status`, `GET /orders` | Useful for many open orders. The shop has one order per job |
| `GET /orders/{id}/recovery` | Places one safe replacement after a proven failure. Not in the first release |
| `POST /checkout-links` | Limblox takes the payment. Our shop takes the payment itself |
| `POST /gift-cards/batches` | Limblox gift cards, a different product ([02](02-limblox-api-capability-matrix.md), section 5) |
| Everything under `/seller/*` and `/webhooks/*` | For sellers and for webhook management by API. The shop is a buyer and creates its endpoint by hand |

