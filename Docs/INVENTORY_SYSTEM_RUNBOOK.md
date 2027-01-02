# INVENTORY_SYSTEM_RUNBOOK.md — Smart Inventory Operations

Operator guide for the Smart Inventory System (Phases 1–7), decisions D1–D12 and production safety.
Technical steps are in English; Khmer labels in brackets are the texts shown in the admin panel.

Related documents:
- [DEPLOYMENT.md](DEPLOYMENT.md) — first server setup, Docker, backups, updates.
- [API-CONTRACT.md](API-CONTRACT.md) — sections 5.10–5.14 and 7.1 (suppliers and flags).
- [SMART_INVENTORY_SYSTEM_SPEC.md](SMART_INVENTORY_SYSTEM_SPEC.md) and [SMART_INVENTORY_AUDIT_REPORT.md](SMART_INVENTORY_AUDIT_REPORT.md) — decisions D1–D12.
- [UI-TEXT.md](UI-TEXT.md) — Khmer wording used in the admin panel.

All commands below run in the `docker/` folder with the `dc` alias from `DEPLOYMENT.md` Section 4:
```bash
cd ~/piphoptopup/docker
dc ps
```

---

## 1. Quick reference

| Page | Address | Khmer label | What to look at |
|---|---|---|---|
| Stock Monitoring | `/admin/inventory` | `ពិនិត្យស្តុក` | Supplier health, fresh/stale data, package availability, low stock, manual refresh button `ពិនិត្យឥឡូវនេះ` |
| Stock History | `/admin/inventory/history` | `ប្រវត្តិស្តុក` | Stock observations, sync runs, failures and price/quantity history |
| Suppliers and mappings | `/admin/suppliers` | `អ្នកផ្គត់ផ្គង់` | Supplier status, package-to-product mappings (`មិនទាន់ផ្ទៀងផ្ទាត់`, `បានផ្ទៀងផ្ទាត់`, `បានបិទ`) |
| Alerts | `/admin/alerts` | `ការជូនដំណឹង` | Open, acknowledged, resolved and suppressed alerts, Telegram delivery status |
| Action Center | `/admin/action-center` | `មជ្ឈមណ្ឌលសកម្មភាព` | Active alerts and actionable orders in one feed, notes and timeline |
| Order detail | `/admin/orders/{id}` | `ការបញ្ជាទិញ` | Delivery attempts, supplier reference, manual settlement and the manual routing panel (`ជ្រើសរើសអ្នកផ្គត់ផ្គង់ដោយដៃ`) |
| Admin login | `/admin/login` | — | Email, password and optional `លេខកូដ 2FA (បើបានបើក)` for the owner |
| Health | `https://<domain>/healthz` | — | 200 when the database and Redis work; 503 names the failing part |
| Laravel health | `https://<domain>/up` | — | 200 when Laravel starts; does not check the database |

---

## 2. Flags and safe defaults

Keep these values in `.env.production` until the matching rollout step is completed:

| Setting | Safe default | Effect |
|---|---|---|
| `INVENTORY_SYNC_ENABLED` | `false` | Scheduler does not check supplier stock. The manual refresh button still works |
| `INVENTORY_GUARD` | `off` | No customer blocking at checkout or before supplier submission. `log` logs only; `enforce` blocks |
| `INVENTORY_ROUTING_ENABLED` | `false` | Manual supplier routing API and panel answer 403 `ROUTING_DISABLED` |
| `INVENTORY_ALERT_COOLDOWN_MINUTES` | `60` | An open alert seen again does not send another Telegram message before these minutes |
| `INVENTORY_STUCK_ORDER_MINUTES` | `25` | A paid/processing order waiting longer opens an `order_stuck` alert |
| `TOPIX_LOW_BALANCE_THRESHOLD`, `LIMBLOX_LOW_BALANCE_THRESHOLD` | `5.00` | Below this balance (USD) the owner gets a Telegram message. The limit on `/admin/suppliers` counts instead, once it is saved there |
| `QUEUE_CONNECTION`, `CACHE_STORE` | `redis` | Keep both on Redis. They must stay paired so an order alert is not lost during a crash |

Never set `INVENTORY_GUARD=enforce` with stale stock data or unverified mappings. Never set `INVENTORY_ROUTING_ENABLED=true` before the owner has confirmed 2FA.

---

## 3. Safe rollout sequence

Run the steps in order. After each step verify the result before changing the next flag. Change flags only in `.env.production`, then run `dc up -d`.

### Step 1 — Deploy migrations with all flags at safe defaults

1. Confirm `.env.production` has `INVENTORY_SYNC_ENABLED=false`, `INVENTORY_GUARD=off`, `INVENTORY_ROUTING_ENABLED=false` (and the default alert timers if not set).
2. Back up the database first: `~/backup.sh`.
3. Deploy:
   ```bash
   cd ~/piphoptopup && git pull
   cd docker
   dc build
   dc run --rm php php artisan migrate --force
   dc up -d
   curl -s https://api.piphoptopup.com.de/healthz
   ```
4. On a database from before 29 December 2026, run once:
   ```bash
   dc exec php php artisan inventory:map-packages
   ```
   Expected output names the number of packages per supplier, for example `topix: N packages`, `limblox: N packages`. It asks no supplier and changes nothing for customers.
5. Check `dc ps`: all containers `running`; `nginx`, `php`, `mysql`, `redis` healthy.

Expected: `/healthz` returns 200 with `"database":"ok"` and `"redis":"ok"`. Storefront, checkout and delivery work as before.

Rollback: if the old application code cannot read the new tables, restore the backup from before Step 1. Do not run `php artisan db:wipe` or `migrate:fresh` in production.

### Step 2 — Verify supplier mappings

1. Open `https://<domain>/admin/suppliers` (`អ្នកផ្គត់ផ្គង់`).
2. For every package on sale, check the Topix and LimbLox mapping is `បានផ្ទៀងផ្ទាត់` (verified), points to the correct product/SKU, and has current stock data.
3. Correct unverified or disabled mappings. A mapping that is `មិនទាន់ផ្ទៀងផ្ទាត់` or `បានបិទ` blocks the package when `INVENTORY_GUARD=enforce`.
4. For Topix, check the key and connection without ordering anything:
   ```bash
   dc exec php php artisan topix:check --userid=<your MLBB ID> --serverid=<your zone>
   ```
   Expected: balance, fields and player name; no order is created. For Robux packages use `--game=robux_viaid` with a Roblox username.

Rollback: mappings are configuration only; wrong mappings do not send orders. Correct them in `/admin/suppliers` before enabling the guard.

### Step 3 — Enable stock sync and verify monitoring and alerts

1. Set `INVENTORY_SYNC_ENABLED=true` in `.env.production` and run `dc up -d`.
2. Verify the scheduler tasks:
   ```bash
   dc exec php php artisan schedule:list
   ```
   Look for `inventory:dispatch-due`, `alerts:sweep`, `alerts:check-stuck-orders`, `payments:poll-pending`, `topix:poll-pending`. `inventory:dispatch-due` is a scheduler task, not an Artisan command; it runs every minute only while `INVENTORY_SYNC_ENABLED=true`.
3. Verify one queue worker and the scheduler are running:
   ```bash
   dc ps
   dc logs --since 5m scheduler
   dc logs --tail 50 queue
   ```
4. Open `/admin/inventory` (`ពិនិត្យស្តុក`). Expected: Topix and LimbLox cards show health (`ដំណើរការល្អ`, `មានបញ្ហាខ្លះ`, `ប្រើមិនបាន`, `មិនដឹង`), fresh data (`ទិន្នន័យថ្មី`) and synchronization runs. Topix checks every 30 minutes (fresh for 90); LimbLox every minute (fresh for 5). You can press `ពិនិត្យឥឡូវនេះ` to refresh by hand.
5. Open `/admin/inventory/history` (`ប្រវត្តិស្តុក`). Expected: observations and sync runs appear.
6. Open `/admin/alerts` (`ការជូនដំណឹង`) and confirm a Telegram test message reaches the admin chat. Check the outbox and stuck orders at once:
   ```bash
   dc exec php php artisan alerts:sweep
   dc exec php php artisan alerts:check-stuck-orders
   ```
   Expected output: `Queued: N` and `Waiting orders: N`.

Expected: fresh stock data for both suppliers, alerts visible, Telegram delivery recorded.

Rollback: set `INVENTORY_SYNC_ENABLED=false` and run `dc up -d`. The manual refresh button still works. With `INVENTORY_GUARD=enforce`, long-disabled sync makes data stale and blocks Topix packages with 503 `SUPPLIER_CHECK_UNAVAILABLE`; roll back the guard too if this lasts.

### Step 4 — Roll out the customer guard

1. Keep `INVENTORY_SYNC_ENABLED=true`.
2. Set `INVENTORY_GUARD=log` in `.env.production` and run `dc up -d`.
3. Watch the guard log while customers browse and order:
   ```bash
   dc exec php grep inventory.guard storage/logs/laravel-$(date -u +%F).log
   ```
   Each decision shows `stage` (`checkout` or `submission`), `action` (`would_block` in `log` mode, `blocked` in `enforce`) and `reason` (for example `stale`, `api_error`, `mapping_unverified`, `mapping_disabled`, `pool_too_small`, `live_quote_failed`). Nothing is blocked in `log` mode.
4. When the log has no unexpected `would_block` entries, set `INVENTORY_GUARD=enforce` and run `dc up -d`.
5. Verify: an unavailable package answers 409 `OUT_OF_STOCK` or 503 `SUPPLIER_CHECK_UNAVAILABLE` at checkout; an available package still sells.

In `enforce` mode:
- Fresh Topix price list that does not list the product → 409 `OUT_OF_STOCK`.
- Fresh LimbLox pool that cannot fill `pool_units` (or `max_per_order`) → 409 `OUT_OF_STOCK`.
- Stale or failed stock data, missing/disabled/unverified mapping, or a failed live quote → 503 `SUPPLIER_CHECK_UNAVAILABLE`.
- No internal supplier detail is shown to the customer.

Rollback: set `INVENTORY_GUARD=off` and run `dc up -d`. Blocking stops at once; orders can be created without the stock check.

### Step 5 — Owner and 2FA, then manual supplier routing

Keep `INVENTORY_ROUTING_ENABLED=false` until every item below is complete.

1. Promote the owner admin (this ends all open logins of that admin):
   ```bash
   dc exec php php artisan admin:owner <owner-email>
   ```
2. Create the TOTP secret:
   ```bash
   dc exec php php artisan admin:two-factor-setup <owner-email>
   ```
   Add the printed secret or `otpauth://` URI to an authenticator app. The secret is shown once; never paste it into chat, tickets or logs.
3. Confirm a current 6-digit code (this ends all open logins of that admin):
   ```bash
   dc exec php php artisan admin:two-factor-confirm <owner-email> <6-digit-code>
   ```
4. Sign out of `/admin` and sign in again as the owner, entering the code in `លេខកូដ 2FA (បើបានបើក)`. While the flag is still off, the routing panel answers 403 `ROUTING_DISABLED`; that is expected.
5. Set `INVENTORY_ROUTING_ENABLED=true` in `.env.production` and run `dc up -d`.
6. Open `/admin/orders/{id}` (`ការបញ្ជាទិញ`) for a paid order in `processing` or `manual_review` that was never sent to a supplier. Expected: the manual routing panel (`ជ្រើសរើសអ្នកផ្គត់ផ្គង់ដោយដៃ`) shows verified candidates and no 403 error.
7. Test approval on a controlled eligible order if required. The owner must confirm the dialog; `robux_viaid:*` to Topix also needs `កំណត់ចំណាំការយល់ព្រមរបស់អតិថិជន` (D4).

Rollback: set `INVENTORY_ROUTING_ENABLED=false` and run `dc up -d`. New approvals answer 403 `ROUTING_DISABLED`. A decision already submitted continues through the normal supplier flow; `reconciliation_required` stays manual and must not be re-sent.

---

## 4. Daily and weekly health checks

### Daily (after deploy and every morning)

| Check | Command / page | Expected |
|---|---|---|
| Health | `curl -s https://api.piphoptopup.com.de/healthz` | 200, database and Redis `ok` |
| Containers | `dc ps` | All running; `mysql`, `redis`, `php`, `nginx` healthy |
| Queue failures | `dc exec php php artisan queue:failed` | Empty, or only understood failures with a recovery note |
| Scheduler / queue logs | `dc logs --since 10m scheduler`; `dc logs --tail 50 queue` | No repeated errors; payments and Topix polls running |
| Payment check | `dc exec php php artisan payments:poll-pending` | `Checked: N, confirmed: N, errors: 0` normally |
| Topix poll | `dc exec php php artisan topix:poll-pending` | `Checked: N, settled: N, errors: 0` normally |
| Alert outbox | `dc exec php php artisan alerts:sweep` | `Queued: N`; Telegram failures are retried, not lost |
| Stuck orders | `dc exec php php artisan alerts:check-stuck-orders` | `Waiting orders: N`; investigate any order in the list |
| Stock Monitoring | `/admin/inventory` | Topix and LimbLox fresh health; no unexpected `ទិន្នន័យចាស់` or `ប្រើមិនបាន` |
| Alerts | `/admin/alerts` and `/admin/action-center` | Open critical/high alerts triaged; duplicate reminders respect the 60-minute cooldown |
| Supplier keys | `dc exec php php artisan topix:check` | Balance and fields readable; no `INVALID_KEY` |

`scheduler` runs `payments:poll-pending` and `topix:poll-pending` every 10 seconds, `inventory:dispatch-due` every minute when sync is enabled, `alerts:sweep` and `alerts:check-stuck-orders` every minute, and prunes old inventory data daily at 04:10 Cambodia time. Check `dc exec php php artisan schedule:list` if a task seems missing. Do not add a second scheduler or cron job.

### Weekly

- Review `/admin/inventory/history` (`ប្រវត្តិស្តុក`) for growing sync failures, price changes and unexplained out-of-stock periods.
- Review `/admin/alerts` for acknowledged alerts that stay open too long; resolve them with a note.
- Review `/admin/action-center` (`មជ្ឈមណ្ឌលសកម្មភាព`) order issues and routing decisions with `reconciliation_required`.
- Run the backup restore test from `DEPLOYMENT.md` Section 9 (into `restore_test`, never the live database).
- Check Topix and LimbLox balances and the Telegram bot; rotate keys only through `.env.production` and `dc up -d`.
- Check `dc logs --since 24h php | grep -E 'routing\.|supplier\.|alerts\.|inventory\.guard'` for unexpected errors; secrets are redacted by the app.

### Freshness and alert behaviour

- Topix data is fresh for 90 minutes and checked every 30 minutes; LimbLox data is fresh for 5 minutes and checked every minute.
- A stale or failed check is **not** out of stock. Alerts mark `sync_failure`, `supplier_degraded` (`មានបញ្ហាខ្លះ`) or `supplier_unavailable` (`ប្រើមិនបាន`). Three failed checks in a row or a rejected key make the API unavailable.
- An open alert that is seen again updates the same alert and sends no new Telegram message until `INVENTORY_ALERT_COOLDOWN_MINUTES` (default 60) has passed.
- Stock alerts resolve when stock returns (`stock_restored`, `មកវិញហើយ`), supplier alerts when health recovers (`supplier_recovered`). A stock alert stays open during `API_ERROR`; it is not converted to another type.
- The dashboard is the source of truth. Telegram is only a notification channel.

---

## 5. Incident and recovery procedures

### 5.1 Customers receive 503 `SUPPLIER_CHECK_UNAVAILABLE`

Meaning: the backend cannot prove the package is available. This is a safety block, not a sale.

Common causes:
- Stock data is stale (`ទិន្នន័យចាស់`) or the last sync failed (`API_ERROR`), and `INVENTORY_GUARD=enforce`.
- The package mapping is missing, `មិនទាន់ផ្ទៀងផ្ទាត់` (unverified) or `បានបិទ` (disabled).
- Topix price list or fields could not be read, or the Topix key/quota failed.
- LimbLox live quote failed while the pool data was stale or failed (D2).
- The package is inactive or the SKU does not match the mapping.

Do:
1. Open `/admin/inventory` (`ពិនិត្យស្តុក`) and `/admin/suppliers` (`អ្នកផ្គត់ផ្គង់`). Check health, freshness and mapping state.
2. Run `dc exec php php artisan topix:check` (read-only; no order) and check `dc logs --tail 100 queue` / `dc logs --since 10m scheduler`.
3. Inspect guard decisions:
   ```bash
   dc exec php grep inventory.guard storage/logs/laravel-$(date -u +%F).log
   ```
   `reason` names the cause; `action: blocked` in `enforce`, `would_block` in `log`.
4. Fix the cause: correct the mapping in `/admin/suppliers`, refresh manually with `ពិនិត្យឥឡូវនេះ`, verify `INVENTORY_SYNC_ENABLED=true` and a single healthy queue worker, or correct the supplier key in `.env.production` then `dc up -d` (a rejected Topix key waits 60 minutes before the scheduler retries; the manual refresh works sooner).
5. If customers must be able to buy while the cause is investigated, set `INVENTORY_GUARD=off` and run `dc up -d`. This removes the protection; re-enable `enforce` as soon as possible.

Do not: bypass the guard by editing database stock rows to fake fresh data, or put supplier keys in the frontend or logs.

### 5.2 `OUT_OF_STOCK` (409) vs `SUPPLIER_CHECK_UNAVAILABLE` (503)

| Answer | Meaning | Example | Customer action |
|---|---|---|---|
| `OUT_OF_STOCK` (409) | Supplier evidence confirms it cannot sell this package now | Topix product missing from a fresh price list; LimbLox fresh pool cannot fill `pool_units` | Choose another package or wait |
| `SUPPLIER_CHECK_UNAVAILABLE` (503) | Nobody can prove availability right now | Stale/failed data, unverified/disabled mapping, failed price list or live quote | Try again later |
| `DELIVERY_UNAVAILABLE` (503) | Package cannot be delivered for another reason | Mock driver in production, wrong SKU, supplier balance/price problem; not the guard | Try later or contact support |

**limblox.com/live shows more Robux than one route in our panel.** That page adds all routes. `/admin/packages?game=roblox` and `/admin/inventory` show them apart: Instant Transfer (seconds), Group Payout (only for members of 3 to 14 days) and Gamepass (pending for 5 to 7 days, without a total). To see the truth without our app: `curl -sN -m 5 https://limblox.com/api/v1/stream/market | head -c 400`, and look at `totalAvailableRobux` of `instant` and `group`. When a route is empty, there is nothing to repair. Its sale opens again within a minute after Limblox has stock, and customers can buy by another route meanwhile.

An API failure must never be shown as out of stock. Never change an `OUT_OF_STOCK` alert to a check failure by hand; let the next sync decide.

### 5.3 Routing decision `reconciliation_required`

Meaning: the owner approved routing, the order was claimed, and the supplier answer was a timeout or unclear. The supplier **may** have the order.

State in the app:
- Decision status `reconciliation_required`, `outcome_code: reconciliation_required`, still active.
- Order `manual_review`, `failure_reason: delivery_unclear`, with `fulfillment_supplier` and `fulfillment_request_ref` saved.
- Admin alert sent. No automatic retry and no second supplier submission.

Procedure:
1. Do **not** approve the order again. The API answers 409 `ROUTING_DECISION_EXISTS` or `ORDER_NOT_ROUTABLE`; the database allows only one active decision per order.
2. Do **not** place a replacement order for the customer at the supplier portal. That can deliver twice.
3. Check the supplier portal:
   - Topix: search by our reference from `/admin/orders/{id}` (`លេខយោងអ្នកផ្គត់ផ្គង់` / `fulfillment_request_ref`, prefix `TOPUKH-…`), or by order number in the supplier report.
   - LimbLox: check `externalId` = our order number and the saved request reference, and the balance/order status.
4. Wait for the supplier webhook or the normal Topix/Limblox status question when it is running. A late success can still complete the order safely; a late failure still alerts the admin.
5. If the supplier confirms it has no such order, settle the order by hand on `/admin/orders/{id}` (`ការបញ្ជាទិញ`) with a note saying what the supplier portal showed (API 5.4 needs a note for `delivery_unclear`). Never mark it completed before checking. If the supplier delivered, complete it; if not, mark it failed and refund the customer as support decides.

Related outcomes:
- `refused`: the supplier clearly refused the first try. Order is `manual_review` with `failure_reason: supplier_failed`; the saved request reference stays, so the order cannot be routed again. Settle by hand (deliver another way or refund) after checking the portal.
- `failed`: the supplier was never claimed (for example configuration broke after approval). A failed delivery attempt exists; settle by hand.
- `submitted` + `accepted` / `pending`: normal delivery. Topix reports later through `topix:poll-pending` or webhook; LimbLox is polled by `FulfillOrderJob`/webhook. Do nothing.

Never use routing as an experiment to compare suppliers. Never send to both suppliers.

### 5.4 Routing panel answers 403

| Code | Cause | Fix |
|---|---|---|
| `ROUTING_DISABLED` | `INVENTORY_ROUTING_ENABLED=false` | Complete owner + 2FA (Section 3 Step 5), then set `true` and `dc up -d` |
| `ROUTING_OWNER_ONLY` | Signed-in admin is not the owner | Run `dc exec php php artisan admin:owner <owner-email>`; the admin must sign in again |
| `ROUTING_2FA_REQUIRED` | Owner token has no verified 2FA (logged in without a code on a trusted device, logged in before confirmation, or 2FA not confirmed) | Sign out and sign in again with the current 6-digit code; if 2FA is not set up, run `admin:two-factor-setup` then `admin:two-factor-confirm`; if never confirmed, `two-factor-setup` works again |

Other routing errors:
- 422 `ROUTING_CONSENT_REQUIRED`: Robux order to Topix without a non-empty `customer_consent_note` (D4). Get the customer's agreement first.
- 422 `ROUTING_CANDIDATE_INVALID`: mapping not verified for this package/supplier, or the preferred supplier chosen.
- 409 `ROUTING_REVALIDATION_FAILED`: live check failed right before sending; no supplier order was sent. Refresh candidates and try later.
- 409 `ROUTING_DECISION_EXISTS` / `ORDER_NOT_ROUTABLE`: order already has an active decision, was sent/bound, has an attempt, payment mismatch or unclear delivery.

**Lost phone / lost 2FA (owner):** there is no self-service reset. Do this with the owner's identity verified and a fresh backup:
1. Set `INVENTORY_ROUTING_ENABLED=false` and run `dc up -d` if routing was already enabled.
2. Run `~/backup.sh`.
3. On the server, clear the owner's old 2FA fields and tokens (backup first; typing wrong email/table changes is dangerous):
   ```bash
   dc exec php php artisan tinker
   ```
   ```php
   $u = App\Models\User::where('email', '<owner-email>')->firstOrFail();
   $u->forceFill(['two_factor_secret' => null, 'two_factor_confirmed_at' => null])->save();
   $u->tokens()->delete();
   $u->trustedDevices()->delete();
   ```
4. Run `admin:two-factor-setup <owner-email>` and `admin:two-factor-confirm <owner-email> <code>` with the new phone.
5. Sign in again with a code, verify the routing panel, then set `INVENTORY_ROUTING_ENABLED=true` and `dc up -d`.
Until 2FA is confirmed again the routing gate returns 403 `ROUTING_2FA_REQUIRED`.

**Lost or stolen device (admin):** a remembered browser logs in without a 2FA code for 30 days, but still needs the password. End its access, and every open login of this admin, at once:
```bash
dc exec php php artisan admin:trusted-devices-revoke <admin-email>
```
Then change the password with `admin:password <admin-email>` if somebody may know it.

### 5.5 Stuck orders (M2 alert `order_stuck`)

- `alerts:check-stuck-orders` runs every minute and opens/updates `order_stuck` for `paid`/`processing` orders older than `INVENTORY_STUCK_ORDER_MINUTES` (default 25), and resolves the alert when the order leaves those statuses.
- Topix orders wait up to 20 minutes for normal top-ups, and up to 8 days for Robux (`topix:poll-pending` asks every 10 seconds and limits its batch; the job/cursor continues). For Robux on Topix, a long wait is expected; do not resend.
- LimbLox Robux orders are asked again after 60, 60, 60, 120, 300, 300, 300 seconds (about 20 minutes). After the last try the order goes to `manual_review` with `delivery_unclear` and the admin chat gets `DELIVERY UNCLEAR`.
- Procedure: open the alert or `/admin/action-center`, open `/admin/orders/{id}`, check delivery attempts, supplier reference and the supplier portal first. If the supplier clearly has no order or delivered it, settle by hand with a clear note (5.4 API / UI). Never place a duplicate order. If the order was routed, follow Section 5.3 as well.

### 5.6 Alert delivery failures (Telegram)

Inventory alerts are first written to `inventory_alerts` and `notification_deliveries` in the same database transaction. `DeliverAlertNotificationJob` sends the Telegram message. A failure records `status: FAILED`, `last_error`, `attempts` and `next_attempt_at`; `alerts:sweep` runs every minute and queues due rows again (backoff 1, 2, 4, … up to 60 minutes). A dead worker or Telegram outage loses nothing; the dashboard still shows the alert.

Check:
```bash
dc logs --tail 100 queue
dc logs --tail 100 php
dc exec php php artisan alerts:sweep
dc exec php php artisan queue:failed
```
Optional read-only inspection:
```bash
dc exec php php artisan tinker
```
```php
App\Models\NotificationDelivery::where('status', 'FAILED')->latest()->limit(10)->get(['id', 'inventory_alert_id', 'attempts', 'next_attempt_at', 'last_error']);
```
Fix:
- Wrong/empty `TELEGRAM_BOT_TOKEN` or `TELEGRAM_ADMIN_CHAT_ID`: correct `.env.production`, run `dc up -d`. The admin must have started the bot chat.
- Telegram rate limit: the app honours `retryAfter`; wait for the sweep.
- Queue job failed before reaching the outbox handler: repair the cause, then `dc exec php php artisan queue:retry <id>` (or `all` when appropriate). The outbox sweep still retries the delivery row.
- Never log or paste the bot token. `AlertOutbox::safe()` replaces it with `***` in stored errors.

Order alerts use a separate path (`AlertQueue` / `SendOrderTelegramNotificationJob`), see Section 7. Failure of an inventory alert must not block customer checkout or delivery.

### 5.7 Low balance at Topix or LimbLox

The app reads both balances every 5 minutes and after every order. Below the limit, Telegram gets `សមតុល្យអ្នកផ្គត់ផ្គង់ជិតអស់ / Low supplier balance`, and every page of the admin panel has a yellow warning.

1. Add money to the wallet at the supplier. Within 5 minutes Telegram gets `Balance Restored`, and the warning disappears.
2. Too many or too late messages: change the limit on `/admin/suppliers` (`អ្នកផ្គត់ផ្គង់`).
3. The balance there is old: the supplier does not answer, or its key is missing. See 5.8.

### 5.8 Stock sync failures, keys, balance and limits

| Symptom | Check / action |
|---|---|
| `/admin/inventory` shows `ទិន្នន័យចាស់`, `មានបញ្ហាខ្លះ` or `ប្រើមិនបាន`; alerts `sync_failure` / `supplier_degraded` / `supplier_unavailable` | `dc logs --tail 100 queue`, `dc logs --since 10m scheduler`; `/admin/inventory/history` shows run errors; press `ពិនិត្យឥឡូវនេះ` to refresh by hand. Fix the cause; next scheduler runs retry with backoff (Topix 5→30 min; LimbLox 1→15 min) |
| `INVALID_KEY` / alert `SupplierAccessDenied` | Check `TOPIX_API_KEY` / `LIMBLOX_API_KEY` in `.env.production`; `dc up -d`. Topix also needs the server domain and IP registered in its Config tab (`TOPIX_ORIGIN`). Verify with `dc exec php php artisan topix:check`. A rejected key is retried by the scheduler after 60 minutes; manual refresh works sooner |
| Low balance alert (`low_supplier_balance`) | Top up the Topix or Limblox account. Outstanding orders fail with `DELIVERY_UNAVAILABLE`; do not change package prices to hide it |
| Topix rate limit / slow sync | Topix allows 20 questions per minute; 12 are reserved for open orders/customers (`inventory.topix_reserved_questions`). Stock checks are paced and honour `Retry-After`; do not press refresh repeatedly from several browsers. The scheduler queues one scope per supplier at a time |
| LimbLox `low_stock` alert | Shared pool at or below 5,000 Robux (`inventory.limblox_low_stock`, D9). The pool is shared by all customers; it is not a package count. Top up the LimbLox balance; stock sync checks every minute |
| Sync stuck in `queued`/`running` | Check `dc ps` and the single queue worker: `dc logs --tail 100 queue`. A run older than 5 minutes is treated as abandoned. Do not run a second worker |

Never put supplier keys in the frontend, an admin note, a ticket or a chat. Change keys only in `.env.production` and restart with `dc up -d`.

---

### 5.9 Robux by Group Payout or Gamepass: start, stop, failed orders

**Start a route:** open `/admin/packages?game=roblox`. Press `កំណត់តម្លៃ` and enter the markup in percent. This makes the packages. Look at the prices in the list below, then press `បើកលក់`. **Stop it:** `ផ្អាកលក់`. Orders that are already paid are still delivered.

- Prices do not follow Limblox by themselves. When Limblox becomes more expensive than our price, orders are refused before the payment (503). Set the prices again.
- Group Payout: the customer must be a member of the group already, so few new customers can buy at once. The page shows them which groups to join and when to come back.
- **A failed Group Payout does not give our money back by itself.** The error of the order has a link to limblox.com. Claim it there within 30 days, and pay the customer back.
- **A failed Gamepass** is refunded to our balance. Usually the customer has changed or deleted the gamepass. Pay the customer back, or ask for a new gamepass and a new order.

### 5.10 Nexus (`gamecore`): nothing is sold, or an order waits

The supplier `gamecore` is the account on `nexus.amadeustech.dev`. It is not The Nexus, and not the company GameCore.

| What you see | What to do |
|---|---|
| The products say that the stock check is old | `INVENTORY_SYNC_ENABLED=true` must be set. Look at `/admin/inventory` for the last error. After 5 minutes without a good check, nothing of Nexus is sold |
| A product is out of stock, but Nexus lists it | Its status there is `degraded`: its orders fail more often. It comes back by itself |
| Customers get 503 `DELIVERY_UNAVAILABLE` for a card | The balance on `/admin/suppliers` is too low: add money at Nexus. Or the price of Nexus is above the sell price |
| The attempt says `INVALID_KEY` | The shop token is wrong, or somebody has made a new one in the Control Panel. The old one stops at once, for orders and for webhooks |
| `manual_review` with `delivery_unclear` and supplier Nexus | Look for our order number (`externalId` starts with it) in the Control Panel **before** anything else. For a card, take the code from there |
| The same, and the attempt says `DELIVERY_UNCONFIRMED` | Nexus does not know whether the customer has it, and has not charged us. Ask its support with the number of the order. Never deliver it again before the answer |
| `manual_review` with `supplier_failed` | Nexus has nothing, or has given the money back. The attempt in the order says why. Deliver by hand or pay the customer back |
| Instant Transfer comes from Nexus although Limblox has Robux | The stock check of Limblox fails or is older than 5 minutes |
| A customer says that a code does not work | Nexus usually asks for a continuous screen recording of the purchase and the activation, see `integrations/gamecore.md`, section 4 |

**Back to the version before Nexus:** first pause all of its products and wait until no order of it is open. The old version does not know this supplier, and its admin pages show an error while the row `gamecore` is in the table `suppliers`.

## 6. Emergency rollback flags

Edit `.env.production`, then run `dc up -d`. Wait for `dc ps` to show healthy containers.

| Flag | Emergency value | Immediate effect | Side effects to know |
|---|---|---|---|
| `INVENTORY_GUARD` | `off` | Checkout and supplier submission stop blocking on stock; customer 409/503 guard errors stop | No stock protection; orders for unavailable packages may be created |
| `INVENTORY_ROUTING_ENABLED` | `false` | Routing candidates/approval return 403 `ROUTING_DISABLED`; routing UI shows the disabled state | Already submitted decisions continue via normal supplier flow; `reconciliation_required` stays manual |
| `INVENTORY_SYNC_ENABLED` | `false` | Scheduler stops queueing stock sync; manual button still works | Data ages; with `INVENTORY_GUARD=enforce`, Topix packages become 503 `SUPPLIER_CHECK_UNAVAILABLE` after 90 minutes (LimbLox uses the live quote while stale). Do not keep the guard enforced with sync off for long |

Other emergency notes:
- Keep `QUEUE_CONNECTION=redis` and `CACHE_STORE=redis` paired. Never switch only one to `database`.
- Never scale the `queue` container or start a second worker/scheduler. If the queue is backed up, check the worker and Redis first; do not add workers.
- Never run `php artisan db:wipe` or `migrate:fresh` on production.
- If the old code must be restored after a schema change, restore the database backup from before the deploy when old code cannot handle the new tables (`DEPLOYMENT.md` Section 11).

---

## 7. Architecture invariants

### One queue worker and one scheduler

- Exactly **one** `queue` worker runs:
  `php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1 --max-time=3600`
- It stops hourly to free memory; Docker restarts it. Never scale it, never start a second worker, never add cron `schedule:run` next to the `scheduler`.
- Paid deliveries (`FulfillOrderJob`) use `high`. Order Telegram messages and inventory alert deliveries use `default`. Stock sync jobs use `low`; the scheduler only queues them.
- A second worker can take another job of the same order during a queue outage, lose the order lock, and lose the admin alert. The single worker is part of the safety design.

### `AlertQueue` isolation and durable inventory alerts

- **Order alerts** (`App\Services\Orders\AlertQueue`) are sent when an order fails or waits for an admin. They lock the order row while queued and keep a cache key to stop repeats. `AlertQueue::once()` throws when the queue cannot accept the job, so a webhook does not answer 2xx until the alert is queued. They use `SendOrderTelegramNotificationJob` on `default`.
- **Inventory alerts** (stock, supplier health, sync failure, stuck order) use the durable outbox: `inventory_alerts` and `notification_deliveries` are written in one transaction. `DeliverAlertNotificationJob` sends them on `default`; the scheduler runs `alerts:sweep` every minute so pending/failed deliveries are retried. Alert delivery failures are recorded and retried; they do not lose the alert and do not touch checkout, payments or supplier orders.
- Dashboard alerts are the source of truth; Telegram is an additional notification channel.

### Manual-first supplier routing

- Only the owner with verified 2FA can approve: `admin:owner`, `admin:two-factor-setup`, `admin:two-factor-confirm`, and the `owner:2fa` token ability.
- Only paid orders in `processing`/`manual_review` that were never sent or bound to a supplier are eligible (D3). Refused, timed-out and ambiguous attempts are rejected.
- Only verified mappings of Topix/LimbLox are compared, using health, freshness, cost/currency, expected margin and delivery constraints.
- Live revalidation runs outside the database transaction; then the order is locked and one decision saved. The database enforces at most one active decision per order (`active_order_id` unique).
- The order is submitted once through `SupplierClient::claim()`; the chosen supplier driver owns it. **No automatic failover. An order never moves to another supplier. Never submit to both suppliers.**
- An ambiguous timeout after a claim is `reconciliation_required`: the order goes to `manual_review`/`delivery_unclear`, an alert is sent, and nothing is retried automatically.
- D4: moving `robux_viaid:*` to Topix needs the customer's agreement recorded in `customer_consent_note` (Topix can take up to 7 days; Limblox 5–60 seconds).
- Decision evidence, consent note and outcomes are in `admin_audit_logs` (`routing.approved`, `routing.outcome`, `routing.revalidation_failed`); no supplier key or token is stored or returned.

### Decisions D1–D12 (owner approved 28 December 2026)

| # | Decision |
|---|---|
| D1 | Topix packages in a fresh price list may be sold and are shown as "Listed, stock unknown". Only packages missing from the list are blocked |
| D2 | When LimbLox stock is stale or its check fails, checkout asks for the live quote, as before. It blocks only when the live quote fails too |
| D3 | Only orders that were never sent to any supplier may be routed. An admin settles refused and unclear orders by hand |
| D4 | Robux Send may move to Topix only after the customer agrees, recorded in a note |
| D5 | Only the owner may approve routing. 2FA must be finished before Phase 7 is switched on |
| D6 | The admin panel stays light (`new-york`). `.dark` is only for the storefront |
| D7 | Add `admin_audit_logs`, and the alert for stuck orders (M2) in Phase 5 |
| D8 | Add the error codes `OUT_OF_STOCK` and `SUPPLIER_CHECK_UNAVAILABLE`. Keep `DELIVERY_UNAVAILABLE` |
| D9 | The low-stock threshold of LimbLox is 5,000 Robux |
| D10 | PR #35 (mock by default) is merged into `main` |
| D11 | TanStack Table comes later, and there is no Customers page |
| D12 | The specification and this report are in the repository |

---

## 8. Backup, restore and security reminders

- Back up daily with `~/backup.sh` and copy off the server with `rclone` (`DEPLOYMENT.md` Section 9). Test the restore once a month into `restore_test`; never restore over the live database without a maintenance decision.
- **Back up `APP_KEY` separately** in a password manager, never next to the database backup. Roblox PIN codes and the owner 2FA secret are encrypted with `APP_KEY`; without it they cannot be read.
- Before any migration, owner 2FA reset or emergency change, run `~/backup.sh`.
- Secrets (`APP_KEY`, DB/Redis passwords, Bakong/AnajakPay keys, Topix/LimbLox keys and webhook secrets, Telegram bot token, 2FA secret) stay only in `.env.production` on the server. Never commit `.env*`, paste them in chat, put them in admin notes or send them to the browser.
- The app redacts supplier keys, tokens and webhook secrets in logs and audit rows; API answers and the frontend bundle never include them. If a secret may have leaked, rotate it in the provider portal, update `.env.production`, run `dc up -d`, and review `admin_audit_logs` and logs.
- Keep `INVENTORY_ROUTING_ENABLED=false` until the owner has confirmed 2FA (Section 3 Step 5). Keep `INVENTORY_SYNC_ENABLED=false` and `INVENTORY_GUARD=off` as the safe defaults for any fresh deployment until their rollout steps are verified.
- Only `role:admin` accounts use the admin panel; routing additionally requires owner + verified 2FA. Do not share admin accounts or 2FA codes.
- Audit trail: `admin_audit_logs` records mapping changes, package/price changes, alert acknowledgements/resolutions, Action Center actions and routing decisions/outcomes. Laravel logs record admin order status changes (`admin.order.status_changed`) and routing outcomes without secrets.
- CI (`.github/workflows/backend.yml`) runs the SQLite suite, migrations, `/healthz` and Pint, and the MySQL 8 + Redis race suite so concurrency and locking tests are verified on every change; `.github/workflows/guard.yml` checks conflict markers, tracked env/key files, secret patterns and `docker/check-compose.php`.
- Run the MySQL concurrency suite by hand only against a test database, never production: from `backend/`, with test MySQL 8 + Redis settings, run `RACE_STORE=redis vendor/bin/phpunit -c phpunit.mysql.xml tests/Feature/Services/*RaceTest.php tests/Feature/Webhook/WebhookAlertRaceTest.php`. The exact list is in the CI step; the same tests skip on SQLite.
