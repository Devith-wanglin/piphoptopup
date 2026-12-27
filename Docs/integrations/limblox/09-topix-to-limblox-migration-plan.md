# 09 Migration plan: from Topix to Limblox

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

This document answers section 14 of the owner's specification (`Docs/LIMBLOX_INTEGRATION_SPEC.md`). The design is in [04](04-roblox-fulfillment-architecture.md), the database in [06](06-database-impact-analysis.md), the tests in [08](08-testing-and-regression-plan.md), and what must be decided first is in [10](10-unresolved-questions-and-risks.md).

## Summary

- Nothing is switched by code. A new setting, `ROBLOX_SUPPLIER_DRIVER`, decides alone, and it is empty until the owner fills it.
- The work comes in three pull requests. Each one changes nothing for customers, because the setting stays empty.
- Topix stays in the project. It still delivers Mobile Legends, Free Fire and the Roblox gift cards, and it finishes its old Robux orders.
- Before customers can buy, eight conditions must be true (section 6). The most important ones: the blockers have an answer, a Limblox account with money exists, and one real order of the owner has arrived.
- The switch is a short list of steps by hand: pause, wait, change two settings, restart, open. The way back is the same list with Topix.
- The owner decides when to start. This plan says only how.

## 1. What moves and what stays

| Product | Today | After the switch | Why |
|---|---|---|---|
| Robux Send (`robux_viaid:<amount>`) | Topix | Limblox, Instant Transfer | This is the purpose of the change |
| Roblox gift card in Robux (`RBX-PIN-<n> Robux`) | Topix | Topix | Limblox sells only its own gift cards, which are redeemed on limblox.com and not at roblox.com (O-1) |
| Roblox gift card in USD (`RBX-PIN-10`) | Our own stock | Our own stock | Not affected |
| Mobile Legends (`mlbb`) | Topix | Topix | Must stay untouched |
| Free Fire (`freefire_sg` at Topix) | Topix | Topix | Must stay untouched |

The owner asked for "Roblox Robux only" in the specification. So the gift cards in Robux are a decision of the owner (O-1). The recommendation is to leave them on Topix.

## 2. The twelve steps of section 14 of the specification

| Step of the specification | State today | What is left, and who |
|---|---|---|
| 1. Map the existing Roblox/Topix code path | Done, see [01](01-current-roblox-topix-analysis.md) | Nothing |
| 2. Identify shared code used by other games | Done, see [01](01-current-roblox-topix-analysis.md), section 11 | Nothing |
| 3. Identify provider-specific database fields and historical records | Done, see [06](06-database-impact-analysis.md). No column is specific to Topix | Nothing |
| 4. Document differences between the two APIs | Done, section 4 of this document and [03](03-limblox-api-specification.md) | Nothing |
| 5. Confirm the Limblox account, permissions, balance and test facilities | Open | Owner: an account, a key with two scopes and a spending cap, a small balance, a sandbox key. Limblox: an answer to the questions in [10](10-unresolved-questions-and-risks.md) |
| 6. Implement and test in isolation, only after approval | Not started | Developer, after the approval: the three pull requests of section 5 |
| 7. Add a switch only for Roblox | Designed, see [04](04-roblox-fulfillment-architecture.md) | Developer, in pull request 1 |
| 8. Test Roblox orders from the end to the end, in a safe test environment | Not started | Developer with faked answers and the sandbox. Then the owner with one real order, [08](08-testing-and-regression-plan.md), section 12 |
| 9. Run the regression tests for the other games, payments and diamond delivery | Not started | Developer, in every pull request. GitHub runs them too |
| 10. Deploy behind a controlled switch | Designed, section 7 | Owner, by hand |
| 11. Watch paid orders and the results of the supplier | Planned, section 9 | Owner |
| 12. Keep the Topix records and a way back | Designed, sections 8 and 10 | Owner, when needed |

Steps 1 to 4 are analysis. Nothing in the application has changed.

## 3. Conditions before any work starts

1. The owner approves the implementation. This document set waits for that.
2. The blockers B-1, B-2 and B-6 have an answer and a decision ([10](10-unresolved-questions-and-risks.md)). The code can be written before that, because it is switched off. But no real order may be placed before.
3. The owner has decided O-1 to O-3: gift cards, the delivery method and the package sizes.

## 4. Differences between the two APIs

The facts about Topix have the label `Verified from repository`. The facts about Limblox have the label `Verified from official Limblox documentation`, unless another label is written.

| Topic | Topix | Limblox | What this means for the change |
|---|---|---|---|
| Who gets the order | The username of the player (`userid`) | Only the numeric Roblox user ID (`robloxUserId`) | We save the number in one new column ([06](06-database-impact-analysis.md)) |
| Test mode | None. Every order costs real money | Sandbox key with invented answers. It saves nothing and sends no webhooks | Our guards must refuse a sandbox key when customers pay real money |
| Authentication | The key inside the JSON body, plus an `Origin` header | `Authorization: Bearer <key>`. A request with an `Origin` header gets `403 Forbidden` | The shared client must keep the two apart. A test checks it |
| Request that orders | The address `/topix_reseller_topup_api` of Topix, with `POST` (`backend/app/Services/Suppliers/TopixService.php:127`) | `POST /orders/smart` with `allowedRoutes: ["instant"]` | A new driver and a new service |
| Protection against a second order | Our own reference. Topix accepts it once and answers `409` with the order it has | `Idempotency-Key` as a UUID version 4. The same key with the same body returns the same order with `200` | Our reference is not a UUID, so a new key is created for each order |
| Limit per minute | 20 requests for balance, prices and status. The player check and new orders do not count | 120 reads and 10 writes per minute and key | Limblox allows fewer orders per minute. See section 9 |
| Result of the order | Topix reports by webhook or polling. The order can wait days | The status comes from `GET /orders/{id}`. Instant Transfer takes seconds. Webhooks exist too | The job asks again after 60 seconds. No new schedule is needed |
| Statuses | `pending`, `successful`, `error`, `cancelled` | `awaiting_payment`, `completed`, `failed`, `payout_uncertain` and three more | A new mapping, see [05](05-payment-to-fulfillment-workflow.md) |
| Webhook signature | `X-Topix-Signature: t=<time>,v1=<hex>` over `<time>.<body>` | `webhook-signature: v1,<base64>` over `{webhook-id}.{webhook-timestamp}.{raw body}`, with the whole secret | A second signature class. The Topix classes stay |
| Error format | `code`, `message` | `_tag`, `category`, `code`, `detail`, `retryable`, `reason` | The Limblox driver reads `_tag` and `reason` itself |
| Price list | The prices of Topix, for each product | A live price per 1,000 Robux, and a quote for each recipient | The highest price comes from the order, never from a setting |
| Refund of a failed order | Not described in our documents | Instant Transfer: "refunded to your balance automatically" (guide, section "Order statuses") | The admin still pays the customer back by hand |

## 5. The three pull requests

Each pull request starts from `main`, and in each one the setting `ROBLOX_SUPPLIER_DRIVER` stays empty. So a merge changes nothing for customers.

### Pull request 1: `feat/limblox-driver`

- New files:
    - new: `backend/app/Services/Suppliers/LimbloxService.php`
    - new: `backend/app/Services/Suppliers/LimbloxSupplierDriver.php`
    - new: `backend/app/Interfaces/RecipientCheckInterface.php`
    - one migration for `orders.roblox_user_id`
    - new: `backend/tests/Support/FakesLimblox.php`
    - new test files
- Changed: `backend/config/services.php`, `backend/app/Services/Supplier/SmileOneService.php`, `backend/app/Services/Supplier/SupplierClient.php`, `backend/app/Services/Orders/OrderService.php`, `backend/app/Models/Order.php`, `backend/app/Services/Orders/FulfillmentService.php` (the fallback name for the mock), `backend/database/seeders/TopixPackageSeeder.php`, `backend/phpunit.xml`, `backend/.env.example`, `.env.production.example`, the comment in `backend/app/Services/Games/Lookup/RobloxLookupDriver.php`, and `Docs/API-CONTRACT.md`.
- After the merge: everything works as before. The column exists and is empty for old orders.

### Pull request 2: `feat/limblox-webhook`

- New files:
    - new: `backend/app/Services/Suppliers/LimbloxWebhookSignature.php`
    - new: `backend/app/Services/Suppliers/LimbloxOrderService.php`
    - new: `backend/app/Http/Requests/LimbloxWebhookRequest.php`
    - new: `backend/app/Http/Controllers/Api/LimbloxWebhookController.php`
    - new test files
- Changed: `backend/routes/api.php`, `backend/app/Services/Orders/FulfillmentService.php` (two optional arguments for the short reference and the real price), and `Docs/API-CONTRACT.md`.
- After the merge: the address exists and refuses every event while `LIMBLOX_WEBHOOK_SECRET` is empty, as the Topix webhook does today (`backend/app/Http/Requests/TopixWebhookRequest.php:17-27`).

### Pull request 3: `feat/limblox-checkout-texts`

- Changed: `backend/app/Services/Games/PackageService.php`, `backend/app/Exceptions/AccountNotEligibleException.php`, `frontend/src/locales/km.js`, `frontend/src/locales/kmAdmin.js`, `frontend/src/pages/Checkout/RobuxNotice.jsx`, comments in `frontend/src/utils/robux.js` and `frontend/src/pages/Checkout/Roblox/RobuxForm.jsx`, `Docs/UI-TEXT.md`, `Docs/PRD-Phase3-Roblox.md`, `Docs/ARCHITECTURE.md`, `Docs/DEPLOYMENT.md`.
- The texts are about the delivery time, the pending Robux, the gamepass and the receive limit. The owner approves them (O-11).
- This pull request is the only one that customers see. Its texts are right only when Robux comes from Limblox. So it is merged with the switch, or directly after it.

The project rules apply to each pull request: all checks green before the push, a draft pull request at first, and the owner merges. Nobody pushes to `main`.

## 6. What must be true before the switch

| # | Condition | How to see it |
|---|---|---|
| 1 | Pull request 1 is merged and deployed. Pull requests 2 and 3 too, when the owner wants them from the start | The checks on GitHub are green |
| 2 | The blockers have an answer, and the owner has decided O-1 to O-5 and O-10 | The list in [10](10-unresolved-questions-and-risks.md) |
| 3 | A live key exists with `orders.read` and `orders.write`, and a spending cap | The Developer page of Limblox |
| 4 | The balance at Limblox is enough for the first orders | `GET /balance`, by hand with one `curl` line |
| 5 | One real order of the owner has arrived ([08](08-testing-and-regression-plan.md), section 12). It is placed during the switch (step 8 of section 7), before the other packages are switched on | The order is `completed`, and the Robux are in the account |
| 6 | The webhook is created, if the owner wants it in the first release (O-7) | The Developer page of Limblox shows the address and the events |
| 7 | A backup of the database was made | The file exists |
| 8 | An admin knows the steps for an unclear delivery | The admin has read [05](05-payment-to-fulfillment-workflow.md) |

Conditions 1 to 4 and 6 to 8 must be true before step 1 of section 7. Condition 5 is the result of steps 8 and 9 of section 7. It must be true before any package besides the smallest one is switched on.

The first test of a key is one line that reads only. It costs nothing:

```bash
curl -s -H "Authorization: Bearer <LIMBLOX_API_KEY>" https://limblox.com/api/v1/balance
```

The project has the same kind of line for the other suppliers (`Docs/API-CONTRACT.md`, section 7.1). No new command is needed.

## 7. The switch, step by step

All steps are a proposal for the owner. Nothing in them changes code.

1. **Pause the sale of Robux.** On `/admin/packages?game=roblox`, switch the sale off. This stops new orders only (`backend/app/Services/Orders/OrderService.php:66-68`).
2. **Wait until no Robux order is open.** In the admin list, no Robux order may be `pending_payment`, `paid` or `processing`. An order that Topix has accepted may stay, because the check for Topix orders finishes it (`backend/app/Services/Suppliers/TopixOrderService.php:141-144`).
3. **Wait 24 hours more, or accept the rest.** The pause does not stop late payments. They are found for up to 24 hours after the expiry (`backend/app/Services/Payment/PaymentPollingService.php:24`). Such an order goes to the supplier that is set at that moment. That is safe: no supplier has the order yet, so either one may deliver it. If the order was made before the update, it has no user ID and goes to manual review.
4. **Switch off all Robux packages except the smallest one.** Do this in the admin list of packages. Two things follow: a late payment can only buy the smallest amount, and the server finds one active package when the sale opens, so it switches nothing on by itself (`backend/app/Services/Admin/AdminPackageService.php:68-74`).
5. **Change two settings** in the settings file of the server: `ROBLOX_SUPPLIER_DRIVER=limblox` and `ROBLOX_LOOKUP_DRIVER=roblox`. Leave `SUPPLIER_DRIVER=topix`.
6. **Restart the queue worker.** It reads the settings only at its start (`docker/docker-compose.yml:50`). In production, start the containers again as the deployment guide says (`Docs/DEPLOYMENT.md:343`).
7. **Add the webhook address at Limblox**, when it is used: `https://<domain>/api/webhooks/limblox` with the five order events. Put the secret into `LIMBLOX_WEBHOOK_SECRET` and restart again.
8. **Open the sale of Robux**, and place one order yourself at once: the smallest package, to your own account, through the real payment (O-9). The sale cannot stay paused for this, because the server refuses every Robux order while it is paused (`backend/app/Services/Orders/OrderService.php:66-68`). So customers can buy the smallest package during this step. The steps for the order are in [08](08-testing-and-regression-plan.md), section 12.
9. **Wait for the result.** When the order is `completed` and the Robux are in the account, switch on the other packages up to 400 Robux. When it is not, pause the sale again at once and find out why. Do not switch on anything else before the first order is clear.
10. **Write down the time of the switch.** It is the line between Topix orders and Limblox orders, if anybody asks later.

Why step 4 comes before step 8: when the sale is opened again and every Robux package is switched off, the server switches all of them on (`backend/app/Services/Admin/AdminPackageService.php:68-74`). With the smallest package left on, it switches nothing.

If the owner wants no customer to buy before the first real order, there is a second way: do the first order on a copy of the site that only the owner can reach. That needs a second settings file and a second address, so it is more work. Deploying to a real server is the decision and the work of the owner (`CLAUDE.md`, section 7).

## 8. The way back, step by step

The way back needs no code and no change of the database.

1. Pause the sale of Robux.
2. Wait until no Limblox order is open. An order in `manual_review` with the reason `delivery_unclear` may stay. Nobody may deliver it in another way before Limblox has answered.
3. Leave only the smallest Robux package switched on, as in step 4 of section 7.
4. Change `ROBLOX_SUPPLIER_DRIVER=topix` and `ROBLOX_LOOKUP_DRIVER=topix`.
5. Restart the queue worker.
6. Open the sale and place one order yourself through Topix. Customers can buy the smallest package during this step.
7. When that order is `completed`, switch on the other packages.

What happens to the orders of each supplier:

| Order | Who finishes it |
|---|---|
| Topix has accepted it | The check for Topix orders and the Topix webhook, also after the switch. Both select by the order and not by the setting (`backend/app/Services/Suppliers/TopixOrderService.php:57` and `backend/app/Services/Suppliers/TopixOrderService.php:141-144`) |
| Limblox has accepted it | The job that asks for the status, as long as the order is `processing`. After that, a person reads the order page at Limblox and settles the order by hand in the admin |
| Sent to Limblox, but nobody knows whether it arrived | A person. The message `DELIVERY UNCLEAR` has our reference. The person compares the list of orders at Limblox (`GET /orders`) with our order number in `externalId` |
| Not sent to any supplier | It goes to the supplier that is set at the moment of the delivery |

An order is never sent to a second supplier. `SmileOneService::fulfill()` refuses that today (`backend/app/Services/Supplier/SmileOneService.php:67-70`), and the new code keeps this rule.

**The money at Limblox stays at Limblox.** The way back leaves the balance there. The page about fees says: "Your balance leaves Limblox as crypto, sent to an address you give, with a 0% Limblox withdrawal fee." (https://limblox.com/fees). So the balance can be taken out, as crypto. Label: `Verified from official Limblox documentation`. Keep the balance small, so that this is never a large amount.

## 9. What to watch in the first days

| What | Where | Good | Reason to pause and look |
|---|---|---|---|
| Paid Robux orders and their results | Telegram, and the admin list | Every paid order is `completed` after one or two minutes | More than one order in `manual_review` a day |
| `delivery_unclear` | Telegram message `DELIVERY UNCLEAR` | None | One is one too many. Find the order at Limblox first |
| Balance at Limblox | `GET /balance`, or the wallet page | Enough for three days | Less than one day |
| Stock for Instant Transfer | https://limblox.com/resellers, or `GET /instant/stock` | Larger than our largest package on sale | Below 400 Robux for a day |
| Orders refused before the payment | The log, `supplier.not_configured` and `supplier.access_denied` | None | Any. The key or the scopes are wrong |
| Accounts that cannot get Robux | The log of the orders, error `ACCOUNT_NOT_ELIGIBLE` | Some | Many. Then our page promises too much (O-11) |
| Mobile Legends and Free Fire | The same Telegram messages | Unchanged | Any change. It would mean that the switch touched another game |
| Old Topix Robux orders | The admin list | Finished or in `manual_review` | An order that stays `processing` for more than a day |

The rate limit of Limblox is a thing to watch by itself. Limblox allows "Each key can make 120 reads and 10 writes per minute across buyer, seller and webhook endpoints." (guide, section "Rate limits"). Label: `Verified from official Limblox documentation`. Ten writes a minute are about ten orders a minute at most. Our site allows ten order attempts a minute for one address (`backend/routes/api.php:31`), so many customers together can reach the limit of Limblox. Then orders wait a minute, and nothing is lost. If the shop grows, ask Limblox for a higher limit.

**When to go back:** go back at once when a paid order stays without a result twice in one day, when the balance disappears, or when Mobile Legends or Free Fire behave differently. One unclear order is a reason to look, not a reason to go back.

## 10. Why the Topix code and keys stay

- Topix still delivers Mobile Legends, Free Fire and the gift cards in Robux. All `TOPIX_*` settings stay.
- Old Robux orders of Topix must stay readable, and Topix may still have to finish some.
- The way back must be possible in minutes.
- The owner's specification says: "Do not remove Topix code or credentials until the owner approves the migration and historical-order requirements have been addressed."

So nothing of Topix is removed or renamed. The only change in a file with Topix in its name is a condition in the seeder: it skips Robux Send while Robux is not on Topix (`backend/database/seeders/TopixPackageSeeder.php:41`). Without this condition, a run of the seeder for new products of Mobile Legends could put Robux packages with Topix prices on sale again.

## 11. Historical orders

Nothing moves. The old orders keep every value, and no column changes its meaning ([06](06-database-impact-analysis.md), section 7).

- A Robux order that Topix delivered shows `topix` as the supplier and the Topix order number. It looks the same after the switch.
- A Robux order that Limblox delivers shows `limblox` and the short reference.
- The profit of an old order does not change, because it uses the planned cost of the day of the order (`backend/app/Services/Orders/OrderProfitService.php:18-26`).
- The database of the owner has no delivered Robux order until today. Two were created and expired. Read from the owner's development database on 27 December 2026. Label: `Owner-provided context`.

## 12. The eleven points of section 17 of the specification

| Point | How it is shown |
|---|---|
| 1. Robux orders use the Limblox integration | An order shows `limblox` as the supplier and a Limblox reference |
| 2. The payment check stays the source of truth | No file of the payment part changes. The existing payment tests stay green |
| 3. The delivery starts only after a verified payment | The existing rule (`backend/app/Services/Orders/FulfillmentService.php:226-239`). Test: an unpaid order is never sent |
| 4. The status of the supplier order is followed without gaps | The job asks for the status after 60 seconds, for 20 minutes. Then a person takes over |
| 5. Repeated callbacks and tries cannot deliver twice | One fixed key for each order, and the claim before the request. Tests: two workers, two events, two payments |
| 6. Paid orders without a result can be settled safely | `manual_review` with the reason `delivery_unclear`. The person asks Limblox first |
| 7. The credentials stay on the server | Only `SupplierClient` reads the key. A test checks that the key is in no log |
| 8. The diamond delivery keeps working | The regression test of [08](08-testing-and-regression-plan.md), section 3 |
| 9. The other game providers are not affected | The same test, plus the list of games that Limblox may deliver: only `roblox` |
| 10. Old Topix Robux orders stay readable | Section 11 of this document |
| 11. The delivery method has passed the review of the supplier and the platform | Open. This is B-1, B-2 and B-6 in [10](10-unresolved-questions-and-risks.md) |

Point 11 is the one that nobody can show with code. It needs the answers of Roblox and Limblox, and the decision of the owner.

## 13. One last warning

The development environment takes real payments and sends real orders to the real Topix. A test on it can cost money. So:

- The switch is never tried on the development environment with a real key, before the owner says so.
- Automated tests use faked answers only.
- The first real order is placed by the owner, with a spending cap of 5 USD.
