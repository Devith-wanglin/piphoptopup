# 02 Limblox API capability matrix

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

## Summary

The label of each point is in the section that explains it.

- **The API supports the wanted flow.** A shop takes the payment of its customer, and its server then buys from the balance at Limblox with one call, `POST /orders/smart` (section 1, rows 1, 2, 3, 7, 8 and 10).
- **Instant Transfer is the only way that needs no group and has no pending hold.** The documented time is 5 to 60 seconds (section 2).
- **The API takes only the numeric Roblox user ID,** never the username. Our shop must look the number up at Roblox (section 1, row 8).
- **A purchase cannot be paid twice,** because every order carries an `Idempotency-Key`. How long Limblox keeps a key is not documented (section 1, row 10).
- **No operation cancels an order.** A failed Instant order is refunded to the balance at Limblox, not to the customer (section 1, row 13).
- **The stock of Instant Transfer was small on the day of reading:** 2,450 Robux in the whole marketplace (section 2).
- **Limblox gift cards are not Roblox gift cards.** They cannot replace the gift cards that the shop sells (section 5).
- **Whether Roblox permits this business is not settled.** It is a blocker and is not decided by this matrix (section 4).

## 1. Capability matrix

Each row of the owner's specification, section 6, has one row here. Row 13 has two different answers, so it is split into 13a and 13b. The status Verified supported means that the documentation describes the capability. Nothing was tried with a key, because this phase makes no call to the API.

Each row with the status Verified supported has the label `Verified from official Limblox documentation`. Each text in the last column has the label `Unresolved / requires provider confirmation`. The evidence for each row stands below the table, under the same number.

| # | Capability | Status | Evidence (section 1.1) | Open point |
|---|---|---|---|---|
| 1 | API authentication | Verified supported | 1.1.1 | No limit of a key to certain addresses is documented. The page where a key is created needs a login and was not opened. |
| 2 | Account balance | Verified supported | 1.1.2 | No warning before the balance is empty is documented. Whether unused balance can be paid out is open ([07](07-security-and-compliance-review.md)). |
| 3 | Price quote | Verified supported | 1.1.3 | How long a quoted price can be trusted is not documented. |
| 4 | Instant Transfer | Verified supported | 1.1.4 | What the quote and the order answer for an unfinished age check, and for a child who needs the approval of a parent, is not documented (L-4). The stock was small on the day of reading (section 2). |
| 5 | Group payout | Verified supported | 1.1.5 | The largest order is not given as a number, only as the stock of the group. |
| 6 | Gamepass | Verified supported | 1.1.6 | The customer must create and price a gamepass first. |
| 7 | Order creation | Verified supported | 1.1.7 | `404 OrderNotFound` is listed for all four calls without an explanation (L-23). |
| 8 | Order lookup and status model | Verified supported | 1.1.8 | There is no lookup by `externalId` or by key (L-14). No time limit for `payout_uncertain` is published (L-6). |
| 9 | Webhooks | Verified supported | 1.1.9 | Number and times of the retries, and when an endpoint is switched off, are not documented (L-5). The five order events have no schema in the reference. There is no event for `payout_uncertain`. |
| 10 | Idempotency | Verified supported | 1.1.10 | How long a key is kept is not documented (L-1). Whether a refused request uses up its key is unclear (L-16). |
| 11 | Rate limits | Verified supported | 1.1.11 | Whether the limit can be raised is not documented. |
| 12 | Errors | Verified supported | 1.1.12 | The advice for `500 DatabaseTransactionFailure` contradicts itself (L-15). |
| 13a | Refund of an order that cannot be delivered | Verified supported | 1.1.13 | How fast the refund comes, and when `refundState` stays `none`, is not documented (L-8). |
| 13b | Cancellation of an order | Verified unsupported | 1.1.13 | Whether the staff cancels an order on request is not documented (L-21). |
| 14 | Testing | Verified supported | 1.1.14 | The Sandbox saves nothing, so a repeated key and a webhook cannot be tested there. No scenario exists for `payout_uncertain`, a timeout or a `429`. |

No row has the status Not documented / unresolved as a whole. The open points are details inside capabilities that exist.

### 1.1 Evidence

All of section 1.1: `Verified from official Limblox documentation`.

**1.1.1 API authentication.** The key goes in a header. Guide, section Authentication:

> Send the key as a bearer token with every request

The form is `Authorization: Bearer <key>`. The guide, section Get an API key:

> Live keys start with `sk_` and Sandbox keys with `lmbx_test_`.

The same section has a table of eight scopes. The shop needs two of them: `orders.read` and `orders.write`. Also in that section:

> Keys can expire after 30 days, 90 days or a year, or never.

> Each key can spend up to 100 USD in any 24 hours

The owner can set another cap, from 1 to 10,000 USD, when the key is created or edited (same section).

**1.1.2 Account balance.** `GET /balance` returns `balanceUsd`, `withdrawableBalanceUsd`, `currency` (only `USD`), `dailySpendCapUsd`, `dailySpentUsd` and `dailyRemainingUsd`, all as strings. The reference says:

> An order fits when its price is at most both `balanceUsd` and `dailyRemainingUsd`.

**1.1.3 Price quote.** Four quotes exist: `GET /instant/quote`, `GET /quote`, `GET /gamepass/quote` and `POST /orders/smart/quote`. The reference says of the first:

> Quotes are free and not held.

The Instant quote takes `robux` and `robloxUserId` and returns `kind` `buyable`, `not_eligible` or `unavailable` ([03](03-limblox-api-specification.md), section 4).

**1.1.4 Instant Transfer.** `GET /instant/quote` and `POST /instant/orders`. The direct order takes `robux` (10 to 5,000), `robloxUserId` and `expectedPriceUsd`. Time, from the guide, section Delivery times:

> Instant Transfer, in 5 to 60 seconds.

Condition of the recipient, from https://limblox.com/about:

> Roblox's one-time age check.

**1.1.5 Group payout.** `GET /quote` and `POST /orders`. From 100 Robux. Guide, section Three ways to deliver:

> Must be a member the group can pay. If not, pre-order.

Guide, section The recipient:

> about 3 days for groups with a verified badge and about 14 days for other groups

**1.1.6 Gamepass.** `GET /gamepass/quote` and `POST /gamepass/orders`. From 25 Robux. Guide, section Three ways to deliver:

> Sells a gamepass at `gamepassPriceRobux`.

**1.1.7 Order creation.** `POST /orders/smart`, `POST /instant/orders`, `POST /orders` and `POST /gamepass/orders`. All need the scope `orders.write` and an `Idempotency-Key`. Guide, section Quickstart:

> `201 Created` means a new order.

**1.1.8 Order lookup and status model.** `GET /orders/{id}`, `GET /orders` and `POST /orders/batch-status`. The guide, section Order statuses, describes seven statuses.

**1.1.9 Webhooks.** The reference lists 14 event names for a webhook endpoint. Five are for orders: `order.created`, `order.awaiting_eligibility`, `order.completed`, `order.failed` and `order.refunded`. Guide, section Verify the signature:

> Sign `{webhook-id}.{webhook-timestamp}.{raw body}` with your endpoint's whole signing secret, `whsec_` included, and compare in constant time before you parse the body.

**1.1.10 Idempotency.** Guide, section Retries and idempotency:

> Every order placement needs an `Idempotency-Key` header with a UUID v4, unique to that purchase.

With the same key and the same body, the answer is the same order, with status `200` instead of `201`. Same section:

> Nothing is charged again.

**1.1.11 Rate limits.** Guide, section Rate limits:

> Each key can make 120 reads and 10 writes per minute across buyer, seller and webhook endpoints.

Same section:

> `429 RateLimited`, whose `retryAfterMs` (1,000 to 60,000) says how long to wait

**1.1.12 Errors.** Errors are JSON with `_tag`, `category`, `code`, `detail`, `retryable` and sometimes more. Guide, section Errors:

> Branch on `_tag`, and for `OrderRefused` on `reason` too.

**1.1.13 Refund and cancellation.** Guide, section Order statuses:

> Instant Transfer and Gamepass orders that can't be delivered are refunded to your balance automatically.

The refund goes to the balance at Limblox, never to the customer of the shop. None of the operations of the reference cancels an order. The only cancellation that the documentation mentions is the status `cancelled`, which the guide explains as staff cancelling a pre-order.

**1.1.14 Testing.** Sandbox keys `lmbx_test_…` and the header `x-limblox-sandbox-scenario` with ten scenarios (guide, section Sandbox). The guide says of them:

> Sandbox responses are deterministic, stateless examples.

> Changes, purchases and idempotency records are never saved.

## 2. The three ways to deliver, compared

All rows: `Verified from official Limblox documentation`. The sources are the guide (its sections Three ways to deliver, The recipient, Delivery times and Instant Transfer) and the pages https://limblox.com/resellers, https://limblox.com/funds/instant-transfer, https://limblox.com/help/group-payout-wait, https://limblox.com/sell/selling-lifecycle, https://limblox.com/live and https://limblox.com/robux-price, read on 27 December 2026.

| Question | Instant Transfer | Group payout | Gamepass |
|---|---|---|---|
| How the Robux arrive | "Roblox sends them straight from a seller's account to the recipient." | "A seller's Roblox group pays the recipient." | "A seller's account buys the recipient's gamepass." |
| What the customer needs | "Roblox's one-time age check." No group, no gamepass | "Must be a member the group can pay." | A gamepass of their own, on sale at a given price |
| Wait before the delivery | None. "There's no group to join and no wait." (guide, section Instant Transfer) | "about 3 days for groups with a verified badge and about 14 days for other groups" | None, after the gamepass is ready |
| Documented delivery time | "Instant Transfer, in 5 to 60 seconds." | "Group payout to a recipient the group can pay now, usually in a few minutes." | "Gamepass, usually 5 to 7 days in Pending Robux." |
| Robux arrive as pending | No. The field `robloxPending` is `false` in the official example of `POST /orders/smart` | Possible. "Roblox's own notice shows a hold of up to 10 days" (https://limblox.com/help/group-payout-wait) | Always |
| Smallest order | From 10 Robux in the API. The page for buyers on the website says: "From 100 to 5,000 Robux, as far as sellers' stock goes." (https://limblox.com/funds/instant-transfer) | From 100 Robux | From 25 Robux |
| Largest order | 5,000 Robux per order, and never more than one seller can fill | The stock of the group | One seller's stock |
| Money after a failed delivery | Refund to the balance at Limblox, automatic. The webhook gets `order.refunded` | The order must be claimed on its page at Limblox, within 30 days | Refund to the balance at Limblox, automatic. The webhook gets `order.refunded` |
| Price for 1,000 Robux on 27 December 2026 | "Instant Transfer from $7.50 per 1,000" (https://limblox.com/resellers) | "Group payout from $6.25 per 1,000" (same page) | "Gamepass from $11.07 per 1,000" (same page) |
| Stock on 27 December 2026, 10:35 UTC | "2,450 Robux in stock" (same page) | "91,719 Robux in stock" (same page) | No number published |
| Median delivery time, last 7 days | 8 seconds, 120 orders (https://limblox.com/live) | 3 minutes, 152 orders (same page) | Not listed |
| Needs the session cookie of a seller | Yes. "Setup connects your Roblox account once in Chrome on a computer, with its session cookie and Auto 2FA." (https://limblox.com/sell/selling-lifecycle) | No. "Setup has you invite our payout account to it with a role: no cookie, no password, no Auto 2FA." (same page) | Yes, like Instant Transfer (same page) |

Two more facts about Instant Transfer on that day:

- The page https://limblox.com/sell/instant-transfer says: "Buyers can take up to 2,450 Robux right now. 17 buyers asked for 58,285 Robux in the last 48 hours." So the demand was much larger than the stock. `Verified from official Limblox documentation`
- The price table of https://limblox.com/robux-price shows "No orders" for Instant on 14 of the last 30 days. On the other days, buyers paid between 6.57 and 10.00 USD per 1,000 Robux. The page does not say whether the days without orders had no stock or no buyers. `Verified from official Limblox documentation`

**Proposal:** the shop uses only Instant Transfer in the first release, through `POST /orders/smart` with `allowedRoutes: ["instant"]`. The reasons are in section 4. The owner decides in O-2.

## 3. What a customer needs for Instant Transfer

Limblox names one condition: the age check of Roblox. The pages of Roblox say more. These rules are from Roblox pages, read on 27 December 2026. They have none of the five labels.

| Rule of Roblox | Roblox page |
|---|---|
| "If 18+: The receiver needs to be age checked" | https://devforum.roblox.com/t/disabling-cross-game-sales-of-passes-and-dev-products-and-introducing-the-transfers-api/4618396 |
| "If under 18: They will need a linked parental account and must get parental approval for each transfer." | Same page |
| "we have lowered the minimum age for transfers without parental approval from 18 to 16 in most regions" | https://devforum.roblox.com/t/update-on-roblox-plus-transfers-and-community-gifting/4637912, announcement with an update of 2 June 2026 |
| "A daily limit of 500 Robux max" and "A monthly limit of 1000 Robux max" | https://about.roblox.com/parental-controls |
| "users with 2-Step Verification enabled and accounts in good standing will become eligible for higher transfer limits: 5,000 Robux per day and 10,000 Robux per month" | https://devforum.roblox.com/t/update-on-roblox-plus-transfers-and-community-gifting/4637912, announcement with an update of 20 May 2026 |
| "The transfer is held while they complete age/parent checks; if not completed within 7 days, the transfer is canceled and reversed and Robux is returned to the sender." | https://devforum.roblox.com/t/disabling-cross-game-sales-of-passes-and-dev-products-and-introducing-the-transfers-api/4618396 |

- The two limits are the same numbers that our page shows today as rules of Topix (`frontend/src/locales/km.js:136-137`). `Verified from repository`
- Whether these limits also count for the person who receives is not clear from the pages. Limblox describes one of them in the guide, section Instant Transfer:

> `receive_limit_exceeded` (Roblox's monthly limit, or a refusal that holds for at least an hour and until the next 00:00 UTC)

  `Verified from official Limblox documentation`
- What `GET /instant/quote` answers for a child who needs the approval of a parent is not documented. `Unresolved / requires provider confirmation` (L-4)
- A transfer that Roblox holds for up to seven days could become an order with the status `payout_uncertain`. `Assumption`

## 4. The delivery-method decision

The owner's specification asks for five checks before a method is recommended (section 6). This is a proposal, not a decision.

| Check | Result |
|---|---|
| 1. The documentation and reseller terms of Limblox | The API documents all three ways. Instant Transfer is the only one where a new customer waits neither before nor after the delivery, and the only one that is refunded automatically after a failure. |
| 2. The requirements of the customer | The customer pays in the shop and should get the Robux without doing anything at Roblox. Only Instant Transfer needs nothing but an account that can receive a transfer. |
| 3. The market and account of the owner | `Unresolved / requires provider confirmation`. No Limblox page mentions Cambodia, and the shop has no account yet (B-2, B-4). |
| 4. The terms and restrictions of Roblox | `Unresolved / requires provider confirmation`. The Community Standards of Roblox name third-party services for buying and selling Robux as a reason for moderation (B-1). Details are in [07](07-security-and-compliance-review.md). |
| 5. A safe integration through the documented API | Yes for the technical part. One call places the order, a key stops a double purchase, and a quote checks the recipient before the payment. The stock is small (B-3). |

**Proposal:** Instant Transfer only, in the first release.

- It fits a shop where the customer pays and receives within minutes better than the other two ways. A group needs a membership of 3 to 14 days, and a gamepass needs work by the customer and stays pending for days.
- A failed Instant order gives the money back to our balance without our doing.

The limits of this choice:

1. **Stock.** Limblox itself says: "Instant Transfer is best for orders up to 400 Robux; use Group Payout or Gamepass for 1,000+ Robux bulk orders." (https://limblox.com/resellers). On the day of reading, the stock was 2,450 Robux. The owner decides which packages stay on sale (O-3).
2. **Accounts.** Customers without the age check cannot receive Robux this way, and younger customers probably need a parent (L-4).
3. **Price.** Instant Transfer costs 7.50 USD per 1,000 Robux. That is the same as Topix today, read from the owner's development database on 27 December 2026. `Owner-provided context`
4. **How the Robux are supplied.** Instant Transfer works only because sellers give Limblox their Roblox session cookie and 2-step key. The privacy policy of Limblox says: "Sellers who connect an account give us a Roblox session cookie and, if they enable Auto 2FA, its secret." (https://limblox.com/policy) A group payout works without them. The owner decides whether this is acceptable (B-6, O-10).

Limblox is a third-party marketplace. The footer of every page says: "Limblox is not affiliated with Roblox." That an API exists does not mean that Roblox permits the resale. That question is a blocker (B-1), and [07](07-security-and-compliance-review.md) has the details.

## 5. Limblox gift cards are not Roblox gift cards

The shop sells two kinds of gift cards today: a Roblox gift card in Robux (`RBX-PIN-1000 Robux`, bought from Topix) and a gift card in USD (`RBX-PIN-10`, from our own stock). The customer redeems both at roblox.com.

Limblox sells a different product through `POST /gift-cards/batches`:

- "Each code adds Limblox wallet balance to spend on Robux. It is a Limblox code, not an official Roblox PIN." (https://limblox.com/developers)
- The customer redeems such a code on limblox.com. The link is `https://limblox.com/redeem?code=<CODE>`. The guide, section Sell gift cards from your own store, says of that link:

  > returns them to the Robux checkout they started

  The customer then buys Robux at Limblox.
- The guide says in that section: "A batch starts at $50 of codes." The discount is 2 percent from 100 USD and 3 percent from 500 USD of codes.
- Balance from redeemed gift cards "can't be withdrawn" (https://limblox.com/help).

All rows: `Verified from official Limblox documentation`.

So a Limblox gift card cannot replace a Roblox gift card. The customer would get balance at Limblox, not at Roblox.

**Proposal:** gift cards in Robux stay on Topix, and gift cards in USD stay in our own stock. Only Robux Send moves to Limblox. The owner decides in O-1.

## 6. What this matrix does not answer

- Whether Roblox permits that a shop sells Robux this way. See [07](07-security-and-compliance-review.md). `Unresolved / requires provider confirmation`
- Whether Limblox accepts a shop in Cambodia. `Unresolved / requires provider confirmation`
- How reliable the Instant stock is over time. One day was read. `Unresolved / requires provider confirmation`
- Whether the API works as documented. No call was made in this phase. `Assumption`

The full list of open points is in [10](10-unresolved-questions-and-risks.md). The exact fields of the calls that the design uses are in [03](03-limblox-api-specification.md).
