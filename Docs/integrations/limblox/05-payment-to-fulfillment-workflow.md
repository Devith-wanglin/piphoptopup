# 05 From the payment to the delivery

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

## Summary

The label of each point is in the section that explains it.

- **The payment part does not change.** The customer pays by KHQR, and the existing code confirms the payment and starts the job (sections 2 and 3).
- **The job asks Limblox for the status again after 60 seconds, and at most seven times in 20 minutes.** After that it saves the order for review and asks one last time, because a webhook during the last try was dropped. The status comes only from `GET /orders/{id}` (sections 4 and 6).
- **A delivered order is completed.** A refused order goes to manual review with the reason `supplier_failed`. An unclear order goes to manual review with the reason `delivery_unclear` (sections 4 and 5).
- **Nobody orders twice.** Each order has one idempotency key, and every repeat sends the same key and the same body (sections 3 and 5).
- **Each of the 15 failure cases of the owner's specification has a rule** (section 8).
- **One gap exists today and stays:** nothing finds a paid order whose job got lost (section 9).

Everything about the repository in this document has the label `Verified from repository`. Everything about Limblox has the label `Verified from official Limblox documentation`, and [03](03-limblox-api-specification.md) has the evidence. The rules of this document are a proposal. The parts of the design are in [04](04-roblox-fulfillment-architecture.md).

## 1. The conceptual statuses of the specification and ours

Section 9 of the owner's specification gives a conceptual flow. It asks to map it to the real statuses of the project and not to build a second system. The real statuses are in `backend/app/Enums/OrderStatus.php:9-14`.

| Conceptual status of the specification | Our status | When |
|---|---|---|
| `ORDER_CREATED` | `pending_payment` | The order is saved and the customer sees the QR |
| `WAITING_FOR_PAYMENT` | `pending_payment` | The same status. The order expires after 30 minutes (`backend/app/Services/Orders/OrderService.php:33`), and the QR can end earlier |
| `PAYMENT_CONFIRMED` | `paid` | The gateway answered that the payment is complete |
| `FULFILLMENT_QUEUED` | `paid` | The job is in the queue. Still the same status |
| `SUBMIT_TO_LIMBLOX` | `processing` | The job starts. The claim and the idempotency key are saved, then the request goes out |
| `WAITING_FOR_PROVIDER` | `processing` | Limblox has the order, and the job asks for the status |
| `FULFILLED` | `completed` | `GET /orders/{id}` says `completed` |
| `FAILED / NEEDS_REVIEW` | `manual_review` | A refusal (`failure_reason` `supplier_failed`) or an unclear result (`delivery_unclear`) |

`failed` is not used for a Limblox order. An admin cannot change an order in `failed` any more (`backend/app/Services/Admin/AdminOrderService.php:135-137`). The owner's specification asks for a safe retry or a manual review. So every bad outcome goes to `manual_review`, and the owner decides (O-6).

## 2. The normal case

```mermaid
sequenceDiagram
    actor C as Customer
    participant FE as React shop
    participant OS as OrderService
    participant L as Limblox API
    participant PG as AnajakPay KHQR
    participant PS as PaymentConfirmationService
    participant Q as Queue
    participant J as FulfillOrderJob
    participant D as LimbloxSupplierDriver
    participant DB as orders table
    participant TG as Telegram

    C->>FE: Username and package
    FE->>OS: POST /api/orders
    OS->>OS: Look up the user ID at Roblox
    OS->>D: assertCanDeliver(package, user ID)
    D->>L: GET /balance (kept one minute)
    D->>L: GET /instant/quote
    L-->>D: buyable
    D-->>OS: The package can be delivered
    OS->>DB: Save the order with roblox_user_id
    OS-->>FE: QR and public token
    C->>PG: Pays
    PG->>PS: Webhook (or polling every 10 seconds)
    PS->>PG: Ask whether the payment is complete
    PG-->>PS: Complete
    PS->>DB: Status paid, save the payment (one transaction)
    PS->>Q: Dispatch FulfillOrderJob
    Q->>J: Run
    J->>DB: Status processing
    J->>D: fulfill(order)
    D->>DB: Claim with the idempotency key (UUID v4)
    D->>L: POST /orders/smart (Idempotency-Key)
    L-->>D: 201 with order.id
    D->>DB: fulfillment_ref = order.id
    D-->>J: DeliveryPendingException
    J->>Q: Wait 60 seconds
    Q->>J: Run again
    J->>D: fulfill(order)
    D->>L: GET /orders/{id}
    L-->>D: status completed
    D-->>J: success with the short reference and priceUsd
    J->>DB: Status completed
    J->>TG: DELIVERED
    C->>FE: Opens the order page
    FE->>OS: GET /api/orders/t/{public_token}
    OS-->>FE: completed
```

Times of the normal case:

| Step | Time |
|---|---|
| Payment to job | Seconds. The webhook comes at once, and the check every ten seconds is the fallback |
| Claim and purchase | One request. The job may take 60 seconds for one run (`backend/app/Jobs/FulfillOrderJob.php:32`) |
| The transfer at Limblox | 5 to 60 seconds, as Limblox documents it |
| First read of the status | 60 seconds after the purchase (`backend/app/Jobs/FulfillOrderJob.php:23`) |
| **Payment to "completed" for the customer** | **About one to one and a half minutes** |

So the customer sees the result a little more than one minute after the payment, although the transfer itself takes seconds. The webhook of the second pull request shortens this: an event starts the read of the status at once.

## 3. The uncertain case

```mermaid
sequenceDiagram
    participant J as FulfillOrderJob
    participant D as LimbloxSupplierDriver
    participant DB as orders table
    participant L as Limblox API
    participant A as Admin

    J->>D: fulfill(order)
    D->>DB: Claim with the idempotency key K
    D->>L: POST /orders/smart (Idempotency-Key K)
    L--xD: No answer (timeout)
    D-->>J: Exception (unknown)
    J->>J: Try again after 10 seconds
    J->>D: fulfill(order)
    D->>DB: Claim again: the first try is over, so keep K
    D->>L: POST /orders/smart with the same K and body
    L-->>D: 200 with the order that K has created
    D->>DB: fulfillment_ref = order.id
    D-->>J: DeliveryPendingException
    J->>J: Wait 60 seconds
    J->>D: fulfill(order)
    D->>L: GET /orders/{id}
    L-->>D: status payout_uncertain
    D-->>J: DeliveryPendingException
    Note over J: Seven waits in total, 20 minutes
    J->>DB: Status manual_review, failure_reason delivery_unclear
    J->>A: Telegram: DELIVERY UNCLEAR
```

The rule behind the second picture: after a request without an answer, nobody knows whether Limblox has the order. Only the same key can answer this. With the same key and the same body, Limblox answers the order that the key has created and charges nothing again. `Verified from official Limblox documentation` (guide, section Retries and idempotency)

If no answer comes three times, the job gives up. The claim stays, so the reason is `delivery_unclear`. The admin then reads the order at Limblox by hand (section 12).

## 4. Mapping of the statuses of Limblox

The internal statuses stay as they are. This is the table of the design.

| Limblox `status` | Our order | `failure_reason` | What happens |
|---|---|---|---|
| `awaiting_payment` | Stays `processing` | | The job asks again. The name is misleading: for an API order it means that the Robux are being sent |
| `completed` | `completed` | | `DELIVERED` on Telegram. `fulfillment_attempts.cost_usd` is `priceUsd` of the order |
| `failed` | `manual_review` | `supplier_failed` | `FAILED` on Telegram. The driver removes `fulfillment_supplier` and keeps `fulfillment_ref`, so that the Limblox order can still be found. The error text has the reference, `failureReason` and `refundState`. An Instant Transfer is refunded to our Limblox balance automatically. The admin delivers in another way or pays the customer back |
| `payout_uncertain` | Stays `processing` until the job gives up, then `manual_review` | `delivery_unclear` | Never order again. Limblox says that its staff checks it. No webhook event exists for this status |
| `awaiting_eligibility`, `expired`, `under_paid`, or a value that we do not know | Like `payout_uncertain` | `delivery_unclear` | Not expected for our request, because smart orders never pre-order |

What the guide says about each one (`Verified from official Limblox documentation`, guide section Order statuses):

| `status` | What it means (guide) | Final? (guide) |
|---|---|---|
| `awaiting_payment` | API orders are paid from your balance when they're placed, so this means Limblox is sending the payout. | No |
| `awaiting_eligibility` | Paid pre-order. Waiting for the recipient to join `group` and for Roblox's wait to end. | No |
| `completed` | The Robux were paid out to the recipient. | Yes |
| `failed` | The Robux weren't sent. `failureReason` may say why. | Yes |
| `payout_uncertain` | Limblox can't yet prove whether the payout reached Roblox, and staff are checking. Don't place a replacement order. | Resolved by staff |
| `expired` | The order closed before it was paid. | Yes |
| `under_paid` | Too little was paid. This is for crypto checkout on the website. | Yes |

**`failed` goes to `manual_review`, not to `failed`.** An accepted Topix order that fails gets the final status `failed` today (`backend/app/Services/Orders/FulfillmentService.php:188-215`). For Limblox the design goes another way, for three reasons:

1. The owner's specification (section 9) asks for a safe retry or a manual review when the delivery fails.
2. An admin cannot change an order in `failed` (`backend/app/Services/Admin/AdminOrderService.php:135-137`). In `manual_review` the admin can still mark it completed, after delivering in another way.
3. The refund goes to our balance at Limblox. So the customer must be paid back by us, and an admin should decide this.

The owner decides (O-6).

**`payout_uncertain` has no time limit in the documentation.** `Unresolved / requires provider confirmation` (L-6). The job gives up after 20 minutes and the order waits for an admin.

## 5. Mapping of the answers to the order request

| Answer of `POST /orders/smart` | Meaning | Reaction |
|---|---|---|
| `201`, `200` | Accepted, or the order that this key has created before | Save `order.id`. Then throw `DeliveryPendingException`, so the job asks for the status |
| No answer, `500`, `503`, and `408`, `425` or any other status that is not in this table, whatever its `_tag` says | Nobody knows | Keep the claim. Throw an ordinary exception, so the job repeats after 10 and 30 seconds with the same key and body. After the third exception: `manual_review`, `delivery_unclear`. This includes `500 DatabaseTransactionFailure`, where the documentation contradicts itself (L-15) |
| `409 OrderInProgress`, `429 RateLimited` | Not decided yet, or too many requests | Keep the claim. Throw `DeliveryPendingException`, so the job repeats after at least 60 seconds with the same key and uses up none of its three exceptions |
| `409 IdempotencyConflict`, `409 ResourceConflict`, or a `_tag` that we do not know | The key exists with another body, or nobody knows | Never a refusal: an order may exist. `PermanentSupplierException`. `manual_review`, `delivery_unclear` |
| `402 InsufficientBalance`, `409 PriceAboveMaxRate`, `409 NoEligibleRoute`, `422 OrderRefused`, `404 RecipientNotFound`, `400 InvalidInput` | Nothing was placed | On the first try: remove the claim. `PermanentSupplierException`. `manual_review`, `supplier_failed`. After an earlier try without an answer: keep the claim. `delivery_unclear` |
| `401 Unauthorized`, `403 Forbidden`, `403 InsufficientScope`, `404 OrderNotFound`, `404 ResourceNotFound` | Key, setup or account is wrong | Like the line above. `401` and `403` count with any answer, also one that is not readable, and also send the existing alert `SupplierAccessDenied` |

Why the two groups of refusals exist:

- On the **first try**, a clear refusal means that nobody has the order. The driver removes the claim, exactly like `TopixSupplierDriver::submit()` (`backend/app/Services/Suppliers/TopixSupplierDriver.php:96-103`). Then `failureReason()` gives `supplier_failed` (`backend/app/Services/Orders/FulfillmentService.php:217-224`), and an admin can deliver the order in another way.
- After an **earlier try without an answer**, the first request may have arrived. A refusal for the repeat does not prove that no order exists. So the claim stays, and the reason is `delivery_unclear`.

`Verified from repository` for the lines.

The driver never creates a second key for an order by itself. The call `GET /orders/{id}/recovery` for one safe replacement exists, but it is not used in the first release. `Verified from official Limblox documentation`

## 6. Times and tries

All lines are in `backend/app/Jobs/FulfillOrderJob.php`. `Verified from repository`

| What | Value | Line |
|---|---|---|
| Seconds to wait while the supplier is delivering | 60, 60, 60, 120, 300, 300, 300. That is 20 minutes | 23 |
| Exceptions at most | 3 | 25 |
| Waits and exceptions together at most | 10 | 30 |
| One run may take | 60 seconds | 32 |
| Wait after an exception | 10 and 30 seconds | 37 |

How the tries add up for a Limblox order:

| Situation | What happens | When the order leaves `processing` |
|---|---|---|
| Normal | Purchase, then one wait of 60 seconds, then `completed` | After about 1 to 1.5 minutes |
| Limblox takes longer | Up to seven waits | `completed` when Limblox reports it. After 20 minutes at the latest, then `manual_review` |
| No answer to the purchase | Repeat after 10 and after 30 seconds with the same key | After about 40 seconds, at the latest after the third try |
| `409 OrderInProgress` or `429` | A wait of at least 60 seconds, then the same request | Depends on Limblox |

One rung that is easy to miss: waits and exceptions share one counter (`backend/app/Jobs/FulfillOrderJob.php:30`). Two exceptions and five waits also end the job.

The timeout of one request is 10 seconds (`backend/app/Services/Supplier/SupplierClient.php:63`). A request that buys something may take 25 seconds (`backend/app/Services/Supplier/SupplierClient.php:68`). This is the same as for Topix.

## 7. What a guest sees

The public status of an order is built in `OrderService::findForGuest()` (`backend/app/Services/Orders/OrderService.php:157-193`). `Verified from repository`

| Our status | What the customer reads |
|---|---|
| `pending_payment` | The QR and the time left |
| `paid`, `processing` | The order is open. No reason. `supplier_ref` is there and is empty until the delivery |
| `completed` | `completed`, the short `supplier_ref` (the `reference` of Limblox) and the times |
| `manual_review` | A fixed note: the order is processed by hand. No reason |
| `failed` | The reason `payment_expired` or a fixed note. Not used for a Limblox order |

The customer never sees:

- the `id` of the Limblox order. It stays in `fulfillment_ref`, which only admins see;
- the name of the supplier or a price;
- the reason `delivery_unclear` or `supplier_failed`.

The reason is in the answer only for `failed` (`backend/app/Services/Orders/OrderService.php:185-192`).

## 8. The 15 failure cases of the specification

Section 11 of the owner's specification names 15 cases. Each one has a rule here. "Telegram" means the admin chat that exists today. The lines of the repository have the label `Verified from repository`, and the answers of Limblox have the label `Verified from official Limblox documentation`.

### 8.1 Before the payment

| # | Case | How we notice it | Order status and reason | What the customer sees | What the admin gets | What the admin does |
|---|---|---|---|---|---|---|
| 1 | Invalid API key | `401 Unauthorized`, or `403 Forbidden` and `403 InsufficientScope`. Already before the payment: `GET /balance` fails | No order yet, or `manual_review` with `supplier_failed` | 503 `DELIVERY_UNAVAILABLE` | Alert `SupplierAccessDenied`, at most once an hour (`backend/app/Services/Supplier/SupplierClient.php:332-340`) | Check the key, its scopes and its time in the account at Limblox |
| 2 | Insufficient Limblox balance | Before the payment: the price is above `balanceUsd` or `dailyRemainingUsd`. After the payment: `402 InsufficientBalance`, or `422 OrderRefused` with `insufficient_balance` | Before: no order. After: `manual_review` with `supplier_failed` | Before: 503. After: the note that the order is processed by hand | Before the payment: alert `LowSupplierBalance`, at most once an hour. After the payment: `FAILED` on Telegram | Top up the balance at Limblox. Then deliver the open orders by hand or pay the money back |
| 3 | Invalid or unsupported quantity | `400 InvalidInput`. The amount is under 10 or over 10,000,000 Robux, or not a whole number | `manual_review` with `supplier_failed` | The note of the manual review | `FAILED` on Telegram | Our packages are all between 10 and 5,000 Robux, so this should not happen. Check the SKU of the package |
| 4 | Invalid Roblox account identifier | `404 RecipientNotFound` | `manual_review` with `supplier_failed` | The note of the manual review | `FAILED` on Telegram | Check the username with the customer. The number was saved when the order was created |
| 5 | Quote expired or price changed | `409 PriceAboveMaxRate`, or `422 OrderRefused` with `price_changed` | `manual_review` with `supplier_failed` | The note of the manual review | `FAILED` on Telegram | The price at Limblox is now above what the customer paid. Deliver in another way, or pay the money back |

A quote is not held, so case 5 can happen between the quote and the payment. The price ceiling stops the shop from paying more than the customer paid.

### 8.2 During the purchase

| # | Case | How we notice it | Order status and reason | What the customer sees | What the admin gets | What the admin does |
|---|---|---|---|---|---|---|
| 6 | Provider timeout | No answer in 25 seconds (`backend/app/Services/Supplier/SupplierClient.php:68`) | Stays `processing`. After three tries: `manual_review` with `delivery_unclear` | The order is open | After three tries: `DELIVERY UNCLEAR` on Telegram | Section 12 |
| 7 | Provider rate limit | `429 RateLimited`, with `retryAfterMs` | Stays `processing` | The order is open | Nothing | Nothing. The job waits at least 60 seconds and sends the same request |
| 8 | Provider server error | `500 UnexpectedFailure`, `503 DatabaseUnavailable`, `503 ExternalDependencyUnavailable`, or `500 DatabaseTransactionFailure` | Stays `processing`. After three tries: `manual_review` with `delivery_unclear` | The order is open | After three tries: `DELIVERY UNCLEAR` on Telegram | Section 12 |
| 9 | Rejected order | `409 NoEligibleRoute`, `422 OrderRefused` with another reason, `409 IdempotencyConflict` | `manual_review`. `supplier_failed` for a refusal on the first try, `delivery_unclear` for `IdempotencyConflict` | The note of the manual review | `FAILED` or `DELIVERY UNCLEAR` on Telegram | Read the reason. Deliver in another way, or pay the money back |

### 8.3 After the purchase

| # | Case | How we notice it | Order status and reason | What the customer sees | What the admin gets | What the admin does |
|---|---|---|---|---|---|---|
| 10 | Pending delivery | `GET /orders/{id}` says `awaiting_payment` | Stays `processing` | The order is open | Nothing | Nothing. The job asks again |
| 11 | Failed delivery | `GET /orders/{id}` says `failed` | `manual_review` with `supplier_failed` | The note of the manual review | `FAILED` on Telegram, with the reference and `failureReason` | The money is back in our Limblox balance. Deliver in another way, or pay the customer back |

### 8.4 Webhook (second pull request)

| # | Case | How we notice it | Order status and reason | What the customer sees | What the admin gets | What the admin does |
|---|---|---|---|---|---|---|
| 12 | Invalid webhook signature | The check of the signature fails | Nothing changes | Nothing | A log line. Like the Topix webhook, which logs `topix.webhook.invalid_signature` (`backend/app/Http/Requests/TopixWebhookRequest.php:22-27`) | Nothing, unless it happens often. Then check the secret of the endpoint |
| 13 | Duplicate webhook event | The same `webhook-id`, or the same event for the same order again | Nothing changes, because the order is already settled or the job is already waiting | Nothing | Nothing | Nothing |
| 14 | Out-of-order webhook event | An old event arrives after a new one | Nothing changes. The status in the event is never used | Nothing | Nothing | Nothing |
| 15 | Payment verified but provider outcome unknown | The job used its three exceptions, or the status is `payout_uncertain` after 20 minutes | `manual_review` with `delivery_unclear` | The note of the manual review | `DELIVERY UNCLEAR` on Telegram | Section 12 |

### 8.5 Why cases 13 and 14 are safe

The event is only a hint. The handler never uses the status in the event. It reads `GET /orders/{id}` and uses section 4. So:

- A second event starts a second read of the status. The row lock in `FulfillmentService` (`backend/app/Services/Orders/FulfillmentService.php:333-336`) and the status make the second read harmless: an order that is `completed` stays `completed` (`backend/app/Services/Orders/FulfillmentService.php:312-314`).
- An old event says the same as a new one: read the status. The status at Limblox is the truth.
- An event that is not final, such as `order.created`, never completes an order. When the order was refused at first or is settled already, the admin gets an alert, and the event gets a `500` until the queue has it. The same counts for a message `DELIVERY UNCLEAR` that was lost when the worker gave up, and for two events at the same time.

Two things are open about the delivery of events. `Unresolved / requires provider confirmation` (L-5): the number and the times of the retries, and whether a repeat has a fresh timestamp. Without a fresh timestamp, every repeat after 5 minutes would fail the check of the time.

## 9. Paid orders that stay open

The owner's specification asks for an alert for paid orders that are not resolved. This section names what exists and what is missing.

**What exists today.** `Verified from repository`

| Situation | What finds it |
|---|---|
| An order in `processing` with a Topix order number | `topix:poll-pending` runs every ten seconds (`backend/routes/console.php:15-21`) and asks Topix about the order |
| An order in `processing` with a Limblox order number | The job itself. It asks again seven times in 20 minutes. Then it sets `manual_review` |
| An order whose job ended after three exceptions or seven waits | `FulfillOrderJob::failed()` runs once and sets `manual_review` (`backend/app/Jobs/FulfillOrderJob.php:67-70`) |
| A payment that came late | `payments:poll-pending` runs every ten seconds, and finds payments for up to 24 hours after the QR expired (`backend/app/Services/Payment/PaymentPollingService.php:24`) |

**The gap that exists today for all games.** Nothing looks for:

1. an order that stays in `paid`, for example after a lost queue;
2. an order that stays in `processing` without an order number of the supplier, for example after the job was killed during the request.

The scheduler has two commands, `payments:poll-pending` and `topix:poll-pending` (`backend/routes/console.php:15`). Both select by the supplier or by the payment. Neither one looks for an order that simply stays open.

**What this means for a Limblox order.** If the queue loses the job after the claim and before the request, the order stays in `processing` with `fulfillment_supplier = limblox` and a saved idempotency key. Nobody is told. The customer waits. This is the same for Topix today.

**Proposal.** A small check that runs every few minutes and looks for orders in `paid` or `processing` for longer than 30 minutes. It does not deliver anything. It sends the existing alert `ManualReview` (`backend/app/Enums/AdminAlert.php:9`) with the order number, and an admin starts the job again. Sending the job again is safe: the same key and the same body give the same order at Limblox.

This check is not part of the three pull requests. It helps all games, so it is its own change. The owner decides whether it comes before or after Limblox.

## 10. Logs and redaction

**What the code does today.** `Verified from repository`

- `SupplierClient` never puts a key into an exception, and it replaces the key with `***` in the text of an error (`backend/app/Services/Supplier/SupplierClient.php:21-24`, `:251`).
- Every try of a delivery is written to `fulfillment_attempts` with its error text (`backend/app/Services/Orders/FulfillmentService.php:295-302`). The text starts with `INVALID_KEY`, `OUT_OF_STOCK`, `TIMEOUT` or `UNKNOWN`, so that an admin sees what kind of problem it is.
- The note of an admin is only in the log (`backend/app/Services/Admin/AdminOrderService.php:155-162`).

**Rules for the Limblox driver.** Proposal:

| Rule | Example |
|---|---|
| A log line names the order, not the person | `order_number`, the Limblox reference, the `_tag` of an error |
| Never in a log line | The `Authorization` header, the key, the webhook secret, the `Idempotency-Key`, the public token of an order |
| Not in a log line, if it can be avoided | The Roblox user ID. It is personal data. The order number is enough to find it |
| The error text in `fulfillment_attempts` | Starts with `TIMEOUT`, `INVALID_KEY` or `UNKNOWN`, like today. Then the `_tag`, the `reason` and the two references |
| The text of a failed read | The reference of the Limblox order, so that an admin can look it up |

So our order number and the Limblox order are always together in three places: the columns `fulfillment_request_ref` and `fulfillment_ref` of the order, the rows of `fulfillment_attempts`, and the Telegram messages.

## 11. What Telegram shows

The messages exist today (`backend/app/Jobs/SendOrderTelegramNotificationJob.php:88-136`). `Verified from repository` They need no change for Limblox.

| Message | When, for a Limblox order | What it shows |
|---|---|---|
| `PAID` | The payment is confirmed | Order, package, player, amount, gateway |
| `DELIVERED` | The order is completed | Supplier `limblox` and the Limblox order ID (lines 111 to 117) |
| `FAILED` | A refusal on the first try, or `failed` at Limblox | Supplier, reference, reason and the last error text (lines 119 to 135) |
| `DELIVERY UNCLEAR` | The result is unknown | The same, with the advice to look for the order at the supplier before delivering it or paying the money back |

The advice in `FAILED` depends on the supplier name. With a name, it tells the admin to pay the money back.

## 12. What an admin does with `delivery_unclear`

The order is in `manual_review`. Limblox may have sent the Robux, or may not. The admin must find out before anything else happens.

1. **Read the message.** It shows our order number, the player and the amount. The reference line shows the Limblox order ID, or else our idempotency key.
2. **Never place a new order by hand.** A new key can create a second order, and the customer would get the Robux twice.
3. **Find the order at Limblox.** Sign in and open the list of orders. Look for our order number in the field `externalId`, or for the Roblox user and the amount.
4. **Read the status there.**

| Status at Limblox | What it means | What the admin does |
|---|---|---|
| No order with our number | Limblox has no order | Mark the order `failed` and pay the customer back. If the customer still wants the Robux, they place a new order in the shop, and the shop delivers it |
| `completed` | The customer got the Robux | Mark the order `completed` |
| `failed` | Nothing was sent. The money went back to our balance | Mark the order `failed` and pay the customer back, or deliver in another way |
| `payout_uncertain` | Limblox is still checking | Wait. Do nothing until the status changes |
| `awaiting_payment` | The transfer is on its way | Wait a few minutes, then read the status again |

5. **Settle the order in the admin panel.** The choice and the note of the admin go into the log (`backend/app/Services/Admin/AdminOrderService.php:155-162`). For Robux, the choice `completed` sends nothing. The admin delivers the Robux outside the app first, or pays the customer back.

With the webhook of the second pull request, a late result arrives by itself. For an order in `manual_review` with `delivery_unclear`, the handler reads the status and completes the order, or marks the failure. Then the admin only pays the customer back.

## 13. Finding an order when our reference is lost

`GET /orders` lists our orders at Limblox, newest first. It has no filter by `externalId`. So the admin reads the pages and compares the field `externalId` with our order number. `Verified from official Limblox documentation` ([03](03-limblox-api-specification.md), section 8)

How long Limblox keeps an idempotency key is not documented. `Unresolved / requires provider confirmation` (L-1) Our job repeats for 20 minutes at the most. A longer time matters only if an admin repeats an order by hand much later.

