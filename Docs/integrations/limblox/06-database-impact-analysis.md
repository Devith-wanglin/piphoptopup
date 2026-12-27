# 06 Database impact analysis

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

This document answers section 10 of the owner's specification (`Docs/LIMBLOX_INTEGRATION_SPEC.md`). The design is in [04](04-roblox-fulfillment-architecture.md), and the path of an order is in [05](05-payment-to-fulfillment-workflow.md).

## Summary

- The database needs one change: a new column `roblox_user_id` in the table `orders`. The column may be empty, so no old row changes.
- The reason: Limblox only accepts the numeric user ID of Roblox. We look this number up for every Robux order, but today we only save the username.
- Everything else already has a place: the supplier name, the order number of the supplier, our own request number, the status, the times and the failed tries.
- Old Topix orders keep their data and stay readable. Nothing is moved, renamed or deleted.
- A table for webhook events, a column for the number of Robux, a column for the price quote and a new index are not needed now. Section 5 says for each of them what would change this.
- The daily profit report keeps working with the planned cost. The real price of a Limblox order can be different. The owner decides whether the report must use the real price (O-8).
- The change can be undone. But the normal way back to Topix is a setting, and it needs no change of the database.

## 1. What the database stores today

Section 10 of the specification asks how the application stores nine things. All answers in this table have the label `Verified from repository`. Section 1.1 has the places in the code.

| Question | Where it is stored | Enough for Limblox? |
|---|---|---|
| Game and product identifiers | `games.slug` and `packages.primary_sku`. An order points to both with `game_id` and `package_id`. The database refuses to delete a game or a package that has orders. | Yes |
| Roblox packages and quantities | One row in `packages` for each size, with `name`, `cost_price` and `sell_price`. The number of Robux is only a part of the SKU, for example `robux_viaid:1000`. | Yes, see section 5.2 |
| Roblox username and user ID | `orders.player_id` has the username, and `orders.player_name` has the display name. The numeric user ID is looked up, but it is not saved. | **No** |
| Internal order IDs | `orders.id`, `orders.order_number` (unique) and `orders.public_token` (unique and secret). | Yes |
| Payment references and status | The table `transactions` with the unique column `external_ref`. On the order: `payment_method`, `payment_ref` (unique), `paid_at`, `expires_at` and two columns for a wrong amount. | Yes |
| References of Topix | `orders.fulfillment_request_ref` (our number for the request, unique), `orders.fulfillment_ref` (the order number of Topix) and `orders.supplier_ref` (the number that a customer may see). | Yes. No column has the name Topix |
| Order status at the supplier | Not stored as a word of the supplier. We translate it into `orders.status` and `orders.failure_reason`. The word of Topix goes to the log. | Yes |
| Tries and errors | The table `fulfillment_attempts` has the result, the error text, the cost, the supplier reference and the time. It has no supplier name. | Yes, see section 5.4 |
| Webhook events and their status | Not stored. A webhook of Topix leaves a log line and the changed order. | Yes, see section 5.1 |

### 1.1 Where this is in the code

All rows have the label `Verified from repository`.

| What | Place |
|---|---|
| Table `games` | `backend/database/migrations/2026_12_22_170100_create_games_table.php:15` |
| Table `packages`, SKU and prices | `backend/database/migrations/2026_12_22_170200_create_packages_table.php:17-21` |
| Table `orders`, first version | `backend/database/migrations/2026_12_22_170300_create_orders_table.php:13-38` |
| Planned cost, expiry, reason of a failure | `backend/database/migrations/2026_12_22_180000_add_payment_and_cost_columns_to_orders_table.php:14-18` |
| Table `transactions` | `backend/database/migrations/2026_12_22_170400_create_transactions_table.php:15-22` |
| Table `fulfillment_attempts` | `backend/database/migrations/2026_12_23_120100_create_fulfillment_attempts_table.php:15-20` |
| Supplier name and order number of the supplier | `backend/database/migrations/2026_12_23_120200_add_fulfillment_columns_to_orders_table.php:16-18` |
| Our number for the request | `backend/database/migrations/2026_12_24_100000_add_fulfillment_request_ref_to_orders_table.php:15` |
| Our number at the payment gateway | `backend/database/migrations/2026_12_26_100000_add_payment_ref_to_orders_table.php:18` |
| The lookup returns the numeric user ID | `backend/app/Services/Games/RobloxProfileService.php:101` |
| The order keeps only the username and the display name | `backend/app/Services/Orders/OrderService.php:222-224` |
| The word of Topix goes to the log | `backend/app/Services/Suppliers/TopixOrderService.php:122-128` |

## 2. The seven possible requirements

The specification asks for new storage only where it is missing. The column "Today" has the label `Verified from repository`. The last column is our proposal.

| Requirement | Today | New storage? |
|---|---|---|
| Name of the supplier for each order | `orders.fulfillment_supplier`. It is saved before the first request, and it stays after the delivery. | No |
| Order number of the supplier | `orders.fulfillment_ref`, up to 255 characters. | No |
| Number of Robux | In the SKU of the package. | Not now, section 5.2 |
| Quote or price | `orders.cost_price_snapshot` has our planned cost at the time of the order. `fulfillment_attempts.cost_usd` has a place for the real price. | Not now, section 5.3 |
| Status and times | `orders.status`, `orders.failure_reason`, `orders.paid_at`, `orders.completed_at`, and the time of every row in `fulfillment_attempts`. | No |
| Tries | One row in `fulfillment_attempts` for every failed or successful try. The counter of a running job belongs to the queue. | No |
| Numbers of webhook events | Not stored. | Not now, section 5.1 |

An order ID of Limblox has at most 255 characters (`GET /orders/{id}`, field `id`), so it always fits into `fulfillment_ref`. Label: `Verified from official Limblox documentation`.

So the only thing that is really missing is the numeric Roblox user ID.

## 3. Proposal: one new column

### 3.1 The column

| Property | Proposal |
|---|---|
| Name | `orders.roblox_user_id` |
| Type | unsigned big integer, may be empty, no default value, no index |
| Written by | `OrderService`, when it creates a Robux Send order. The number comes from the lookup that our own server makes, never from the browser |
| Read by | `LimbloxSupplierDriver`, which sends it as `robloxUserId` |
| Changed later | Never |

### 3.2 Why it is needed

- **Limblox takes only the number.** The guide says: "`robloxUserId` is the numeric Roblox user ID, not the username." (https://limblox.com/api, section "The recipient"). Label: `Verified from official Limblox documentation`.
- **We already have the number.** The server looks up every Roblox account again when it creates the order, and the answer has the field `user_id`. `OrderService` then keeps only two other fields (section 1.1). Label: `Verified from repository`.
- **A second lookup after the payment would be a risk.** Roblox may not answer at that moment, and then a paid order waits for no good reason. An account can also change its username. Our own code says that Roblox knows the previous names of an account (`backend/app/Services/Games/RobloxProfileService.php:40-41`). So the number that the customer has confirmed before the payment must be saved. Label: `Verified from repository`.

### 3.3 Why not an existing column

All facts in this section have the label `Verified from repository`.

- **Not `player_id`.** The order page, the admin pages and the Telegram messages show it as the username. Topix needs the username for the delivery.
- **Not `zone_id`.** The admin page would show the number as the zone of the player. After a way back to Topix, the Topix driver would send it as the game server (`backend/app/Services/Suppliers/TopixSupplierDriver.php:88-95`).

### 3.4 Why a big integer

Limblox accepts user IDs up to 9007199254740991 (`POST /orders/smart`, field `robloxUserId`). A normal integer column ends at about 4.3 billion. Label: `Verified from official Limblox documentation`.

### 3.5 Which orders have the number

| Order | `roblox_user_id` |
|---|---|
| New Robux Send order, with any supplier | The number. So an order that was created shortly before the switch has it too |
| Robux Send order from before this change | Empty |
| Gift card | Empty. Today the username of a gift card order is not looked up at all (`backend/app/Services/Orders/OrderService.php:216-219`) |
| Mobile Legends, Free Fire | Empty |

An order without the number is never sent to Limblox. It goes to manual review.

With `ROBLOX_LOOKUP_DRIVER=mock`, the number is invented (`backend/app/Services/Games/Lookup/MockRobloxDriver.php:29`). So the design refuses to buy with a live key while the lookup is the mock. Label: `Verified from repository`.

### 3.6 Who can see the number

The number is not a secret. Our server reads it from the public profile at Roblox, without a key or a login (`backend/app/Services/Games/RobloxProfileService.php:16`). Still, no answer of our API contains it by itself, because both services list the fields of an order one by one (`backend/app/Services/Orders/OrderService.php:282-296`, `backend/app/Services/Admin/AdminOrderService.php:74-113`). Label: `Verified from repository`.

## 4. What a Limblox order writes into the existing columns

The columns and the Topix values have the label `Verified from repository`. The Limblox values are our proposal.

| Column | Topix order today | Limblox order (proposal) |
|---|---|---|
| `fulfillment_supplier` | `topix` | `limblox` |
| `fulfillment_request_ref` | A prefix, our order number and 12 characters of a hash | A random UUID version 4. Limblox gets it as `Idempotency-Key` |
| `fulfillment_ref` | The order number of Topix | The field `order.id` of Limblox |
| `supplier_ref` | The same value as `fulfillment_ref` | The short field `order.reference`, because customers can see this column (L-9) |
| `fulfillment_method` | `api_direct` | `api_direct` |
| `cost_price_snapshot` | The planned cost of the package | The planned cost of the package |
| `fulfillment_attempts.cost_usd` | The planned cost again | The real price, field `priceUsd` |

Three details matter:

1. **The key is saved before the request.** The guide demands it: "Store it with your own order record before you send the request." Our code can already save the supplier name and the request number in one step (`backend/app/Services/Supplier/SupplierClient.php:144-158`). Label: `Verified from official Limblox documentation`.
2. **The key can never belong to two orders.** The column `fulfillment_request_ref` is unique for all suppliers together, and a UUID has 36 characters, while the column takes 100. Label: `Verified from repository`.
3. **The price fits.** The total is rounded to cents: "The ceiling applies to USD per 1,000 Robux before rounding the total to cents." Our column has two decimals. How a very small order is rounded is still open (L-12). Label: `Verified from official Limblox documentation`.

## 5. Ideas that are not needed now

Every new table or column needs code, tests and care for many years. So the proposal leaves out everything that has no use today. Each section ends with the condition that would change this.

### 5.1 A table for webhook events

A webhook event is only a hint for us. The handler finds the order and then reads the real status with `GET /orders/{id}`. So a repeated, late or old event leads to the same result as the first one.

A second delivery or a second completion is not possible either. Every step locks the row of the order and checks its status first (`backend/app/Services/Orders/FulfillmentService.php:141-146` and `backend/app/Services/Orders/FulfillmentService.php:309-314`). Label: `Verified from repository`.

The guide of Limblox recommends to remember the number of each delivery: "Retries of one delivery keep its `webhook-id` header, so skip an ID you already handled." We reach the same goal without a table. A table can even do harm: when the number is saved and the work then breaks off, the repeated event would be skipped. Label: `Verified from official Limblox documentation`.

The log line of an event has its number, so an admin can still find it.

**This changes when** an event starts something that is not safe to repeat, for example an automatic refund to a customer, or when the owner needs a list of events for an audit.

### 5.2 A column for the number of Robux

The order points to its package, and the SKU of the package has the number. One trap comes with this: an admin can edit the SKU of a package (`backend/app/Services/Admin/AdminPackageService.php:103-111`), and an order has no copy of it. The name of the package on old orders would also change. This is the same today with Topix. Label: `Verified from repository`.

With Limblox, a changed SKU between two tries of one order would change the request. Limblox then answers `409 IdempotencyConflict`, and the order goes to manual review. Nothing is delivered twice, but a person has to look at it.

**The rule for admins:** never change the SKU of an existing package. Create a new package and switch the old one off.

**This changes when** customers may type a free amount, or when admins must be able to change the size of a package. Then the order needs its own column for the amount.

### 5.3 A column for the quote or the price limit

- A quote is not a promise. The guide says: "Quotes are free and not held." So a saved quote gives us no right to its price. Label: `Verified from official Limblox documentation`.
- The highest price that we accept is not a setting. It is always the amount that the customer pays, divided by the number of Robux, times 1000. Both values are known from the order, so nobody has to save the result.
- The real price of a delivered order is saved in `fulfillment_attempts.cost_usd`.

**This changes when** the shop wants to compare the quote with the final price, or when the price limit no longer comes from the order itself.

### 5.4 The supplier name in `fulfillment_attempts`

An order is only ever sent to one supplier. Two places refuse a second one (`backend/app/Services/Supplier/SmileOneService.php:67-70` and `backend/app/Services/Supplier/SupplierClient.php:151-155`). Label: `Verified from repository`.

There is one special case. When Limblox refuses an order or reports it as failed, the driver removes `fulfillment_supplier` from the order. So the error text of the try must name Limblox and the reference.

**This changes when** an order may go to a second supplier after a clear refusal.

### 5.5 An index on `fulfillment_ref`

The webhook handler searches for the order with the ID of Limblox. The column `fulfillment_ref` has no index, so MySQL reads the whole table for every event. The indexed column `fulfillment_request_ref` cannot help: the event has neither our `Idempotency-Key` nor our `externalId` (guide, section "Order webhooks"). Label: `Verified from official Limblox documentation`.

With a few thousand orders, such a search takes only some milliseconds. Label: `Assumption`.

The signature is checked before the search, so a stranger cannot start it.

**This changes when** the table has about 100,000 orders or the slow query log of MySQL shows this search. Then a small second migration adds the index.

### 5.6 A column for the status word of Limblox

`GET /orders/{id}` gives the current word at any time, together with `failureReason` and `refundState`. For a failed order, the error text of the try keeps all three.

**This changes when** admins need to filter the list of orders by a word of Limblox.

## 6. Is the change of the database safe?

### 6.1 The way forward

- The migration adds one column that may be empty. It reads and changes no row. MySQL 8 can do this at once, without copying the table. We have not measured it here. Label: `Assumption`.
- Development, GitHub and production all use the image `mysql:8.0` (`docker/docker-compose.yml:103`, `.github/workflows/backend.yml:24`, `docker/docker-compose.prod.yml:101`). Label: `Verified from repository`.
- The tests run on SQLite in memory (`backend/phpunit.xml:26-27`). They run all migrations, so a mistake in the new one fails at once. Label: `Verified from repository`.

### 6.2 The order of the steps

**First the migration, then the new code.** The new code writes the column. Without the column, every new Robux order would end with an error. The deployment guide already has this order: it runs `migrate --force` before it starts the new containers (`Docs/DEPLOYMENT.md:334-335`). Label: `Verified from repository`.

The old code works with the new column, because it does not know it and the column may be empty. So nothing breaks in the minutes between the two steps.

### 6.3 The way back

| Step | What happens to the database | When |
|---|---|---|
| 1. Go back to Topix by setting | Nothing. The column stays and is filled for new orders | The normal way back, see [09](09-topix-to-limblox-migration-plan.md) |
| 2. Go back to the old code | Nothing. The old code ignores the column. This is what the deployment guide asks for (`Docs/DEPLOYMENT.md:341`) | Only when the new code has a serious mistake |
| 3. Remove the column | The saved user IDs are lost. Nothing else changes | Practically never. Only after step 2, and only when no Limblox order is open |

Two warnings for step 3:

- The normal rollback command removes all migrations of the last run, and not only one. So the command needs `--step=1`, and a backup comes first.
- GitHub runs the migrations only forward (`.github/workflows/backend.yml:69-70`). So the way back must be tried once by hand on MySQL, as described in [08](08-testing-and-regression-plan.md). Label: `Verified from repository`.

An empty column costs nothing. The recommendation is to leave it, also after a way back.

## 7. Old orders and open orders

| Group of orders | What happens | Label |
|---|---|---|
| Finished Topix orders | They keep every value. The guest page and the admin page read them as before, because no field changes its meaning | `Verified from repository` |
| Orders that Topix has accepted and not finished | The check for Topix orders and the Topix webhook finish them. The check selects by `fulfillment_supplier` on the order, and the webhook by our request number. Neither reads the setting (`backend/app/Services/Suppliers/TopixOrderService.php:57` and `backend/app/Services/Suppliers/TopixOrderService.php:141-144`) | `Verified from repository` |
| Unpaid Robux orders from before the migration | They have no user ID. When one of them is paid after the switch, it goes to manual review and not to Limblox | Proposal, follows from section 3.5 |
| All Robux Send orders until today | Two orders were created, and both expired without a payment. No gift card in Robux was sold. Read from the owner's development database on 27 December 2026 | `Owner-provided context` |

**No numbers are filled in later for old orders.** Nobody needs them, because Topix works with the username. A lookup today could also find another account than the one from the day of the order.

**No old column is specific to Topix.** So the specification's question about a safe way for such fields has a simple answer: nothing has to be moved.

Two values in the table `packages` change by hand at the switch, without a migration: the planned cost of the Robux packages, and which sizes are on sale (O-3). The steps are in [09](09-topix-to-limblox-migration-plan.md).

## 8. What the rows look like

All values are examples. The ID, the reference and the price of the Limblox order come from the official example of `POST /orders/smart`.

### 8.1 A delivered order

| Column | Topix | Limblox |
|---|---|---|
| `orders.order_number` | `TKH-20261227-0001` | `TKH-20261227-0002` |
| `orders.player_id` | `ExamplePlayer` | `ExamplePlayer` |
| `orders.roblox_user_id` | empty (old order) | `1234567` |
| `orders.amount_usd` | `0.83` | `0.83` |
| `orders.cost_price_snapshot` | `0.75` | `0.75` |
| `orders.status` | `completed` | `completed` |
| `orders.fulfillment_supplier` | `topix` | `limblox` |
| `orders.fulfillment_request_ref` | `TOPUKH-TKH-20261227-0001-<12 characters>` | `<UUID version 4>` |
| `orders.fulfillment_ref` | `<order number of Topix>` | `k5j9h3g7f1d4s8a2p6o0i4uy` |
| `orders.supplier_ref` | `<order number of Topix>` | `K5J9H3G7` |
| `fulfillment_attempts.status` | `success` | `success` |
| `fulfillment_attempts.cost_usd` | `0.75` | `0.58` |
| `fulfillment_attempts.supplier_ref` | `<order number of Topix>` | `K5J9H3G7` |

### 8.2 Limblox orders that are not delivered

The columns are the existing ones. The table shows the proposal from [05](05-payment-to-fulfillment-workflow.md) as rows.

| Case | `status` | `failure_reason` | `fulfillment_supplier` | `fulfillment_ref` | Rows in `fulfillment_attempts` |
|---|---|---|---|---|---|
| Limblox is sending the Robux | `processing` | empty | `limblox` | the ID | none yet |
| Limblox refused the first request | `manual_review` | `supplier_failed` | empty | empty | one `failed` with the reason |
| Limblox accepted the order and then reports `failed` | `manual_review` | `supplier_failed` | empty | the ID | one `failed` with the reference, `failureReason` and `refundState` |
| No answer to three requests | `manual_review` | `delivery_unclear` | `limblox` | empty | three `failed` |
| `payout_uncertain` until the job gives up | `manual_review` | `delivery_unclear` | `limblox` | the ID | one `failed`, written at the end |
| The same order, and later a webhook brings the result `failed` | `manual_review` | `supplier_failed` | `limblox` | the ID | one more `failed` |
| The order has no user ID | `manual_review` | `supplier_failed` | empty | empty | one `failed` with the reason |

How to read such an order: the reason `delivery_unclear` means that Limblox has the order or may have it. Then nobody may deliver it in another way before Limblox has given a clear answer. This rule is the same as for Topix today (`backend/app/Services/Orders/FulfillmentService.php:30-33`). Label: `Verified from repository`.

After a refusal, the UUID stays in `fulfillment_request_ref`. That is harmless. The order is not sent again by itself, and admins have no button for a new try.

## 9. The profit report (O-8)

### 9.1 How it works today

The profit is the amount that the customer paid minus `cost_price_snapshot` (`backend/app/Services/Orders/OrderProfitService.php:18-26`). The daily report and the admin pages use the same rule (`backend/app/Services/Admin/DailyReportService.php:58-69`). The column `fulfillment_attempts.cost_usd` is not a part of it. The admin page of an order shows both numbers: the planned cost (`frontend/src/pages/Admin/OrderDetailPage.jsx:86`) and the cost of each try (`frontend/src/pages/Admin/AttemptTable.jsx:25`). Label: `Verified from repository`.

### 9.2 What Limblox changes

The planned cost can already be old today, because Topix changes its prices three times a day (`backend/app/Services/Suppliers/TopixCatalog.php:38-41`) and our packages keep the old cost. Label: `Verified from repository`.

At Limblox the price moves more. In the last 30 days, buyers paid between 6.57 and 10.00 USD per 1,000 Robux for Instant Transfer, and 8.00 USD on 27 December (https://limblox.com/robux-price). Label: `Verified from official Limblox documentation`.

Our planned cost is 7.50 USD for 1,000 Robux, and our sell price is 8.25 USD. Read from the owner's development database on 27 December 2026. Label: `Owner-provided context`.

So at a price of 8.00 USD, the report would show a profit of 0.75 USD, but the real profit would be 0.25 USD. The loss has a limit: the order request has a highest price, and it is never above the amount that the customer pays. In the worst case, an order brings no profit, and any fee of the payment gateway is our loss.

### 9.3 The two choices

| Choice | What it needs | Good | Bad |
|---|---|---|---|
| **A. Planned cost, as today** (recommended for the start) | Nothing in the code. The owner looks at the prices from time to time and updates `cost_price` | No risk for the other games. The admin page of an order already shows both numbers | The report is only as good as the planned cost |
| **B. Real price of each order** | A change in `OrderProfitService` and in the daily report. No new column | Exact numbers | Touches code that all games share |

**A trap for choice B.** The row with the result `success` is written before the order is locked (`backend/app/Services/Orders/FulfillmentService.php:278` comes before `backend/app/Services/Orders/FulfillmentService.php:310`). When two jobs for the same order run at the same moment, two `success` rows can appear for one delivery. The Robux are still sent only once, because both jobs ask about the same Limblox order. So a report must read one row for each order. It must never add up all rows. Label: `Verified from repository`.

With the webhook, two jobs at the same moment become more likely than today.

## 10. What must never be in the database

| Data | State | Label |
|---|---|---|
| API key and webhook secret of Limblox | Only in the settings of the server. No column, no admin form | Proposal |
| Roblox password, session cookie, 2-step code | We never ask for them. The order form accepts only the game, the package, the username and the confirmation of the age (`backend/app/Http/Requests/CreateOrderRequest.php:18-33`) | `Verified from repository` |
| The complete answer of Limblox | Only the ID, the reference, the price and the known fields of an error are kept | Proposal |
| The complete webhook event | Not kept, see section 5.1 | Proposal |

Laravel also has a table `failed_jobs`, and it keeps the text of an error with its technical details (`backend/database/migrations/0001_01_01_000002_create_jobs_table.php:37-45`). PHP can write the arguments of functions into these details. So the existing rule must also hold for Limblox: read a key where it is needed, and never pass it on as an argument (`backend/app/Services/Supplier/SupplierClient.php:26-27`). A test for this exists for The Nexus and must exist for Limblox too. Label: `Verified from repository`.

## 11. Open points

| Number | Question | Effect on the database |
|---|---|---|
| O-6 | Does a delivery that Limblox reports as `failed` go to manual review or to the final status `failed`? | None. Only another value in an existing column |
| O-7 | Is the webhook a part of the first release? | None. It needs no table |
| O-8 | Which cost does the profit report use? | None for both choices |
| L-9 | Is the order ID of Limblox a secret? | Decides whether it may ever be in `supplier_ref`. The proposal already avoids this |
| L-12 | How is a small order rounded? | Decides how exact `cost_usd` is |
| L-14 | Can an order be found by `externalId`? | Would help when we have no ID of Limblox. No new column |

The full list is in [10](10-unresolved-questions-and-risks.md).
