# SMART_INVENTORY_AUDIT_REPORT (Phase 0)

Commit `e0236fb`, 28 December 2026.

**Sources**
- Repository code, tests and docs
- `SELECT` queries on the dev database
- Existing application log
- The two public API documents that the repo cites: the Topix PDF and the LimbLox OpenAPI file, both downloaded today

I made no authenticated supplier call.

## 1. Repository architecture

| Area | Finding |
|---|---|
| Frontend | React 19.3.1, Vite 8.4.4, Tailwind 3.4.19, React Router 7, axios, JavaScript only (no TypeScript) |
| shadcn/ui | **Already set up**: `components.json`, `new-york`, 15 components. `lucide-react` 1.95.0 is installed. Recharts and TanStack Table are not |
| Theme | Dark tokens apply only inside the storefront's `.dark` element. The admin panel is light. No token is named "Obsidian" |
| Backend | Laravel 13.48, Sanctum 4.5. Production image is PHP 8.4. One role check (`role:admin`), no policies or gates |
| Infra | nginx, PHP, one queue worker (`high,default,low`), one scheduler, MySQL 8, Redis 7 |
| Scheduler | `payments:poll-pending` and `topix:poll-pending`, every 10 seconds, inside the scheduler process |

**Baseline in a scratch copy**
- Backend: 1,245 tests passed, 42 skipped. Pint passed.
- Frontend: 204 tests passed. Lint and build passed.
- The 42 skipped race tests need MySQL and `pcntl`. CI uses SQLite, so **CI never runs them**.

## 2. Existing features to reuse

| Need | Already there |
|---|---|
| Supplier HTTP, redaction, timeouts | `SupplierClient` (all supplier traffic passes through it) |
| Topix price list, balance, 20/min limiter | `TopixCatalog`, `TopixService` |
| LimbLox balance and recipient quote | `LimbloxService` |
| Double-delivery protection | `SupplierClient::claim()`, `Order::boundSupplier()`, row locks |
| Own PIN stock with low-stock threshold | `PinStockService` |
| Pre-payment check | `SmileOneService::assertCanDeliver()`, called at `OrderService.php:97` |
| Admin UI | `Table`, `Pagination`, `Modal`, `FetchStatus`, `StatTile`, `StatusBadge`, `useFetch` |

**Navigation map**

| Proposed item | Today | Proposal |
|---|---|---|
| Orders, Packages, Reports | Exist | Keep the routes |
| Roblox PIN | `/admin/roblox/pins` | Keep, place under Inventory |
| Dashboard, Action Center, Stock Monitoring, Suppliers, Routing, Stock History, Notifications | Missing | Build in their phases |
| Games | Only the Robux pause switch | Small page |
| Payments | `transactions` table, no list endpoint | Read-only list |
| Revenue & Profit | Daily report | Merge with Reports |
| System Health | `/healthz` checks only DB and Redis | Extend for admins |
| Telegram Settings | `.env` only | Read-only status and a test button. Never edit tokens in the UI |
| Security & Audit Logs | Application log only | Needs an audit table (D7) |
| Customers | No customer accounts exist | **Omit** |

## 3. Topix capability matrix

| Capability | Class | Evidence |
|---|---|---|
| Authentication | Verified | Key in the JSON body, registered `Origin`, whitelisted IP |
| Account balance | Verified | `/topix_api_balance`, USD. Read with the real account on 25 December (API-CONTRACT 7.1) |
| Product catalogue | Verified | `/topix_api_denominations` returns `{denom: price}` |
| **Exact stock quantity** | **Not supported** | None of the 8 documented endpoints has a quantity field |
| **Live availability** | **Unknown** | A listed product only means "in the price list". No availability flag is documented |
| Cost/pricing | Verified | USD. Refreshed at 08:00, 14:00 and 20:00 GMT+8 |
| Order submission | Verified | One real Free Fire order, 26 December, completed 10 seconds after payment |
| Duplicate reference (`409`) | Not tested | Documented only |
| Order status | Verified | `/track_order` settled that order |
| Gift card `voucher` | Not tested | No real card bought |
| Webhooks | Not tested live | Documented and covered by tests. The real order was settled by polling |
| Rate limits | Verified (docs) | 20/min shared. Orders and `/checkid` are free. `Retry-After` is documented, but our client drops it |
| Errors | Verified (docs) | 400, 401, 402, 403, 404, 409, 429, 502. No out-of-stock error exists |
| Sandbox | Not supported | "Production-only environment" |

## 4. LimbLox capability matrix

| Capability | Class | Evidence |
|---|---|---|
| Authentication | Verified | Bearer key. Real quotes and one real order worked |
| Account balance | Verified | `/balance`, with `dailyRemainingUsd` (spending limit) |
| Product catalogue | Not supported | No SKUs. Any amount from 10 to 5,000 Robux |
| **Exact stock quantity** | **Verified (docs), not tested** | `GET /instant/stock`: `totalAvailableRobux`, `maxSingleOrderRobux`, price levels, `asOf`. **Not built in our code** |
| Availability | Verified | `/instant/quote` per recipient. `no_stock` observed today |
| Cost/pricing | Verified | `priceUsd` in the quote, rate levels in the stock answer |
| Order submission | Verified | One real order, 27 December, completed 64 seconds after payment. Uses a UUID idempotency key |
| Order status | Verified | `GET /orders/{id}` |
| Webhooks | Not tested live | Covered by tests. The API also offers `stock.restocked`. Retry schedule is undocumented |
| Rate limits | Verified (docs) | 120 reads and 10 writes per minute. `retryAfterMs` is not used by our code |
| Errors | Verified (docs) | Tagged errors. Only `no_stock` was observed |
| Sandbox | Verified (docs), not tested | Stateless invented answers, no webhooks |

**This stock is a shared market pool.** It is not reserved for us, and all 17 Robux packages draw from it. The UI must show "Robux available in the market", never "units of this package".

`API-CONTRACT.md` still says LimbLox was "not tried with a real account". That is outdated.

## 5. Telegram and durable alerts

| Path | Behaviour | Durable? |
|---|---|---|
| `AlertQueue` | Queues under the order's row lock. The webhook answers 500 if queueing fails | Until queued. **Requires an `Order`**, so stock alerts cannot use it as it is |
| `SendOrderTelegramNotificationJob` | Records the send time on the order | Yes, per order |
| `NotifyAdminJob` | Records nothing after sending | **No** |
| Low balance, rejected key, low PIN | `Cache::add()` runs before dispatch | **No**. If dispatch fails, the alert stays silent for an hour or a day |

- **Real evidence:** `failed_jobs` holds one alert that Telegram refused with 401 on 26 December. Nothing resends it.
- **Single worker:** the rule is in `DEPLOYMENT.md` section 8. A slow Telegram call already delays deliveries by up to 32 seconds, so stock sync must stay shorter than that.

## 6. Product and SKU mapping

153 packages are active in the dev database.

| Group | Active | Supplier | Alternative |
|---|---|---|---|
| MLBB `mlbb:*` | 105 | Topix | None |
| Free Fire `freefire_sg:*` | 21 | Topix | None |
| Gift cards `RBX-PIN-* Robux` | 10 | Topix | None |
| Robux Send `robux_viaid:*` | 17 | LimbLox | Topix |
| USD gift cards `RBX-PIN-5/10/25` | 0 | Own stock | None |

- **Routing can only help 17 of 153 packages.** The other 136 have one supplier.
- **`backup_sku` triggers no fallback.** All rows are empty. Only inactive integrations (FazerCards, Smile.one) read it. The admin label "Backup" is misleading.
- **One automatic fallback exists:** with `ROBLOX_PIN_SUPPLIER=fazercards`, `RobloxPinDriver::fulfill()` buys a card when our stock is empty. It is off now and should be blocked under manual-first.
- The supplier comes from `.env`, not from the package.
- Robux `cost_price` values are Topix prices, although LimbLox delivers.
- `no_stock` becomes a generic 503 at `SmileOneService.php:70`, so customers never read "out of stock".

## 7. Database impact

All migrations are additive. No existing column changes.

| Table | Decision | Key points |
|---|---|---|
| `suppliers` | New | Unique `code`, health, last attempt, last success, balance snapshot. No credentials |
| `supplier_products` | New | Unique (`supplier_id`, `product_code`). Cost, nullable quantity, current status, `observed_at` |
| `package_supplier_mappings` | New | Unique (`package_id`, `supplier_id`), verification state, verified by and at |
| `stock_observations` | New | Written on **change only**. Index (`supplier_product_id`, `observed_at`). Pruned after 90 days |
| `supplier_sync_runs` | New | Index (`supplier_id`, `started_at`) |
| `inventory_alerts` | New | Nullable unique `open_key`, so the database allows one open alert per problem |
| `notification_deliveries` | New | FK to the alert, status, attempts, `next_attempt_at` |
| `supplier_routing_decisions` | New | FK to order and admin, evidence snapshot, one active decision per order |
| `admin_issue_notes` | New | FK to alert and admin |
| `inventory_settings` | **Skip** | Config defaults plus threshold columns are enough |
| `admin_audit_logs` | **Add** | Not in your list. The spec requires auditing, and it closes security finding M-05 |

- `primary_sku` stays the delivery source. Mappings are backfilled from it as **unverified**.
- **Rollback:** deploy the old code first. It ignores the new tables. Each `down()` drops only its own table. Export routing and audit rows before dropping them.

## 8. API and admin UI architecture

**Endpoints**, all under `/api/admin` with the existing auth and response shape:

| Method and path | Purpose |
|---|---|
| `GET /inventory/summary`, `GET /inventory/items`, `GET /inventory/packages/{id}` | Counts, paginated table, package detail |
| `GET /inventory/history` | Transitions |
| `POST /suppliers/{code}/refresh` | Returns 202 and a run ID. Tight throttle |
| `GET /suppliers`, `GET /suppliers/{code}/runs` | Health, capabilities, sync results |
| `PATCH /inventory/mappings/{id}` | Verify or disable a mapping |
| `GET /alerts`, `PATCH /alerts/{id}`, `POST /alerts/{id}/notes` | Action Center |
| `GET /orders/{id}/routing-candidates`, `POST /orders/{id}/routing-decisions` | Phase 7 |

**Sync design**
- The scheduler only dispatches jobs. Running HTTP there would delay payment polling.
- Jobs run on the `low` queue, with one HTTP request each and a 10-second limit.
- LimbLox: one stock call per minute covers all 17 packages.
- Topix: 4 price lists every 30 minutes through the existing `topix-api` limiter. Order polling can already use 12 of the 20 requests per minute.

**Alert design (outbox)**
1. The alert row and a `PENDING` delivery row are saved in one transaction.
2. A job sends the message and marks it `DELIVERED`.
3. A one-minute sweep queues due rows again, so a Redis or Telegram outage loses nothing.

`AlertQueue` stays unchanged for orders.

**UI hierarchy:** `AdminShell` (sidebar, mobile sheet, alert count), then page, then `HealthCard`, `StockStatusBadge`, `FreshnessLabel`, `DataState` and the table.

| Chart | Data |
|---|---|
| Stacked bar | Stock status per supplier |
| Line | Supplier latency and failed checks |
| Bars | Alerts opened and resolved per day |

Every page gets loading, empty, stale, error and 403 states. Labels are in Khmer.

**Package compatibility**

| Package | Result |
|---|---|
| `recharts` 3.11.3 | Accepts React 19. **Pin `react-is` 19.3.1**, because the lockfile resolves 17.0.2 today |
| `@tanstack/react-table` | Current is v9. v8 is 8.21.3. **Defer it**: existing tables already use server pagination |
| shadcn components | Stay on `new-york` and Tailwind 3. Review each generated file, because the current registry targets newer packages |
| Dependabot #17 (Tailwind 4), #18 (tailwind-merge 3) | Do not merge during this project |

I resolved these packages in a scratch lockfile only. No other locked version changed. Build and bundle size with Recharts are **not tested**.

## 9. Security, concurrency and regression risks

| Risk | Level | Mitigation |
|---|---|---|
| Treating Topix `UNKNOWN` as blocked stops 136 packages | High | Decision D1 |
| Routing breaks the rule "an order never moves to another supplier" | High | Route only orders that were never sent (D3) |
| Two admins approve at once | High | Order row lock, unique active decision, existing `claim()` |
| Admin login has no 2FA (H-03), and approval spends money | High | Decision D5 |
| Empty or partial Topix answer marks everything sold out | High | Reject empty lists. Hold mass changes for review |
| Sync delays paid deliveries | Medium | `low` queue, one short request per job |
| Sync uses up the Topix budget | Medium | Shared limiter. Skip when little budget is left |
| New error code shows as "server error" in an old page | Medium | Ship frontend texts in the same release |
| SKU edited between payment and delivery (L4) | Medium | Save the SKU with the routing decision |
| Secrets or supplier names reach customers | Medium | Fixed error codes, response tests |

**Unchanged:** webhook responses, payment semantics, `DELIVERY_UNAVAILABLE`, `PIN_OUT_OF_STOCK`, and no HTTP call inside a transaction.

## 10. Test plan and rollback

- **Unit:** status rules, freshness, thresholds only with a numeric quantity, `API_ERROR` never becoming `OUT_OF_STOCK`.
- **Feature:** `Http::fake()` for success, malformed answers, 401, 429, 5xx and timeouts, for each supplier.
- **Checkout:** direct API calls are rejected for sold-out packages. Responses contain no supplier data.
- **Concurrency (MySQL and Redis):** duplicate alerts, double approval, worker killed between save and send.
- **Frontend:** every state, keyboard use, 375 px and 768 px.
- **CI:** add a MySQL job, so the 42 skipped tests run too.
- **Rollback switches:** separate flags for sync, checkout enforcement and routing, all off by default. Enforcement first runs in log-only mode.

## 11. Phases and decisions

| Phase | Scope after this audit |
|---|---|
| 1 | Admin shell, navigation, state components. Only pages that work appear in the menu |
| 2 | Capability registry, `GET /instant/stock`, mappings, `Retry-After` support |
| 3 | Sync, observations, health, history, Stock Monitoring |
| 4 | Checkout guard before the QR is created, and a check before supplier submission |
| 5 | Alert outbox, deduplication, Telegram tracking |
| 6 | Action Center: alerts plus existing `manual_review` and payment-mismatch orders |
| 7 | Manual routing for Robux Send |
| 8 | QA, MySQL CI, documentation |

The Phase 4 pre-submission check makes Phase 7 safer. A sold-out order stops **before** anything is sent, so it is not bound to a supplier and can be routed without weakening the current protection.

**Decisions needed**

| # | Question | Recommendation |
|---|---|---|
| **D1** | Topix never confirms live stock. May listed products be sold? | Yes, when the price list is fresh. Show "Listed, stock unknown". A product missing from a valid list is blocked |
| **D2** | LimbLox stock is stale or the check fails? | Ask for the live quote at checkout, as today. Block only if that fails too |
| **D3** | Which paid orders may be routed? | Only orders never sent to any supplier. Refused or unclear orders stay manual |
| **D4** | Is Topix an acceptable alternative for Robux? It can take up to 7 days, LimbLox takes seconds | Only after the customer agrees, recorded in a note |
| D5 | Who may approve routing? Is 2FA required first? | Owner only, with 2FA before Phase 7 |
| D6 | Admin theme: light or dark? | Keep it light |
| D7 | Add `admin_audit_logs`, and include the stuck-order alert (M2) in Phase 5? | Yes to both |
| D8 | New customer error codes? | Add `OUT_OF_STOCK` and `SUPPLIER_CHECK_UNAVAILABLE`. Keep `DELIVERY_UNAVAILABLE` instead of adding `TEMPORARILY_UNAVAILABLE` |
| D9 | LimbLox low-stock threshold? | 5,000 Robux, your largest package |
| D10 | Merge PR #35 (mock by default) first? | Yes. It touches shared supplier files and makes development safe. Its base branch must change to `main` |
| D11 | Defer TanStack Table and omit Customers? | Yes |
| D12 | Commit the spec and this report to the repo? | Yes, as the first docs PR |

**Not checked:** live supplier answers beyond the existing logs, a Recharts build, the production server (nothing is deployed) and the admin UI in a browser.

## 12. Owner decisions (28 December 2026)

The owner approved every recommendation of Section 11 and the start of Phase 1.

| # | Decision |
|---|---|
| D1 | Topix packages in a fresh price list may be sold and are shown as "Listed, stock unknown". Only packages that are missing from the list are blocked |
| D2 | When the LimbLox stock is stale or its check fails, checkout asks for the live quote, as today. It blocks only when the live quote fails too |
| D3 | Only orders that were never sent to any supplier may be routed. An admin settles refused and unclear orders by hand |
| D4 | Robux Send may move to Topix only after the customer agrees, recorded in a note |
| D5 | Only the owner may approve routing. 2FA must be finished before Phase 7 is switched on |
| D6 | The admin panel stays light (`new-york`). `.dark` is only for the storefront |
| D7 | Add `admin_audit_logs`, and the alert for stuck orders (M2) in Phase 5 |
| D8 | Add the error codes `OUT_OF_STOCK` and `SUPPLIER_CHECK_UNAVAILABLE`. Keep `DELIVERY_UNAVAILABLE` |
| D9 | The low-stock threshold of LimbLox is 5,000 Robux |
| D10 | PR #35 is merged into `main` |
| D11 | TanStack Table comes later, and there is no Customers page |
| D12 | The specification and this report are in the repository |

The owner also allowed `ROBLOX_LOOKUP_DRIVER=roblox` for the development site, so that the check of a Roblox name does not depend on Topix.
