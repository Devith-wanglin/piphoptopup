# 08 Testing and regression plan

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

This document answers section 13 of the owner's specification (`Docs/LIMBLOX_INTEGRATION_SPEC.md`). The design that is tested is in [04](04-roblox-fulfillment-architecture.md), the cases with their order statuses are in [05](05-payment-to-fulfillment-workflow.md), and when the code arrives is in [09](09-topix-to-limblox-migration-plan.md).

## Summary

- The repository has a good base: every test runs without the network, and a request without a faked answer fails the test. The Limblox tests use the same method.
- The most valuable new test is not a Limblox test. It runs the existing Topix order test for Mobile Legends and Free Fire while Roblox is switched to Limblox, and checks that the requests to Topix stay exactly the same.
- No automated test may spend money. The sandbox of Limblox answers with invented successful orders and saves nothing, so it cannot prove the two things that matter most: a repeated order and a webhook. Faked answers must prove them.
- The plan has three layers: the existing tests must stay green, new tests cover the switch and the guards, and new tests cover the fifteen failure cases of the specification.
- The row locks can only be checked on MySQL by hand. The tests use SQLite, which has no row locks.
- The plan counts as passed when all checks are green, the MySQL check is done, and one real order was delivered. The owner places that order.

## 1. How the tests work today

All facts in this section have the label `Verified from repository`.

| Topic | Fact | Place |
|---|---|---|
| Framework | PHPUnit with Laravel. Two suites: `Unit` and `Feature` | `backend/phpunit.xml:7-14` |
| Database | SQLite in memory. Every test starts empty | `backend/phpunit.xml:26-27` |
| Queue and cache | The queue runs at once, the cache is an array | `backend/phpunit.xml:25-30` |
| No network | Every test calls `Http::preventStrayRequests()`. A request without `Http::fake()` fails | `backend/tests/TestCase.php:14-15` |
| Safe settings | Six selectors are fixed to `mock`, with a comment that says why: "The real drivers of the .env file cost money. A test that needs one sets it with config()." | `backend/phpunit.xml:35-41` |
| Real deliveries in a test | The trait `RunsDeliveries` runs `FulfillOrderJob` with the database queue and a real worker, with the real tries and pauses | `backend/tests/Support/RunsDeliveries.php:21-25` |
| A check in one line | `assertManualReview()` checks the status, the reason, the supplier, the reference and the Telegram message together | `backend/tests/Support/RunsDeliveries.php:72-91` |
| Faked Topix | The trait `FakesTopix` switches to Topix at run time and fakes the answers | `backend/tests/Support/FakesTopix.php:31-71` |
| Faked Roblox | The trait `FakesRoblox` fakes the public API of Roblox | `backend/tests/Support/FakesRoblox.php:22-31` |
| GitHub | Backend: PHP 8.4, MySQL 8, Redis, migrations on MySQL, `/healthz`, tests, Pint. Frontend: Node 20, lint, tests, build. Guard: secrets and conflict markers | `.github/workflows/backend.yml:55-82`, `.github/workflows/frontend.yml:28-44`, `.github/workflows/guard.yml:26-57` |

I counted 473 test methods in the backend and 139 test blocks in the frontend. Many of them run several times with different data. I did not run them for this document, so I do not say that they are green today.

The database name and the root password in the workflow are public examples from the example file (`.github/workflows/backend.yml:21-27`). They are not secrets.

## 2. The six regression points (section 13 of the specification)

The first column names the point of the specification. The existing tests already cover each one. They must stay green in all three pull requests, without any change to them.

| Point of the specification | Existing tests that protect it | What the new code must not change |
|---|---|---|
| 1. The game and product lists still work | `backend/tests/Feature/Api/ListGamesTest.php` (6 tests), `backend/tests/Feature/Api/ListPackagesTest.php` (6 tests) | The field `robux_send` and the shape of a package. PR 3 changes one text, the delivery time, and adds a test for it |
| 2. Order creation still works | `backend/tests/Feature/Api/CreateOrderTest.php` (11 tests) | Only one thing changes: a Robux order saves the numeric user ID too. The answer to the customer stays the same |
| 3. The KHQR payment flow still works | `backend/tests/Feature/Services/AnajakPayDriverTest.php` (24), `backend/tests/Feature/Webhook/AnajakPayWebhookTest.php` (8), `backend/tests/Feature/Console/PollPendingPaymentsTest.php` (18), `backend/tests/Feature/Services/RealBakongDriverTest.php` (18), `backend/tests/Feature/Webhook/BakongWebhookTest.php` (15), `backend/tests/Feature/Services/PaymentConfirmationServiceTest.php` (2) | Nothing. No file of the payment part is changed (see [04](04-roblox-fulfillment-architecture.md)) |
| 4. The diamond delivery still works | `backend/tests/Feature/Api/TopixOrderTest.php:34` (`mlbb:55`), `backend/tests/Feature/Api/FreeFireOrderTest.php` (8), `backend/tests/Feature/Api/LookupMlbbTest.php` (9), `backend/tests/Feature/Api/LookupFreeFireTest.php` (8) | Nothing. `TopixSupplierDriver` and `MlbbService` are not edited |
| 5. Other game providers are unaffected | `backend/tests/Feature/Services/TopixSupplierDriverTest.php` (14), `backend/tests/Feature/Services/TopixServiceTest.php` (10), `backend/tests/Feature/Webhook/TopixWebhookTest.php` (13), `backend/tests/Feature/Console/PollPendingTopixOrdersTest.php` (9), `backend/tests/Feature/Console/CheckTopixTest.php` (4) | The Topix files are not edited, and `SupplierClient` only gets additions |
| 6. Old Topix Roblox orders stay readable | `backend/tests/Feature/Api/PollOrderTest.php` (5), `backend/tests/Feature/Api/PublicTokenTest.php` (5), `backend/tests/Feature/Admin/AdminOrdersTest.php` (7) | No old column changes its meaning. The new column may be empty |

Label for the existence of these tests: `Verified from repository`. That they stay green is the result of the future pull requests.

The existing Roblox tests also stay as they are: `backend/tests/Feature/Api/RobuxOrderTest.php` (6), `backend/tests/Feature/Api/LookupRobloxTest.php` (13), `backend/tests/Feature/Api/RobloxOrderTest.php` (8, gift cards), `backend/tests/Feature/Jobs/FulfillRobloxOrderTest.php` (5), `backend/tests/Feature/Admin/PauseRobuxTest.php` (6), `backend/tests/Feature/Admin/RobloxPinsTest.php` (12). They run with the switch empty, which means Topix, as today.

## 3. The most valuable regression test

**Proposal:** one new test, in new: `backend/tests/Feature/Api/LimbloxIsolationTest.php`.

It does what the existing test at `backend/tests/Feature/Api/TopixOrderTest.php:34` does, with one more setting:

1. It switches everything to Topix, as today.
2. It adds `ROBLOX_SUPPLIER_DRIVER=limblox` and a complete Limblox settings block with faked answers.
3. It orders `mlbb:55` and `freefire_sg:100`, pays with the mock payment, and runs the delivery.
4. It asserts that the request to Topix is exactly the body that the existing test checks: `game`, `userid`, `serverid` (only for Mobile Legends) and `denom` (`backend/tests/Feature/Api/TopixOrderTest.php:61-75`).
5. It asserts that nothing was sent to Limblox.

A second test of the same file checks the opposite mistake: the global `SUPPLIER_DRIVER=limblox` by error. Then an order for `mlbb` or `freefire` must answer 503 before the payment, and nothing may be sent.

The reason for this test: the switch must change one game and no other. The existing test already compares the exact body, so the new test only has to reuse it. Label for the existing test: `Verified from repository`.

## 4. The twelve integration points (section 13 of the specification)

All rows are a proposal. "New" means a test that does not exist yet. A file that does not exist yet is written as new: `path`. The names of the new files are suggestions.

| Point of the specification | Test and expected result | Pull request |
|---|---|---|
| 1. Authentication works and fails | New in new: `backend/tests/Feature/Services/LimbloxServiceTest.php`. Every request has `Authorization: Bearer <key>`, no `Origin` and no `Sec-Fetch-Site`. `401` ends in the alert `SupplierAccessDenied`, at most once an hour | PR 1 |
| 2. Balance and quote | New in the same file. `GET /balance` and `GET /instant/quote` are called with the right values. Five answers of the quote lead to the results of section 6 | PR 1 |
| 3. Valid and invalid order requests | New in new: `backend/tests/Feature/Services/LimbloxSupplierDriverTest.php`. The body of `POST /orders/smart` is exactly as in [03](03-limblox-api-specification.md): the user ID, the Robux, the price limit from the order, `allowedRoutes: ["instant"]`, `externalId`, and a UUID version 4 as `Idempotency-Key`. A request without the user ID is never sent | PR 1 |
| 4. Timeout and unclear result | New in the same file. See the failure cases 6, 7, 8 and 15 in section 5 | PR 1 |
| 5. Not enough balance | New in the same file. See the failure case 2 | PR 1 |
| 6. Pending, success and failure | New in new: `backend/tests/Feature/Api/LimbloxOrderTest.php`. The whole path from the order to the delivery, like `backend/tests/Feature/Api/RobuxOrderTest.php:41`, with faked answers of Limblox | PR 1 |
| 7. Webhook signature right and wrong | New in new: `backend/tests/Feature/Webhook/LimbloxWebhookTest.php`, with the example of section 7 | PR 2 |
| 8. Repeated webhook event | New in the same file. See the failure cases 12 to 14 | PR 2 |
| 9. Repeated delivery job | New in `LimbloxOrderTest`. Two workers, one order, one purchase. The same form as `backend/tests/Feature/Jobs/FulfillOrderJobTest.php:67` | PR 1 |
| 10. Repeated payment callback | Existing: `backend/tests/Feature/Services/PaymentConfirmationServiceTest.php:34` with its data. New: the same with Roblox on Limblox, so that only one purchase follows | PR 1 |
| 11. Safe retry and reconciliation | New in `LimbloxSupplierDriverTest`. After a timeout, the second request has the same key and the same body. The data provider of `backend/tests/Feature/Services/TopixSupplierDriverTest.php:114` is the model | PR 1 |
| 12. Credentials are not in the frontend and not in the log | Frontend: the existing build and lint, plus a new test that no setting of the pages starts with `VITE_LIMBLOX`. Backend: a copy of `backend/tests/Feature/Services/TheNexusSupplierDriverTest.php:301` for Limblox | PR 1 and PR 3 |

## 5. A test for every failure case

The fifteen cases are the list of section 11 of the specification. [05](05-payment-to-fulfillment-workflow.md) explains what happens in each case. Here is the test that proves it. All rows are a proposal.

| # | Case | How the test fakes it | Expected result |
|---|---|---|---|
| 1 | Invalid API key | Limblox answers `401` to the first request | Order `manual_review`, reason `supplier_failed`, supplier empty on the first try. One alert `SupplierAccessDenied`. The key is in no message |
| 2 | Not enough balance | `GET /balance` has too little, or the order answers `402` | Before the payment: 503 and no order saved. After the payment: `manual_review`, `supplier_failed`. One alert `LowSupplierBalance` per hour |
| 3 | Invalid amount | The SKU has an amount below 10, or the quote answers `unavailable` | Before the payment: 503 `DELIVERY_UNAVAILABLE`. The order is never sent |
| 4 | Invalid Roblox account | Three fakes: the quote answers `not_eligible`, the quote answers `unavailable`, or the order answers `404 RecipientNotFound` | `not_eligible`: 422 `ACCOUNT_NOT_ELIGIBLE` before the payment, and no order is saved. `unavailable`: 503 `DELIVERY_UNAVAILABLE`. `RecipientNotFound` after the payment: `manual_review`, `supplier_failed` |
| 5 | Price changed | The order answers `409 PriceAboveMaxRate` | `manual_review`, `supplier_failed`. The claim is removed on the first try. The error text has `bestAvailableRatePer1k` and `route` |
| 6 | Provider timeout | A dropped connection, as `Factory::failedConnection()` in the existing tests (`backend/tests/Feature/Services/TopixSupplierDriverTest.php:156`) | The order stays claimed. The second request has the same key and body. After the third exception: `manual_review`, `delivery_unclear` |
| 7 | Rate limit | `429` with `retryAfterMs` | The job waits and repeats with the same key. It uses up none of its three exceptions. The order is not refused |
| 8 | Server error | `500` or `503`, also `500 DatabaseTransactionFailure` | Like the timeout: same key, same body, then `manual_review`, `delivery_unclear` |
| 9 | Rejected order | `422 OrderRefused` with a reason | `manual_review`, `supplier_failed`. The reason is in the error text |
| 10 | Pending delivery | `GET /orders/{id}` answers `awaiting_payment`, then `completed` | The order stays `processing`. After the next question it is `completed`, with `supplier_ref` = the short reference |
| 11 | Failed delivery | `GET /orders/{id}` answers `failed` with `instant_transfer_not_delivered` | `manual_review`, `supplier_failed`. The Telegram message has the reference, the `failureReason` and the `refundState`. `fulfillment_ref` stays, so the order can be found at Limblox |
| 12 | Wrong webhook signature | A request with a wrong signature, an old time, a missing header | 401 and a log line. The body is not read. No order changes. No alert |
| 13 | Repeated webhook | The same event twice within 5 minutes | Two answers 200. One completion. One Telegram message |
| 14 | Events out of order | `order.failed` arrives after `order.completed` was processed | Nothing changes. The handler asks for the status and finds `completed` |
| 15 | Payment verified, result unknown | The payment is confirmed, then the purchase has no answer three times | `manual_review`, `delivery_unclear`. The message `DELIVERY UNCLEAR` has our reference. A later webhook can still finish the order |

Some cases need a second variant, because the result differs between the first try and a later try:

- Case 1, 2, 5 and 9: after an earlier try without an answer, the claim stays and the reason is `delivery_unclear`, not `supplier_failed`.
- Case 4: an order without the numeric user ID goes to `manual_review` before any request.

Three statuses of Limblox have no failure case of their own, so they get a place here: `payout_uncertain` and an unknown status word behave like the case 15 (wait, then `delivery_unclear`). `awaiting_eligibility`, `expired` and `under_paid` behave the same way, because our request cannot produce them.

## 6. The guards, the switch and the database

All rows are a proposal. The facts about the existing code, in the last column, have the label `Verified from repository`.

| Test | Setting | Expected result |
|---|---|---|
| Sandbox key in production | `APP_ENV=production`, key starts with `lmbx_test_` | 503 before the payment. No order is saved |
| Sandbox key with real payments | `BAKONG_DRIVER=anajakpay`, sandbox key | 503 before the payment |
| Live key with mock payments | `BAKONG_DRIVER=mock`, live key, no switch for test orders | The paid order goes to `manual_review`, like Topix today (`backend/app/Services/Suppliers/TopixSupplierDriver.php:120-126`) |
| Live key with the mock lookup | `ROBLOX_LOOKUP_DRIVER=mock`, live key | 503 before the payment. The mock invents the user ID (`backend/app/Services/Games/Lookup/MockRobloxDriver.php:29`) |
| No key | `LIMBLOX_API_KEY` empty | 503 before the payment, and one alert per hour (`backend/app/Services/Supplier/SupplierClient.php:86-103`) |
| Switch empty | No `ROBLOX_SUPPLIER_DRIVER` | Everything as today. All existing Robux tests must pass without a change |
| Switch on Limblox | `ROBLOX_SUPPLIER_DRIVER=limblox`, global driver `topix` | Robux goes to Limblox. Mobile Legends and Free Fire go to Topix (section 3) |
| Switch on Topix while the global driver is another supplier | `ROBLOX_SUPPLIER_DRIVER=topix`, `SUPPLIER_DRIVER=nexus` | Robux still goes to Topix. The games of the other supplier go there |
| Global driver on Limblox by error | `SUPPLIER_DRIVER=limblox` | An order for `mlbb` or `freefire` answers 503. Nothing is sent to Limblox |
| Wrong value in the switch | `ROBLOX_SUPPLIER_DRIVER=moogold` | 503, like the existing test at `backend/tests/Feature/SupplierGuardsTest.php:158` |
| An order is not sent to a second supplier | Order claimed by `topix`, switch on `limblox` | `manual_review`, `delivery_unclear`, with the Topix reference. The model is `backend/tests/Feature/SupplierGuardsTest.php:204` |
| The numeric user ID is saved | A Robux order with the real Roblox lookup | `orders.roblox_user_id` has the ID of the faked profile (`backend/tests/Support/FakesRoblox.php:59`). The answer to the customer does not contain it |
| Old orders | An order without the ID, paid after the switch | `manual_review`, `supplier_failed`. No request to Limblox |
| The seeder | `ROBLOX_SUPPLIER_DRIVER=limblox`, then run `TopixPackageSeeder` | It creates no Robux package and changes no Robux price. Mobile Legends, Free Fire and gift cards behave as before. The model is `backend/tests/Feature/Database/TopixPackageSeederTest.php:162` |
| The fallback name of the mock | Switch empty, global driver `mock` | A delivered mock order is recorded with the supplier name `mock`, also for Robux (`backend/app/Services/Orders/FulfillmentService.php:289-290`) |
| The old code with the new column | Run the new migration, then read an old order | Works. The column may be empty |

## 7. The example for the webhook signature

Limblox publishes no fixed example. The following values were calculated with the official method. The formula is from the guide (https://limblox.com/api, section "Verify the signature"): "Sign `{webhook-id}.{webhook-timestamp}.{raw body}` with your endpoint's whole signing secret, `whsec_` included, and compare in constant time before you parse the body." Label: `Verified from official Limblox documentation`. The values have the label `Assumption` (own calculation).

| Input | Value |
|---|---|
| Secret | `whsec_test_local` |
| `webhook-id` | `msg_demo_1` |
| `webhook-timestamp` | `1798365600` (27 December 2026, 10:00:00 UTC) |
| Raw body | `{"event":"order.completed","data":{"order":{"id":"m3k9x2p7q4r8s1t6v5w0y3z2","status":"completed"}}}` |
| Expected `webhook-signature` | `v1,gaOR6dT6cVrC2G/Q2FS6KTVPf7XO0DuVM0WOcvTknJI=` |

The secret here is an invented one for tests. It is not a real secret.

The new test travels to the time of the timestamp and sends the body with the three headers. Then it expects 200 and one settled order. The model is the existing test for the time window of Topix (`backend/tests/Feature/Webhook/TopixWebhookTest.php:208`).

A trap for the test and for the code: the signature is calculated over the raw body, exactly as it arrives. The test must send the same string that it signed, and not a new JSON from an array. The existing Topix tests do this with `$this->call(..., content: $body)` (`backend/tests/Support/FakesTopix.php:114-123`).

## 8. What the sandbox can prove, and what it cannot

The sandbox of Limblox is a key that starts with `lmbx_test_`. The guide says about it: "Sandbox responses are deterministic, stateless examples." and "Changes, purchases and idempotency records are never saved. There are no live funds, webhooks or Roblox calls." (https://limblox.com/api, section "Sandbox"). Label: `Verified from official Limblox documentation`.

| Question | Sandbox | Faked answers in tests | Real key with money |
|---|---|---|---|
| Is the shape of a request right? | Yes | No. A fake only knows what we told it | Yes |
| Is the key accepted, and does it have the scopes? | Only for a sandbox key | No | Yes |
| Does a refusal look like the documentation? | Yes, for three scenarios: `no_eligible_route`, `price_above_max_rate`, `insufficient_balance` | Yes | Not without losing money |
| Does a repeated key return the same order? | **No.** Nothing is saved | Yes, on paper | Yes, and this is the only real proof |
| Does the webhook signature work? | **No.** The sandbox sends no webhooks | Yes, against our own calculation | Yes, with the button for a test event on the Developer page |
| What happens on a timeout or with `429`? | No | Yes | Only by chance |
| Is the Robux really delivered? | **No.** No call to Roblox | No | Only here |
| Does the account have access, and is Cambodia accepted? | No | No | Only here |

Label for the table: `Assumption` (our reading of the documentation).

So the sandbox has one use: to try the exact form of our requests against the real server, without money. The owner or the developer does this by hand, with a sandbox key, after the automated tests are green. The application itself must never run with a sandbox key while customers pay. The guards of section 6 make sure of that.

## 9. Row locks on MySQL, by hand

The tests run on SQLite, which has no row locks. The project knows this: "SQLite has no row locks, so test code with `lockForUpdate()` against MySQL by hand." (`Docs/CONTRIBUTING.md:44`). Label: `Verified from repository`.

The new code uses the existing lock in `FulfillmentService` (`backend/app/Services/Orders/FulfillmentService.php:335`) and the claim in `SupplierClient` (`backend/app/Services/Supplier/SupplierClient.php:144-158`). It adds no new lock. Still, three situations must be tried once on the development database, which is MySQL 8 (`docker/docker-compose.yml:103`):

1. Two workers, one paid order, Limblox slow. Expected: one request with the key, and one order at Limblox. The second worker sees the claim and asks for the status.
2. A webhook arrives while a worker asks for the status of the same order. Expected: one completion and one Telegram message.
3. A webhook arrives while an admin completes the same order by hand. Expected: one of the two changes the order, and the other one sees `completed` and does nothing.

How: run the development containers with a small script that starts two `queue:work --once` at the same moment. The project did such a check before: "Ten workers with the same order used one PIN" (`Docs/PRD-Phase3-Roblox.md:129`). Label: `Verified from repository`.

Attention: the development environment is connected to the real Topix and to a real payment gateway. So this check uses faked answers in a test environment with MySQL, or the mock supplier, and never a real key.

## 10. The commands

The commands are the ones of the project (`Docs/CONTRIBUTING.md:20-26`), run in `docker/` with the development containers:

```bash
docker compose exec php php artisan test
docker compose exec php ./vendor/bin/pint --test
docker compose exec node npm run lint
docker compose exec node npm run test -- --run
docker compose exec node npm run build
```

Only the new tests:

```bash
docker compose exec php php artisan test --filter=Limblox
```

**Running the tests on MySQL, for the lock check.** The configuration fixes the database as SQLite in two places (`backend/phpunit.xml:26-27` and `backend/phpunit.xml:52-53`), and the second one wins over the variables of the container. So a variable on the command line does not change it. For the check of section 9, a developer changes these four lines by hand to a MySQL test database that is empty, runs the tests, and changes the lines back. Such a change must never be committed.

GitHub does the same in two separate steps: it runs the migrations on MySQL and the tests on SQLite (`.github/workflows/backend.yml:69-79`).

## 11. When the plan counts as passed

All points are a proposal for the owner.

| Step | What must be true | Who |
|---|---|---|
| 1. Automated | All five commands are green, with the new tests. The three checks on GitHub are green for every pull request | Developer |
| 2. Locks | The three situations of section 9 have passed on MySQL once | Developer |
| 3. Sandbox | A sandbox key has answered our exact requests without an error of the form | Owner or developer, by hand |
| 4. Compliance | The blockers B-1, B-2 and B-6 have an answer and a decision of the owner ([10](10-unresolved-questions-and-risks.md)) | Owner |
| 5. Account | A live key with the two scopes and a cap of 5 USD exists. The balance is enough for one small order | Owner |
| 6. First real order | See section 12 | Owner |
| 7. First days | The values in the table of section 9 of [09](09-topix-to-limblox-migration-plan.md) stay normal | Owner |

Before step 6, customers cannot buy Robux, except the smallest package during the first order itself. The exact order is in section 7 of [09](09-topix-to-limblox-migration-plan.md).

## 12. The first real order

The owner places it. Nobody else, and no automated test. Proposal:

1. Only the smallest Robux package is switched on. The other packages are switched off (O-3, O-9). The order cannot be placed while the sale is paused, because the server refuses every Robux order then. So the owner opens the sale for this step, and customers can buy the smallest package too.
2. The key has a spending cap of 5 USD for this test.
3. The owner uses the real site like a customer, with an own Roblox account that has done the age check.
4. The order goes through the real payment. A real payment is the only proof that the whole chain works.
5. Watch the order: `processing`, then `completed` after about one minute. The Telegram message `DELIVERED` must name Limblox and the short reference.
6. The Robux must be in the Roblox account, ready to spend.
7. Compare the balance at Limblox before and after. The difference is the real cost.
8. Write down how long it took, also the time until the page showed the result.

If the order ends in `manual_review`, the owner follows the steps for an unclear delivery in [05](05-payment-to-fulfillment-workflow.md). A second order is placed only when the first one is clear.

A second real order is useful: a refusal. The owner tries an account without the age check, before the payment. The page must say that the account cannot get Robux, and no money must move. This is case 4 of section 5.

## 13. What this plan does not cover

- The frontend tests for the new texts of PR 3. They are written with the texts, because the project refuses a text that nobody uses (`frontend/src/locales/km.test.js:53-66`). Label: `Verified from repository`.
- A load test. Limblox allows 10 writes per minute and key. Our shop has a limit of 10 orders per minute and IP address (`backend/routes/api.php:31`). That is not the same limit, and many customers can reach the limit of Limblox together. Label: `Verified from repository`, and `Unresolved / requires provider confirmation` for a higher limit.
- The behaviour of Limblox that the documentation does not describe. These are the questions L-1 to L-24 in [10](10-unresolved-questions-and-risks.md).
