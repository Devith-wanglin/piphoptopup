# 01 How Roblox orders work today (Topix)

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

## Summary

The label of each point is in the section that explains it.

- **Roblox cannot change its supplier alone today.** One setting, `SUPPLIER_DRIVER`, chooses the supplier for Mobile Legends, Free Fire and Robux Send together. One class reads it in two lines, and both lines must learn a choice per game (section 1).
- **Roblox has two products.** Robux Send goes to the account of the customer. A gift card is a code. Gift cards in Robux are always bought from Topix, whatever the settings say (section 3).
- **An order does not keep the numeric Roblox user ID.** The server knows this number during the account check and then drops it. Limblox needs it (section 6).
- **Most of the engine can stay.** The payment part, the delivery job, the protection against a double delivery, manual review and the Telegram messages do not depend on Topix (sections 7 to 9).
- **The shop never guesses.** When the supplier does not answer, the shop repeats the same request with the same reference. After the third try without an answer, a person decides (section 7).
- **An admin cannot send an order again.** For an order in manual review, the admin pages only have "completed" and "failed" (section 7).
- **Robux Send was never proven with a real order,** not with Topix either (section 14).

## 1. Can Roblox use another supplier than the other games today?

**No.** All findings in this section: `Verified from repository`.

`SUPPLIER_DRIVER` is one setting for all top-ups (`backend/config/services.php:53-56`). The class `SmileOneService` turns this setting into a supplier class. It reads the setting in two lines, and neither line looks at the game:

| Line | Method | What it does with the setting |
|---|---|---|
| `backend/app/Services/Supplier/SmileOneService.php:88` | `driverFor()` | Chooses the supplier class for a package |
| `backend/app/Services/Supplier/SmileOneService.php:65` | `fulfill()` | Compares the setting with the supplier that is already saved with the order, and refuses when they differ (lines 67 to 70) |

The game only matters after the choice. A list says which games each supplier can deliver, and every other game is refused (lines 37 to 41 and 100 to 102 of the same file).

This has two results:

1. **`SUPPLIER_DRIVER` must not change for Roblox.** If it named a supplier that only sells Robux, every order for Mobile Legends and Free Fire would be refused before the payment.
2. **A choice per game must be used in both lines.** The delivery job calls `fulfill()` again when it asks about a running order. Suppose that line 88 chose Limblox for Roblox, and line 65 still said `topix`. Then the second call would find `limblox` in the order, would think that another supplier has it, and would stop. The order would end in manual review, although the Robux may have arrived.

Three related choices do not go through these two lines:

| Choice | How it works today | Where |
|---|---|---|
| Gift cards | They never reach `SmileOneService`. A gift card in Robux goes to Topix because of its SKU | `backend/app/Services/Orders/FulfillmentService.php:252-256`, `backend/app/Services/Supplier/RobloxPinDriver.php:182-184` |
| Account check | There is already one setting per game, such as `ROBLOX_LOOKUP_DRIVER` | `backend/app/Services/Games/PlayerLookupService.php:37` |
| Supplier name after a mock delivery | The mock saves no supplier name, so the global setting is written into the order | `backend/app/Services/Orders/FulfillmentService.php:289-290` |

## 2. Names that can confuse

All rows: `Verified from repository`.

| Word | What it is in the repository |
|---|---|
| `TopixDriver` | No class has this name. The driver is `TopixSupplierDriver` (`backend/app/Services/Suppliers/TopixSupplierDriver.php:28`) |
| `SmileOneService` | The class that chooses the supplier for every top-up. "Smile.one was the first one, which explains the name." (`backend/app/Services/Supplier/SmileOneService.php:20`). The other documents call it "the dispatcher" |
| `Supplier` and `Suppliers` | Two different folders. The first one has the dispatcher and the shared HTTP client `SupplierClient`. The second one has the classes of Topix |
| `topup_queue` | The name of a container (`docker/docker-compose.yml:49`) and not of a queue. Deliveries run in the queue `high` (`backend/app/Jobs/FulfillOrderJob.php:41`), and messages run in the queue `default` (`backend/app/Jobs/SendOrderTelegramNotificationJob.php:47`) |
| `freefire_sg`, `robux_viaid` | Codes of Topix (`backend/app/Services/Suppliers/TopixCatalog.php:25-29`). Our own names of the games are `mlbb`, `freefire` and `roblox` |
| Retry by an admin | It does not exist. There is no such button and no such route (`backend/routes/api.php:43-60`) |

## 3. The Roblox products

All rows: `Verified from repository`.

| Product | Example of an SKU | `packages.delivery_type` | Who delivers it today |
|---|---|---|---|
| Robux Send | `robux_viaid:100` | `api_direct` | The supplier in `SUPPLIER_DRIVER` |
| Gift card in Robux | `RBX-PIN-1000 Robux` | `pin_stock` | Always Topix |
| Gift card in USD | `RBX-PIN-10` | `pin_stock` | Our own stock of codes. With `ROBLOX_PIN_SUPPLIER=fazercards`, FazerCards sells a missing code |

- All three belong to one game, `roblox` (`backend/database/seeders/GameSeeder.php:25-30`). The column `delivery_type` separates them (`backend/app/Models/Package.php:13-15`). `Verified from repository`
- **The SKU decides what a Roblox package is.** When an admin saves a package, the server makes it Robux Send only if the SKU starts with `robux_viaid:`. Every other SKU becomes a gift card without a warning (`backend/app/Services/Admin/AdminPackageService.php:113-119`). `Verified from repository`
- The same prefix also decides whether the page shows Robux as in stock (`backend/app/Services/Games/GameService.php:46`), which delivery time it shows (`backend/app/Services/Games/PackageService.php:52`), which packages the pause switch turns on again (`backend/app/Services/Admin/AdminPackageService.php:70`), and how long a Topix order may wait (`backend/app/Services/Suppliers/TopixOrderService.php:159`). Two helpers of the website read the SKU too (`frontend/src/utils/robux.js:10-13`). `Verified from repository`
- The Robux packages come from a seeder that somebody starts by hand. The cost is the price of Topix, and the sell price adds `SUPPLIER_MARKUP_PERCENT` (`backend/database/seeders/TopixPackageSeeder.php:82-87`). Later price changes at Topix do not change a package. `Verified from repository`
- The owner's development database had 17 Robux packages from 10 to 5000 Robux when it was read on 27 December 2026. The cost at Topix is 7.50 USD per 1000 Robux for every size, and the markup is 10 percent. For example, 1000 Robux cost 7.50 USD and are sold for 8.25 USD. `Owner-provided context`

**Proposal:** only Robux Send moves to Limblox. Gift cards in Robux stay on Topix, because Limblox does not sell Roblox gift cards ([02](02-limblox-api-capability-matrix.md), section 5). The owner decides this in O-1 ([10](10-unresolved-questions-and-risks.md)).

## 4. Robux Send, step by step

All rows: `Verified from repository`.

| Step | What happens | Where |
|---|---|---|
| 1. Start | `GET /api/games` tells the page whether Robux are on sale. They are not when no Robux package is active, or when an admin has paused the sale | `backend/app/Services/Games/GameService.php:44-52` |
| 2. Account check | The customer enters the username. `POST /api/roblox/lookup` checks its form: 3 to 20 letters and digits, and at most one underscore | `backend/routes/api.php:30`, `backend/app/Services/Games/RobloxService.php:25` |
| 3. Two questions | The server asks Roblox for the account. Then it asks Topix whether it can deliver to this username. A closed account gives `ACCOUNT_BANNED`, and a refusal by Topix gives `ACCOUNT_NOT_ELIGIBLE` | `backend/app/Services/Games/Lookup/TopixRobloxLookupDriver.php:22-34`, `backend/app/Services/Games/Lookup/RobloxLookupDriver.php:19-31` |
| 4. Packages | `GET /api/packages` lists the packages. The delivery time of Robux is "Up to 7 days" | `backend/app/Services/Games/PackageService.php:49-56` |
| 5. Order | `POST /api/orders` accepts 10 orders per minute and address. The customer must have ticked the age box | `backend/routes/api.php:31`, `backend/app/Http/Requests/CreateOrderRequest.php:18-33` |
| 6. Checks | The server loads the package, stops when the sale is paused, checks the account again, gets the payment QR, and asks the supplier whether it can deliver. Only then it saves the order. When one check fails, nothing is saved | `backend/app/Services/Orders/OrderService.php:60-110` |
| 7. Question to Topix | The driver checks the settings, the SKU, the fields that Topix needs, that the price is not above our sell price, and that our balance is high enough. Every problem becomes 503 `DELIVERY_UNAVAILABLE` | `backend/app/Services/Suppliers/TopixSupplierDriver.php:36-59`, `backend/app/Services/Supplier/SmileOneService.php:48-57` |
| 8. Payment | See section 8 | |
| 9. Sending | The delivery job calls the dispatcher, and the dispatcher calls the driver. Topix gets the username as `userid` and the amount as `denom` | `backend/app/Services/Suppliers/TopixSupplierDriver.php:79-109` |
| 10. Waiting | Topix accepts the order at once and reports the result later. The job ends, and the order stays in `processing` | `backend/app/Services/Suppliers/TopixSupplierDriver.php:61-69`, `backend/app/Jobs/FulfillOrderJob.php:48-50` |
| 11. Result | The webhook or the polling brings the result. See section 10 | |
| 12. End | The page of the customer shows the order number of Topix as a reference | `backend/app/Services/Orders/OrderService.php:169-172`, `frontend/src/pages/Checkout/OrderSummary.jsx:18` |

**What the server does not check.** The page shows limits per day and month, and it says that more than 500 Robux need 2-Step Verification (`frontend/src/locales/km.js:96-97` and `:136-137`). It also asks for an age of 18 years. The server only checks that the age box is ticked (`backend/app/Http/Requests/CreateOrderRequest.php:30-31`). It has no rule for the amount, the limits or 2-Step Verification. `Verified from repository`

These rules come from an answer of the Topix API, which the project noted on 25 December 2026 (`Docs/PRD-Phase3-Roblox.md:42`). So they are rules of Topix, and they must be compared with the rules of Limblox before they stay on the page. `Verified from repository`

## 5. Gift cards, step by step

All findings in this section: `Verified from repository`.

1. The customer enters a username, but nobody checks it, because a code works for every account (`backend/app/Services/Orders/OrderService.php:216-219`). The pause switch for Robux does not stop gift cards (`backend/app/Services/Orders/OrderService.php:64-68`).
2. Before the payment, a card in USD must be in our stock. A card in Robux is checked at Topix with the same rules as a top-up (`backend/app/Services/Supplier/RobloxPinDriver.php:65-83`, `backend/app/Services/Roblox/Suppliers/TopixPinSupplier.php:36-39`).
3. After the payment, a card in USD is taken from the table `pin_codes`. A card in Robux is ordered at Topix with the same method as a top-up. Then its code is read from `/track_order` (`backend/app/Services/Roblox/Suppliers/TopixPinSupplier.php:41-75`).
4. The code is saved encrypted for this one order (`backend/app/Services/Roblox/PinStockService.php:77-100`, `backend/app/Models/PinCode.php:48`).
5. The customer sees the code only with the secret token of the order, and never with the order number alone (`backend/app/Services/Orders/OrderService.php:173-175`).

So all `TOPIX_*` settings stay necessary for Roblox, even when Robux Send moves to Limblox.

## 6. How the shop knows the player

All findings in this section: `Verified from repository`.

- An order for Robux saves the username in `orders.player_id` and the display name in `orders.player_name`. It has no column for the numeric user ID (`backend/app/Services/Orders/OrderService.php:221-225`).
- The username is the present name that Roblox returns. It can differ from the typed one, because Roblox also knows the earlier names of an account (`backend/app/Services/Games/RobloxProfileService.php:40-41`).
- **The server already knows the numeric ID.** Roblox returns it (`backend/app/Services/Games/RobloxProfileService.php:100-108`), and all lookup drivers pass it on. Line 222 of `OrderService.php` receives it, and line 224 drops it.
- The customer sees the number on the account card (`frontend/src/pages/Checkout/Roblox/AccountCard.jsx:14-17`). The page does not send it back. The server would not trust it either, because "a client could send any ID and any name" (`backend/app/Services/Orders/OrderService.php:206`).
- The mock lookup invents the number from the letters of the name (`backend/app/Services/Games/Lookup/MockRobloxDriver.php:29`). This does no harm with Topix, because Topix gets the username. It would be dangerous with a supplier that delivers by number.

## 7. The delivery engine

All findings in this section: `Verified from repository`.

### 7.1 Statuses

The statuses are in `backend/app/Enums/OrderStatus.php:9-14`.

| Status | Meaning |
|---|---|
| `pending_payment` | The customer sees the QR, and nobody has paid yet |
| `paid` | The payment is confirmed, and the delivery job waits in the queue |
| `processing` | The delivery has started. The supplier has the order or may have it |
| `completed` | The supplier has reported a success, or an admin has settled the order |
| `manual_review` | A person must decide. `orders.failure_reason` says why |
| `failed` | Final. Nobody paid in time, Topix reported a failure, or an admin has settled the order as failed |

### 7.2 One order, one supplier: the claim

Before the request, the driver writes the name of the supplier and our own reference into the order. This single update only works while no supplier is saved (`backend/app/Services/Supplier/SupplierClient.php:144-158`). The rule behind it: while `fulfillment_supplier` is filled, this supplier has the order or may have it (`backend/app/Services/Supplier/SupplierClient.php:136-137`).

Three columns keep the references apart:

| Column of `orders` | Content for a Topix order | Who can see it |
|---|---|---|
| `fulfillment_request_ref` | Our own reference. It is unique, and every try sends the same one (`backend/app/Services/Suppliers/TopixSupplierDriver.php:83-94`) | Admins |
| `fulfillment_ref` | The order number of Topix (`backend/app/Services/Suppliers/TopixSupplierDriver.php:105`) | Admins |
| `supplier_ref` | After a success, a copy of the order number of Topix (`backend/app/Services/Orders/FulfillmentService.php:150` and `:287`) | Everybody who knows or guesses the order number (`backend/app/Services/Orders/OrderService.php:112-122`) |

When Topix clearly refuses the **first** try, nobody has the order. Then the driver removes the supplier name again. After a try without an answer it keeps the name, because the first request may have arrived (`backend/app/Services/Suppliers/TopixSupplierDriver.php:96-103`).

### 7.3 Tries and waiting times

`FulfillOrderJob` knows four results. Lines without a file name are in `backend/app/Jobs/FulfillOrderJob.php`.

| Result of a try | What the job does | Line |
|---|---|---|
| The supplier has the order and reports later (Topix) | The job ends. The report settles the order | 48-50 |
| The supplier is still delivering (The Nexus) | It asks again after 60, 60, 60, 120, 300, 300 and 300 seconds. That is 20 minutes | 23, 51-58 |
| No answer, or a server error | It tries again after 10 and 30 seconds. The third such error ends the job | 25, 37 |
| A clear refusal, or wrong settings | The job ends at once | 59-61 |

- One run may take 60 seconds (line 32). Waits and errors together may be 10 tries (line 30).
- Waits and errors share one counter (line 52). So an error also uses up one of the waiting times.
- A request may take 10 seconds, and a request that orders something 25 seconds. "Longer than usual: after a timeout, nobody knows whether the supplier has the order." (`backend/app/Services/Supplier/SupplierClient.php:61-68`)

### 7.4 When the result is unclear

1. The claim and our reference are saved before the request, so a crash cannot lose them.
2. No answer and server errors lead to a second and a third try with the same reference. When Topix already has the order, it answers with that order and creates no new one (`backend/app/Services/Suppliers/TopixService.php:112-146`).
3. After the third error, the order goes to `manual_review`. The reason is `delivery_unclear` while the supplier name is still saved, and `supplier_failed` when it was removed (`backend/app/Services/Orders/FulfillmentService.php:217-224`).
4. A late report of Topix can still settle such an order (`backend/app/Services/Orders/FulfillmentService.php:135-215`). A success completes it. A failure leaves it with the admin, now with the reason `supplier_failed`.

### 7.5 Manual review

An order goes to `manual_review` after a wrong or late payment, and after a delivery that failed or stayed unclear. An admin then has two choices: "completed" or "failed" (`backend/app/Services/Admin/AdminOrderService.php:135-138`). Both choices are final.

For Robux, "completed" sends nothing. The admin must have delivered the Robux outside the app (`backend/app/Services/Orders/FulfillmentService.php:61-75`). The note of the admin is only in the log file (`backend/app/Services/Admin/AdminOrderService.php:155-162`).

One gap exists today for all games. Nothing looks for an order that stays in `paid`, or in `processing` without an order number of the supplier, for example after a lost queue. Document [05](05-payment-to-fulfillment-workflow.md), section 9, explains what this means.

## 8. From the payment to the delivery

All findings in this section: `Verified from repository`.

1. The payment gateway creates the QR. The server checks that it pays into our account, with the exact price, and that it is not the QR of another order (`backend/app/Services/Payment/AnajakPayDriver.php:161-190`).
2. The server learns about a payment in three ways: the signed webhook of AnajakPay, a check every ten seconds (`backend/routes/console.php:15-21`), and the open page of the customer.
3. All three ways only make the server ask the gateway. The rule is written in the code: no order is ever paid because of a webhook alone (`backend/app/Services/Payment/PaymentPollingService.php:118-130`).
4. One class turns a payment into an order change. It saves the payment, sets `paid` and starts the delivery job in one database transaction (`backend/app/Services/Payment/PaymentConfirmationService.php:147-152`). This is the only place in the app that starts the job.

These layers stop a double delivery:

| Layer | Where |
|---|---|
| The order row is locked before anything is decided | `backend/app/Services/Payment/PaymentConfirmationService.php:93` |
| The first payment is saved under the order number, and this column is unique. A second message about the same payment changes nothing | `backend/app/Services/Payment/PaymentConfirmationService.php:94-98`, `backend/database/migrations/2026_12_22_170400_create_transactions_table.php:18` |
| A second, different payment is saved as a duplicate and reported to the admin. It never starts a delivery | `backend/app/Services/Payment/PaymentConfirmationService.php:204-214` |
| The job only works on an order in `paid` or `processing` | `backend/app/Services/Orders/FulfillmentService.php:226-239` |
| The claim and the fixed reference protect the request to the supplier | Section 7.2 |

**This part names no supplier, so it needs no change for Limblox.** One fact matters for the day of the switch: the server still accepts a payment for up to 24 hours after the QR has expired (`backend/app/Services/Payment/PaymentPollingService.php:24`). Such an order goes to the supplier that is configured at that moment.

## 9. Telegram messages

All rows: `Verified from repository`. The messages about orders came with pull request #25.

| Message | When | Can it be switched off? |
|---|---|---|
| `PAID` | A payment is confirmed | Yes, `TELEGRAM_ORDER_ALERTS_ENABLED` (on by default) |
| `DELIVERED` | An order is completed | Yes, the same setting |
| `FAILED` | The supplier could not deliver | No |
| `DELIVERY UNCLEAR` | Nobody knows whether the supplier has delivered | No |

- The switch is in `backend/app/Services/Orders/OrderNotificationService.php:18-38`. The texts are in `backend/app/Jobs/SendOrderTelegramNotificationJob.php:88-136`.
- The last three messages show the supplier name and its reference as they are saved in the order. So an order of Limblox would show `limblox` without a change of the code.
- `FAILED` and `DELIVERY UNCLEAR` also show the reason and the last error text (lines 122 to 130 of the job).
- The advice in `FAILED` depends on the supplier name (lines 131 to 135). With a name, it tells the admin to pay the money back. Without one, it says that the order needs manual review.

Other alerts exist for a missing or rejected supplier key and for a low balance at the supplier. Each one is sent at most once per hour (`backend/app/Services/Supplier/SupplierClient.php:332-340`, `backend/app/Services/Suppliers/TopixSupplierDriver.php:129-150`).

## 10. How Topix reports a result

All findings in this section: `Verified from repository`.

**Webhook.** Topix calls `POST /api/webhooks/topix`. The server checks the signature and the time over the raw body before it reads anything (`backend/app/Services/Suppliers/TopixWebhookSignature.php:18-38`). A request older than 5 minutes is refused. The order is found by our own reference (`backend/app/Services/Suppliers/TopixOrderService.php:55-66`).

**Polling.** Every ten seconds, the server asks about two open orders at most, because Topix allows only 20 requests per minute (`backend/app/Services/Suppliers/TopixOrderService.php:27-31`). It selects orders in `processing` with the supplier name `topix` and an order number of Topix (lines 141 to 144). It never looks at `SUPPLIER_DRIVER`. So accepted Topix orders are still settled after a switch.

**Results.** A success completes the order. A failure of a running order sets the final status `failed`, and the admin reads that the money must go back to the customer. When no result comes, the order goes to manual review after 20 minutes, and for Robux after 8 days (`backend/app/Services/Suppliers/TopixOrderService.php:33-38` and `:157-164`).

## 11. What is shared, and what is only for Roblox

All rows: `Verified from repository`. A change in the first two rows can touch Mobile Legends and Free Fire.

| Group | Classes |
|---|---|
| Shared by all games | `OrderService`, `FulfillmentService`, `FulfillOrderJob`, `SmileOneService`, `SupplierClient`, `PlayerLookupService`, `PackageService`, `GameService`, the admin services for orders and packages, everything about payments and Telegram |
| Shared, and part of Topix | `TopixSupplierDriver`, `TopixService`, `TopixCatalog`, `TopixOrderService`, `TopixWebhookSignature`, the Topix webhook classes and commands, `TopixPackageSeeder` |
| Only for Roblox | `RobloxService`, `RobloxProfileService`, the three Roblox lookup drivers, `RobloxPinDriver`, `PinStockService`, `TopixPinSupplier`, `FazerCardsPinSupplier`, `OrderPinService`, the pause switch and the column `games.robux_paused` |

## 12. Settings in use

The keys and their meaning: `Verified from repository` (`backend/config/services.php:38-96`). The values were read from the owner's development environment on 27 December 2026: `Owner-provided context`.

| Key | What it decides | Value in development |
|---|---|---|
| `SUPPLIER_DRIVER` | Who delivers Mobile Legends, Free Fire and Robux Send | `topix` |
| `ROBLOX_LOOKUP_DRIVER` | Who checks a Roblox account | `topix` |
| `ROBLOX_PIN_DRIVER`, `ROBLOX_PIN_SUPPLIER` | Only for gift cards in USD | `mock`, `stock` |
| `BAKONG_DRIVER` | The payment gateway | `anajakpay` |
| `TOPIX_*` | Address, key, webhook secret, registered domain and prefix of our references | Set. No value was copied into this document |

**The development environment takes real payments and sends orders to the real Topix.** A test order there costs real money. `Owner-provided context`

## 13. Traps for a change of the supplier

These are the important ones. All rows: `Verified from repository`. Document [04](04-roblox-fulfillment-architecture.md) shows how the design avoids them, and [09](09-topix-to-limblox-migration-plan.md) has the steps of the switch.

| # | Trap | Why it is dangerous | Where |
|---|---|---|---|
| 1 | Only one of the two lines gets the choice per game | Every second try of a Limblox order would be refused (section 1) | `backend/app/Services/Supplier/SmileOneService.php:65-70` |
| 2 | The fallback to `SUPPLIER_DRIVER` is written into the config file | The tests change the global supplier at run time. A fallback in the config file is calculated earlier, so these tests would use the wrong supplier | `backend/tests/Support/FakesTopix.php:33-34` |
| 3 | The Robux packages get a new SKU prefix | They silently become gift cards (section 3) | `backend/app/Services/Admin/AdminPackageService.php:118` |
| 4 | `TopixPackageSeeder` runs again, for example for new Mobile Legends products | It goes through all games in one run. It could put new Robux packages with Topix prices on sale | `backend/database/seeders/TopixPackageSeeder.php:41` |
| 5 | The settings change, but the queue worker is not restarted | The worker reads the settings only at its start. The website would use the new supplier, and the worker would still use Topix | `docker/docker-compose.yml:45-50` |
| 6 | The pause switch is taken for a complete stop | It only stops new orders. An order that exists can still be paid | `backend/app/Services/Orders/OrderService.php:66-68` |
| 7 | The new driver has no protection against mock payments | The mock gateway reports unpaid orders as paid. The present protection is a private method of the Topix driver | `backend/app/Services/Suppliers/TopixSupplierDriver.php:114-127` |
| 8 | The new driver trusts the number of the mock lookup | The number is invented, so real Robux would go to a stranger | `backend/app/Services/Games/Lookup/MockRobloxDriver.php:29` |
| 9 | The ready method `SupplierClient::order()` is used for Limblox | On the first try, it takes almost every client error for a clear refusal and removes the supplier name. Limblox also uses such errors for "still running" | `backend/app/Services/Supplier/SupplierClient.php:195-199` |
| 10 | The refusal of an account comes from the supplier check | The dispatcher turns every problem into 503. The customer would not read that this account cannot receive Robux | `backend/app/Services/Supplier/SmileOneService.php:48-57` |
| 11 | More questions are asked before the payment | The browser waits 30 seconds for a new order, and the server may already need 20 | `frontend/src/api/client.js:3-4` |
| 12 | A late success copies the reference of the supplier to the customer | `completeReported()` writes `fulfillment_ref` into the public `supplier_ref` | `backend/app/Services/Orders/FulfillmentService.php:148-151` |
| 13 | `ROBLOX_LOOKUP_DRIVER` stays on `topix` | Topix would still decide who may buy, and a problem at Topix would stop the sale | `backend/app/Services/Games/Lookup/TopixRobloxLookupDriver.php:30-33` |
| 14 | The Topix keys are removed after the switch | Gift cards in Robux, Mobile Legends and Free Fire would stop | `backend/app/Services/Supplier/RobloxPinDriver.php:182-184` |

## 14. What could not be verified

| Point | State | Label |
|---|---|---|
| Does Robux Send through Topix work with a real order? | The project lists the first real order for Robux as open (`Docs/PRD-Phase3-Roblox.md:134`) | `Verified from repository` |
| Was a Robux package ever sold? | No Robux Send order was ever paid in the development database. Two were created and expired. No gift card in Robux was sold either. Read from the owner's development database on 27 December 2026 | `Owner-provided context` |
| May the shop resell Robux in Cambodia? | The project already lists this as a launch blocker (`Docs/PRD-Phase3-Roblox.md:122`). It is open for every supplier, also for Topix. See [07](07-security-and-compliance-review.md) | `Unresolved / requires provider confirmation` |
| Does a production server exist, and with which settings? | This analysis looked at no server. It assumes that the development environment is the only running one | `Assumption` |
| Does the running queue worker use the present settings? | Nobody looked into the running container. This analysis assumes that the worker was restarted after the last change | `Assumption` |
| Do the row locks work on MySQL for deliveries? | The automated tests use SQLite, which has no row locks (`backend/phpunit.xml:26-27`). See [08](08-testing-and-regression-plan.md) | `Verified from repository` |
