# `ARCHITECTURE.md` — Ready to Copy-Paste

Below is the complete file. Save it as `ARCHITECTURE.md` in your GitHub repo root (or `/docs/ARCHITECTURE.md`).

---

```markdown
# ARCHITECTURE.md — Top-Up Game Web App (Cambodia)

> Single source of truth for system structure, tech stack, and runtime behavior.
> Read `PRD.md` first for product scope. This file explains **how** the system is built.

---

## 1. System Overview

```
┌─────────────┐      HTTPS       ┌──────────────┐
│  React SPA  │ ───────────────▶ │   Nginx      │
│  (Tailwind) │                  │  (reverse    │
└─────────────┘                  │   proxy)     │
                                 └──────┬───────┘
                                        │
                                 ┌──────▼───────┐
                                 │  PHP-FPM     │
                                 │  (Laravel)   │
                                 └──┬────┬───┬──┘
                                    │    │   │
                    ┌───────────────┘    │   └───────────────┐
                    │                    │                   │
              ┌─────▼─────┐        ┌─────▼─────┐       ┌─────▼─────┐
              │   MySQL   │        │   Redis   │       │  External │
              │  (data)   │        │  (queue)  │       │  APIs     │
              └───────────┘        └─────┬─────┘       └─────┬─────┘
                                         │                   │
                                   ┌─────▼─────┐       ┌─────▼─────┐
                                   │  Queue    │       │ Bakong    │
                                   │  Worker   │       │ Supplier  │
                                   │ (Laravel) │       │ Telegram  │
                                   └───────────┘       └───────────┘
```

**Data flow summary:**
1. User interacts with React SPA.
2. Nginx routes API calls to Laravel (PHP-FPM).
3. Laravel writes to MySQL, pushes jobs to Redis.
4. Queue workers call Supplier API + Telegram Bot.
5. `payments:poll-pending` asks the payment gateway (Bakong, AnajakPay or ABA PayWay) every 10 seconds whether unpaid orders were paid → triggers fulfillment. The webhooks of AnajakPay and PayWay are optional and make the app ask sooner.

---

## 2. Tech Stack

| Layer | Technology | Version | Notes |
|---|---|---|---|
| Backend | Laravel | 13.x | Unified API + Queue + Admin |
| Frontend | React | 19.x | SPA, Vite build |
| Styling | Tailwind CSS | 3.x | Utility-first |
| UI components | shadcn/ui | style `new-york` | Source files in `frontend/src/components/ui/`, see Section 11 |
| Animations | CSS and Motion | 15.x | Only its small `animate` (`motion/mini`), see Section 11 |
| Routing | React Router | 7.x | Checkout and admin pages |
| Admin auth | Laravel Sanctum | 4.x | Bearer tokens |
| Database | MySQL | 8.0 | InnoDB, utf8mb4 |
| Queue / Cache | Redis | 7.x | Laravel queue + cache |
| Web Server | Nginx | 1.25+ | Reverse proxy + static |
| PHP | PHP-FPM | 8.4 | |
| Container | Docker + Compose | latest | |
| Payment | Bakong Open API (KHQR), or AnajakPay. ABA PayWay for ABA Pay | v1 | Dynamic QR, and one question per order. See `API-CONTRACT.md` Sections 4.2, 4.4 and 4.6 |
| Supplier | Topix (MLBB, Free Fire, Robux, Roblox gift cards), Limblox (Robux Send only, Instant Transfer), Nexus (`gamecore`: Roblox gift cards, and Robux by username while Limblox has none), The Nexus or Smile.one (MLBB), FazerCards (Roblox codes) | - | Reseller APIs, see `API-CONTRACT.md` Section 7.1 and `Docs/integrations/limblox/` |
| Alerts | Telegram Bot API | - | Admin notifications |
| Testing | Postman | - | API collections per phase |

---

## 3. Docker Containers

This is the development setup (`docker-compose.yml`), which runs in mock mode. For real services on a development computer, see "Live mode" in Section 11. For production, see "Production deploy" there.

| Service | Image | Port | Volume | Purpose |
|---|---|---|---|---|
| `nginx` | nginx:1.25-alpine | 80, 5173 | `./docker/nginx/mock.conf` | Port 80: Laravel API. Port 5173: forwards to `node` |
| `php` | php:8.4-fpm | - | `./backend` | Laravel app |
| `mysql` | mysql:8.0 | - | `mock_mysql_data` | Database `topupkh_mock` |
| `redis` | redis:7-alpine | - | `mock_redis_data` | Queue + cache |
| `node` | node:20-alpine | - | `./frontend` | React dev server, forwards `/api` to `nginx` |
| `queue` | php:8.4-fpm | - | `./backend` | `queue:work` runner |
| `scheduler` | php:8.4-fpm | - | `./backend` | Scheduler: asks Bakong about payments and Topix about open orders, both every 10 seconds |

**Networks:** `app` is internal, so nothing in it can reach the internet. Only `nginx` is also in `edge`, to publish the ports on 127.0.0.1. It removes its default route before it starts, so it has no way out either. `setup` has internet, only for the two install services.
**Persistent volumes:** `mock_mysql_data`, `mock_redis_data`. Live mode and production have their own volumes.

---

## 4. Folder Structure

```
project/
├── backend/                          # Laravel application
│   ├── app/
│   │   ├── Console/Commands/
│   │   │   ├── PollPendingPaymentsCommand.php  # payments:poll-pending
│   │   │   ├── PollPendingTopixOrdersCommand.php # topix:poll-pending
│   │   │   ├── CheckTopixCommand.php           # topix:check, only asks questions
│   │   │   └── MapPackagesCommand.php          # inventory:map-packages, links packages to the products of the suppliers
│   │   ├── Http/
│   │   │   ├── Controllers/
│   │   │   │   ├── Api/              # Public API (lookup, orders)
│   │   │   │   └── Admin/            # Admin panel controllers
│   │   │   ├── Middleware/
│   │   │   │   └── EnsureAdminRole.php   # role:admin, runs after auth:sanctum
│   │   │   └── Requests/             # Form validation
│   │   ├── Models/                   # Eloquent models
│   │   ├── Support/
│   │   │   └── BusinessDay.php       # What "a day" is: midnight to midnight in Cambodia
│   │   ├── Services/                 # Business logic
│   │   │   ├── Admin/
│   │   │   │   ├── AdminAuthService.php     # Admin login with a 12-hour token, and logout
│   │   │   │   ├── AdminOrderService.php    # Lists and shows orders, settles orders in manual review
│   │   │   │   ├── AdminPackageService.php  # Lists, creates and edits packages with their cost price, pauses the sale of Robux
│   │   │   │   ├── AdminPinService.php      # Lists the Roblox PINs with masked codes, and adds new ones
│   │   │   │   └── DailyReportService.php   # Revenue, cost and profit of one day in Cambodia
│   │   │   ├── Health/
│   │   │   │   └── HealthCheckService.php   # Database and Redis check for GET /healthz
│   │   │   ├── Games/
│   │   │   │   ├── GameService.php       # Lists active games for GET /api/games, and says whether Robux are in stock
│   │   │   │   ├── PackageService.php    # Lists active packages for GET /api/packages
│   │   │   │   ├── PlayerLookupService.php # Shared by all games: picks the lookup driver, 5-minute cache, no mock in production
│   │   │   │   ├── MlbbService.php       # MLBB player lookup by User ID and Zone ID
│   │   │   │   ├── FreeFireService.php   # Free Fire player lookup by UID
│   │   │   │   ├── RobloxService.php     # Roblox account lookup by username, only for Robux
│   │   │   │   ├── RobloxProfileService.php # Reads a public account at Roblox itself: name, picture, age, banned or not
│   │   │   │   └── Lookup/
│   │   │   │       ├── MockMlbbLookupDriver.php  # Fake lookup for development and tests
│   │   │   │       ├── SmileOneMlbbLookupDriver.php # MLBB player name from Smile.one (unverified protocol)
│   │   │   │       ├── TheNexusLookupDriver.php  # Always fails, because The Nexus has no player lookup
│   │   │   │       ├── TopixLookupDriver.php     # MLBB and Free Fire player names from Topix
│   │   │   │       ├── TopixRobloxLookupDriver.php # Roblox account from Roblox, and Topix must accept it too
│   │   │   │       ├── RobloxLookupDriver.php    # Roblox account from Roblox, without asking Topix
│   │   │   │       ├── MockFreeFireDriver.php    # Fake lookup for Free Fire
│   │   │   │       └── MockRobloxDriver.php      # Fake lookup for Roblox usernames
│   │   │   ├── Payment/
│   │   │   │   ├── BakongService.php        # Payment QR through the driver set in BAKONG_DRIVER
│   │   │   │   ├── MockBakongDriver.php     # Fake KHQR and fake payment check until Bakong credentials exist
│   │   │   │   ├── RealBakongDriver.php     # Bakong Open API
│   │   │   │   ├── AnajakPayDriver.php      # AnajakPay builds the QR and finds its payment
│   │   │   │   ├── KhqrGenerator.php        # Builds the text of a KHQR, and reads one
│   │   │   │   ├── PaymentConfirmationService.php # Records a confirmed payment and queues the next job
│   │   │   │   ├── PaymentMismatchService.php # Flags orders with a wrong payment, and settles them
│   │   │   │   ├── PaymentPollingService.php # Asks the gateway about pending orders
│   │   │   │   ├── PaymentAlertService.php  # Admin alerts about payments
│   │   │   │   └── ExchangeRateService.php  # Converts USD prices to KHR
│   │   │   ├── Payments/
│   │   │   │   └── Drivers/
│   │   │   │       └── AbaPayWayDriver.php  # ABA Pay: ABA PayWay builds the QR and the link to the app, and finds the payment
│   │   │   ├── Orders/
│   │   │   │   ├── OrderService.php         # Creates orders and returns their status to guests
│   │   │   │   ├── OrderNumberService.php   # Issues TKH-YYYYMMDD-NNNN numbers
│   │   │   │   ├── OrderProfitService.php   # Cost and profit of one order, from its cost snapshot
│   │   │   │   ├── OrderPinService.php      # Shows a delivered PIN to the customer who has the public token
│   │   │   │   ├── AlertQueue.php           # Alerts about supplier reports: a webhook gets no 2xx before the queue has them
│   │   │   │   ├── OrderNotificationService.php # Queues the Telegram messages: paid, delivered
│   │   │   │   └── FulfillmentService.php   # Delivers paid orders through the supplier of the game
│   │   │   ├── Roblox/
│   │   │   │   ├── PinStockService.php      # Reserves, uses and counts gift card codes under row locks
│   │   │   │   └── Suppliers/
│   │   │   │       ├── TopixPinSupplier.php      # Buys a gift card in Robux for an order, and reads its code
│   │   │   │       └── FazerCardsPinSupplier.php # Buys a gift card code for an order when our stock has none
│   │   │   ├── Notification/
│   │   │   │   ├── TelegramService.php      # Admin alerts through the driver set in TG_DRIVER
│   │   │   │   ├── LogTelegramDriver.php    # Writes alerts to the application log
│   │   │   │   └── RealTelegramDriver.php   # Sends alerts with the Telegram Bot API
│   │   │   ├── Suppliers/                   # Topix and Limblox
│   │   │   │   ├── TopixService.php         # The Topix API, one method per endpoint
│   │   │   │   ├── TopixCatalog.php         # Our games and SKUs at Topix, with prices, fields and balance from a short cache
│   │   │   │   ├── TopixSupplierDriver.php  # Checks a package before the payment, and orders it after the payment
│   │   │   │   ├── TopixOrderService.php    # Settles orders from the webhook, or asks Topix when no webhook comes
│   │   │   │   ├── TopixWebhookSignature.php # Checks X-Topix-Signature
│   │   │   │   ├── LimbloxService.php       # The Limblox API for Robux Send: balance, quote, smart order, order status
│   │   │   │   ├── LimbloxSupplierDriver.php # Checks Robux Send before the payment, and buys by Instant Transfer
│   │   │   │   ├── LimbloxOrderService.php  # Handles POST /api/webhooks/limblox as a hint, then reads GET /orders/{id}
│   │   │   │   ├── LimbloxWebhookSignature.php # Checks webhook-id, webhook-timestamp and webhook-signature
│   │   │   │   └── GameCore*.php            # Nexus Shop API: catalog, orders and webhook. MockGameCore answers in mock mode
│   │   │   ├── ActionCenter/
│   │   │   │   ├── ActionCenterService.php # One feed of active alerts and actionable orders, with notes and timeline
│   │   │   │   └── ActionCenterText.php    # Khmer title, description and safe next step of each issue
│   │   │   ├── Alerts/
│   │   │   │   ├── InventoryAlertService.php # Stock, supplier health and stuck order alerts, with dedup and cooldown
│   │   │   │   ├── AlertOutbox.php          # Drafts and sweeps the Telegram deliveries, with backoff
│   │   │   │   ├── AlertMessage.php         # The escaped text of the Telegram message
│   │   │   │   └── SupplierHealthEvaluator.php # The health of a supplier API from its latest checks
│   │   │   ├── Inventory/
│   │   │   │   ├── SupplierCapabilities.php # What each supplier can tell us, with the evidence
│   │   │   │   ├── SupplierMappingService.php # Links packages to the products of the suppliers
│   │   │   │   ├── SellabilityGuard.php    # Decides if a package can be sold (INVENTORY_GUARD: off, log, enforce)
│   │   │   │   ├── SupplierStockReader.php # Asks a supplier about its stock, one short request
│   │   │   │   ├── StockSyncService.php     # Runs, locks, status, health and changes
│   │   │   │   └── StockMonitorService.php  # Reads the stock for the admin panel
│   │   │   └── Supplier/
│   │   │       ├── SmileOneService.php      # Delivery through SUPPLIER_DRIVER, and ROBLOX_SUPPLIER_DRIVER for Robux Send
│   │   │       ├── MockSmileOneDriver.php   # Fake delivery for development and tests
│   │   │       ├── SmileOneSupplierDriver.php # MLBB top-ups from Smile.one (unverified protocol)
│   │   │       ├── SmileOneProtocol.php     # Signs requests to Smile.one and recognizes a success
│   │   │       ├── TheNexusSupplierDriver.php # MLBB top-ups from The Nexus
│   │   │       ├── TheNexusCatalog.php      # Finds a product of The Nexus by its SKU, 10-minute cache
│   │   │       ├── SupplierClient.php       # Every request to a supplier: settings, key, errors, alerts, no double orders
│   │   │       └── RobloxPinDriver.php      # Delivers a gift card code from our own stock, or buys one
│   │   ├── Interfaces/               # Contracts
│   │   │   ├── PaymentInterface.php
│   │   │   ├── SupplierInterface.php
│   │   │   ├── PinSupplierInterface.php
│   │   │   ├── NotifierInterface.php
│   │   │   └── GameLookupInterface.php
│   │   ├── Jobs/                     # Queue jobs
│   │   │   ├── FulfillOrderJob.php
│   │   │   ├── NotifyAdminJob.php
│   │   │   ├── SendOrderTelegramNotificationJob.php
│   │   │   └── DeliverAlertNotificationJob.php # Sends one alert delivery to Telegram, on default
│   │   └── Exceptions/
│   ├── database/
│   │   ├── migrations/
│   │   └── seeders/                  # TopixPackageSeeder runs only by hand, because it asks Topix
│   ├── routes/
│   │   ├── api.php                   # Public API and admin API routes, and the webhook of Topix
│   │   └── web.php                   # Health check
│   ├── config/
│   ├── .env.example
│   └── composer.json
│
├── frontend/                         # React SPA
│   ├── src/
│   │   ├── pages/
│   │   │   ├── Checkout/             # 3-step guest checkout: player, package, payment
│   │   │   │   └── Roblox/           # Step 1 for Robux Send and gift cards, with the windows and drawings that help
│   │   │   └── Admin/                # Admin panel: login, orders, packages, daily report
│   │   ├── components/               # Reusable UI
│   │   │   └── ui/                   # shadcn/ui components in our colors and sizes
│   │   ├── lib/                      # cn(), which the shadcn/ui components use to join classes, and the spring animation
│   │   ├── api/                      # Axios client and one file per endpoint group
│   │   │   └── admin/                # Same for the admin API, with the Bearer token
│   │   ├── hooks/                    # useOrderPolling, useCountdown, useFetch, useMediaQuery, useAdminSession, useRobloxAccount
│   │   ├── testing/                  # Test data and a fake API for the admin tests
│   │   ├── utils/                    # Error texts, formats, player ID, last order on the device, admin session, moving background
│   │   └── main.jsx
│   ├── components.json               # Settings of the shadcn/ui command line tool
│   ├── index.html
│   ├── vite.config.js
│   └── package.json
│
├── docker/
│   ├── nginx/
│   │   ├── default.conf              # Development: API only
│   │   ├── production.conf           # Production: HTTPS, React pages and API
│   │   ├── security-headers.conf     # Production: headers for every answer
│   │   └── Dockerfile.prod           # Production: builds the React app into Nginx
│   ├── php/
│   │   ├── Dockerfile                # Development
│   │   ├── Dockerfile.prod           # Production: Laravel with its packages
│   │   ├── entrypoint.prod.sh        # Production: caches the settings at the start
│   │   ├── production.ini            # Production: PHP settings
│   │   └── production-fpm.conf       # Production: number of PHP processes
│   ├── docker-compose.yml            # Development in mock mode, no real services
│   ├── docker-compose.live.yml       # Development computer with real services and real money
│   ├── check-compose.php             # CI: fails when mock mode could reach a real service
│   ├── docker-compose.prod.yml       # Production
│   └── docker-compose.small.yml      # Added to it on our server with 1 CPU and 1 GB
│
├── scripts/server/                   # Setup, backup and SSH of our server (DEPLOYMENT.md, step 13)
├── .env.production.example           # Every production setting, without secrets
│
├── docs/
│   ├── PRD.md                        # Master PRD
│   ├── PRD-Phase1-MLBB.md
│   ├── PRD-Phase2-FreeFire.md
│   ├── PRD-Phase3-Roblox.md
│   ├── ARCHITECTURE.md               # THIS FILE
│   ├── DEPLOYMENT.md                 # How to put the app on a server
│   └── ROADMAP.md
│
├── postman/
│   └── collection.json
│
└── .github/
    └── workflows/
        └── deploy.yml                # Not written yet
```

**Responsibility of key folders:**
- `Services/` → external API logic (game lookup, payment, supplier). Never call HTTP directly from controllers.
- `Jobs/` → async work. Supplier calls ALWAYS go through a job.
- `Interfaces/` → contracts. New suppliers/gateways implement these without touching existing code.
- `Requests/` → input validation. Keeps controllers thin.

---

## 5. Request Flow (End-to-End)

```
[1] User enters MLBB User ID + Zone ID
      │  POST /api/mlbb/lookup
      ▼
[2] Laravel → MlbbService → MLBB API
      │  returns { ign, valid }
      ▼
[3] User selects package
      │  POST /api/orders  { game, package_id, player_id, zone_id }
      ▼
[4] Laravel creates order (status=pending_payment)
      │  calls BakongService → generates dynamic KHQR
      │  returns { order_number, khqr_string, amount_usd, amount_khr }
      ▼
[5] User scans KHQR & pays via any Bakong member bank
      ▼
[6a] PRIMARY: scheduler runs payments:poll-pending every 10 seconds
      │  Laravel → Bakong POST /v1/check_transaction_by_md5  (md5 of the QR string)
      │  continues after expires_at until Bakong clearly says "not paid"; a payment found too late → manual_review
      │  GET /api/orders/t/{public_token} asks the same about its own order, at most every 5 seconds
      │  Orders with a QR of AnajakPay: POST .../check-trans instead, at most every 3 seconds
      │  Orders with ABA Pay: PayWay POST .../check-transaction-2 instead, at most every 3 seconds
      │
[6b] OPTIONAL: AnajakPay → POST /api/webhooks/anajakpay
      │  Laravel verifies the hash, then asks as in 6a
      │  PayWay → POST /api/webhooks/payway. It has no signature, so Laravel trusts nothing in it and only asks as in 6a
      ▼
[7] PaymentConfirmationService (same code for 6a and 6b)
      │  locks the order row
      │  idempotency check: payment already stored?
      │  if new → update order status = paid
      │  dispatch FulfillOrderJob to Redis queue
      │  after the commit: dispatch SendOrderTelegramNotificationJob → admin chat: PAID
      ▼
[8] Queue worker runs FulfillOrderJob
      │  calls SmileOneService → supplier API
      │  Gift card: RobloxPinDriver → bought from Topix, or one code from pin_codes
      │  Topix: accepts the order and reports the result later → order stays in processing
      │         POST /api/webhooks/topix, or topix:poll-pending every 10 seconds → [9a], [9b] or [9c]
      │  Limblox (Robux Send, ROBLOX_SUPPLIER_DRIVER=limblox): POST /orders/smart with a UUID v4 Idempotency-Key
      │         → order stays in processing; FulfillOrderJob reads GET /orders/{id} after 60 seconds and more
      │         → completed, or manual_review (supplier_failed or delivery_unclear). POST /api/webhooks/limblox only makes it ask sooner
      ▼
[9a] Supplier success → order.status = completed
      │  supplier_ref saved
      │  SendOrderTelegramNotificationJob → admin chat: DELIVERED
      ▼
[10] Frontend polls GET /api/orders/t/{public_token}
      │  sees completed → shows success screen

[9b] Supplier failure / timeout → order.status = manual_review
      │  TelegramService → alert admin
      │  Admin resolves manually in panel

[9c] Topix reports an error for an order that it had accepted → order.status = failed
      │  TelegramService → alert admin, who pays the money back
```

---

## 6. Database Relationships

```
games (1) ─────< (N) packages
games (1) ─────< (N) orders
packages (1) ──< (N) orders
orders (1) ────< (N) transactions
orders (1) ────< (N) fulfillment_attempts
orders (1) ────< (N) pin_codes         [Roblox: one that counts, plus void ones]
suppliers (1) ─< (N) supplier_products
packages (1) ──< (N) package_supplier_mappings >── (1) supplier_products   [one for each supplier]
supplier_products (1) ─────< (N) stock_observations
suppliers (1) ─────< (N) supplier_sync_runs
supplier_sync_runs (1) ───< (N) stock_observations
suppliers (1) ─────< (N) inventory_alerts          [supplier, package, supplier_product and order are nullable]
inventory_alerts (1) ─< (N) notification_deliveries
users (1) ─────────< (N) admin_issue_notes         [linked to an alert, an order or both]
```

**Key design decisions:**
- `orders` vs `transactions` are separate: one order may have multiple payment attempts.
- `pin_codes` is the stock of Roblox gift card codes. `code` is encrypted with `APP_KEY`. The encrypted text is different every time, so `code_hash` (HMAC-SHA256 of the code, unique) finds a code that was added twice. A code has a value (`value_usd`) and no package: the SKU of the package (`RBX-PIN-10`) names the value. `value_usd` is `null` for a card in Robux: the app buys it from Topix for one order, so it is never in the stock.
- `fulfillment_attempts` has one row for every try to deliver an order, for all games. `orders.fulfillment_method`, `fulfillment_supplier` and `fulfillment_ref` describe the try that worked.
- `orders.fulfillment_supplier` is also the lock against double deliveries. A real supplier is saved there before it gets the order. While it is set, nobody else may deliver this order (see Section 9).
- `orders.fulfillment_request_ref` is the reference that we give to an order at Topix, and for Limblox the UUID v4 `Idempotency-Key`. It is saved together with `fulfillment_supplier` before the request. Every retry sends the same one, and the Topix webhook finds the order by it. The Limblox webhook finds the order by `fulfillment_ref` (the Limblox order ID).
- `orders.roblox_user_id` is the numeric Roblox user ID of a Robux Send order, saved from our own Roblox lookup when the order is created. Limblox delivers by this number, and never by the username.
- `package_supplier_mappings` says which product of Topix or LimbLox a package is. `SupplierMappingService` makes it from `packages.primary_sku`, which stays the source for deliveries. New mappings are `unverified`. LimbLox has one product, `instant_transfer`, because all customers share one stock of Robux, and `pool_units` is the amount of one sale.
- Every change of a mapping locks the row of its package first. So nobody can verify a product while another admin replaces it (`SupplierMappingRaceTest`).
- `suppliers` has no key and no setting. The two rows come with the migration.
- `admin_audit_logs` keeps who changed what. Rows are only added, in the transaction of the change.
- `inventory_alerts` is the durable alert for the admin panel. `open_key` is unique while the alert is `OPEN` or `ACKNOWLEDGED` (one active alert per problem; null after `RESOLVED`), so two processes that see the same problem at the same time open one alert (`AlertOutboxRaceTest`). Repeats update `last_seen_at`; a reminder delivery is created at most once per cooldown. Each alert writes a `PENDING` delivery in the same transaction. `notification_deliveries` is the Telegram outbox: a job sends each row; a failure records the attempt, the safe error and `next_attempt_at`, and the one-minute `alerts:sweep` queues due rows again. No database lock is open during the Telegram call. `suppliers.health` keeps the last health so that a change opens an alert.
- `alerts:check-stuck-orders` runs every minute in the scheduler. It opens an `order_stuck` alert for `paid` or `processing` orders that wait longer than `INVENTORY_STUCK_ORDER_MINUTES` and resolves the alert when the order leaves those statuses.
- **Action Center** (`ActionCenterService`) reads active alerts and actionable orders (`manual_review`, `payment_mismatch_flag`, or waiting `paid`/`processing` without an active alert) into one list, sorted by severity and age. It writes nothing to `orders`, `transactions` or the supplier fields. An order issue is acknowledged and resolved in `admin_issue_notes` (rows with `action` `acknowledged`/`resolved` and `metadata.issue_type`) and `admin_audit_logs`; internal notes use `action` `note`. An alert issue uses `AdminAlertService` as before. The timeline combines the notes, the alert transitions and the audit rows.
- `supplier_products` keeps the last status of each product. A failed check sets `API_ERROR` and keeps the last good quantity, cost and `observed_at`. `supplier_sync_runs` has one row for each request to a supplier. `active_key` is unique: while a run is queued or running, the database allows no second one for the same supplier and scope. `stock_observations` has one row per change only (and a quantity sample of LimbLox at most every 10 minutes), kept 90 days. Runs are kept 7 days.
- **One queue worker:** `SyncSupplierStockJob` runs on `low` with one request of at most 10 seconds and one try. The scheduler only queues jobs. The four price lists of Topix come one per minute, so its shared 20-per-minute budget stays with order polling, which gets 12 of them (`inventory.topix_reserved_questions`).
- `packages.delivery_type` says what the customer gets: `pin_stock` is a gift card code, `api_direct` goes into the account of the player. Roblox has both, so look at the package (`Package::isGiftCard()`) and not at the game.
- `games.robux_paused` is only used by Roblox. It stops the sale of Robux without a change of the packages, so gift cards stay on sale. When the sale starts again and every Robux package is inactive, all of them become active.
- **Routes of Robux** (`RobuxRoute`): the SKU names the route, `robux_viaid:` (Instant Transfer), `robux_group:` or `robux_gamepass:`. Each route has a shared stock in `supplier_products`. `supplier_products.is_paused` stops the sale of the last two, `games.robux_paused` that of Instant Transfer. `orders.gamepass_id` is the gamepass of the customer that a seller buys.
- `suppliers.balance_usd` is our money there from the last check, and `low_balance_usd` the limit for an alert (`SupplierBalanceService`). `null` means the limit of the settings.
- `orders.age_verified` is `true` when a Roblox customer confirmed the age: 18 for Robux Send, 16 for a gift card. The column `orders.delivered_pin` is not used, because it is not encrypted. The field `delivered_pin` of the API shows the code from `pin_codes`.
- `user_id` on `orders` is nullable (guest checkout). `users` table is admin-only in MVP.
- `packages` stores both `cost_price` (from supplier) and `sell_price` (shown to user) → profit calculated per order.
- `orders.cost_price_snapshot` is copied from `packages.cost_price` when the order is created, so later price edits do not change past profit. Profit reports use the snapshot and fall back to `packages.cost_price` when it is null. It is never exposed to guests.
- `orders` also stores the payment QR (`qr_string`, `qr_image_url`, `expires_at`), the link that opens the ABA app with this payment (`payment_deeplink`, only for ABA Pay) and `failure_reason` (for example `payment_expired`). All of these columns are nullable.
- `orders.payment_method` is the gateway that made the QR (`bakong` or `anajakpay`), or `aba_khqr` for ABA Pay, which is always ABA PayWay. `orders.payment_ref` is the name of the order there. AnajakPay and PayWay are asked with it.
- `orders.telegram_notified_at` and `orders.telegram_fulfillment_notified_at` are the times when the admin chat got the message about the payment and about the result of the delivery. They are set only after Telegram has accepted the message. A new result empties the second one, because it needs a message of its own.
- `orders.unpaid_confirmed_at` is the first time after the expiry when the gateway said that the order was not paid. While it is `null`, nobody knows, and the order is still checked (see Section 7).
- `order_sequences` (`date` primary key, `last_number`) holds one counter per day in Cambodia. `OrderNumberService` locks the row with `lockForUpdate()`, so two orders never get the same number. A number is skipped when QR generation fails.
- `orders.public_token` is a random UUID version 4 that the `Order` model sets for every new order. Guests read their order with it, because order numbers can be guessed. It is hidden in the model and never logged.
- **Time zone:** the database, the application (`app.timezone`) and the API use UTC. Only `BusinessDay` knows the time zone of the business, `Asia/Phnom_Penh`. Order numbers, the order filter and the daily report get their days from it, so never compare a date with a timestamp column directly.
- `personal_access_tokens` belongs to Laravel Sanctum. It holds the admin tokens as SHA-256 hashes, with their expiry time.
- `transactions.external_ref` is `order_number` for the first payment of an order, and `order_number:transaction_hash` for any further payment. Every payment for a known order is stored.

**Indexes:**
- `orders.order_number` (unique)
- `orders.public_token` (unique)
- `orders.status` (for admin filtering + queue scans)
- `orders.fulfillment_request_ref` (unique)
- `transactions.external_ref` (unique — idempotency guard)
- `pin_codes.status` + `pin_codes.value_usd` (find an available code), `pin_codes.code_hash` (unique)

---

## 7. Queue & Jobs

**Queue names:** `high`, `default`, `low`

| Job | Queue | Timeout | Retries | Purpose |
|---|---|---|---|---|
| `FulfillOrderJob` | high | 60s | 3, waits 10s then 30s | Call supplier API |
| `NotifyAdminJob` | default | 40s | 2, waits 10s. A 429 does not count | Admin alert through `TG_DRIVER` |
| `SendOrderTelegramNotificationJob` | default | 40s | 5, waits 10s, 1, 5 and 15 minutes. A 429 does not count | One message about a paid order, and one about the result of its delivery |
| `DailyReportJob` | low | 120s | 1 | Daily profit summary (not built yet, use the report page) |

**Scheduled commands:**

| Command | Schedule | Runs in | Purpose |
|---|---|---|---|
| `payments:poll-pending` | Every 10 seconds, without overlapping | Inside the scheduler process, not the queue | Find payments of unpaid orders |
| `topix:poll-pending` | Every 10 seconds, without overlapping | Inside the scheduler process, not the queue | Find the result of orders that Topix has accepted. See `API-CONTRACT.md` Section 4.3 |

**`payments:poll-pending` steps:**
1. Mark every `pending_payment` order past its `expires_at` as `failed` with `failure_reason = payment_expired`. Reading an order does this too, but nobody reads it after the customer has closed the page.
2. For each gateway, take up to 50 orders, oldest first: every `pending_payment` order, and every `payment_expired` order whose grace period is not over. The next run continues after the last checked order and starts over at the end, so abandoned orders cannot block newer ones. Each gateway has its own batch, so many old orders of one that is down cannot hold up the orders of the other.
3. Ask the gateway that made the QR of the order: Bakong with `md5(qr_string)`, AnajakPay and PayWay with `payment_ref`. When one gateway does not answer, skip its other orders.
4. Pass a found payment to `PaymentConfirmationService`. An exception is logged, and the batch continues.

- **A scheduler process is required.** In production, the `scheduler` container runs `php artisan schedule:work`. Without it, a payment is only found while the customer has the page of the order open. When it runs again, it finds the payments of the last 24 hours.
- **The scheduler of the dev environment** starts `php artisan schedule:run` again every minute, so it reads a changed `backend/.env` within a minute. With `schedule:work`, every run gets the settings from the start of the container: after a change to `BAKONG_DRIVER=real`, it would still ask the mock and find no payment. Production has no such problem, because Docker starts the containers again for a new setting.
- **Never start `schedule:work` or `queue:work` by hand next to these containers.** Such a scheduler shares the lock with the container and takes its turns, but with the settings from its own start: on 25 December 2026, more than half of the checks asked a driver that did not exist any more. And a plain `queue:work` only takes the queue `default`, so it never delivers an order.
- **No PHP process of its own for every run:** on a Windows drive, starting PHP can take many seconds. So `routes/console.php` runs both commands with `Schedule::call()` inside the scheduler. An exception then also says what went wrong, and not only "failed with exit code [1]".
- The overlap lock is stored in the cache and expires after 10 minutes. A stop of the container can kill a run that holds it, so the scheduler releases it when it starts (`schedule:clear-cache`). Overlapping runs and a webhook at the same moment are still safe, because `PaymentConfirmationService` locks the order row.
- **Grace period:** the QR still expires after 30 minutes, about 3 with AnajakPay, or when the QR of PayWay says so (`expires_at` does not change). Polling continues until 15 minutes after the first clear "not paid" of the gateway (`orders.unpaid_confirmed_at`), and for 24 hours at most. So an outage does not lose a payment. AnajakPay asks Bakong itself and can hear late about a payment, so after its "not paid" every run still asks again about one of its expired orders, for 24 hours. PayWay takes no money after the expiry, so it is not asked after the 15 minutes. When Bakong says that the payment was made before `expires_at`, the order becomes `paid` and is delivered. AnajakPay and PayWay name no clear time. Nobody can pay an expired QR, so their payments count as made before when they are found at most 15 minutes after `expires_at`. Otherwise it takes the `late_payment` case: the order becomes `manual_review`, the admin gets an alert, and nothing is delivered automatically.
- **Wrong amount or second payment:** `PaymentConfirmationService` sets `orders.payment_mismatch_flag`, adds a line to `payment_mismatch_notes` and alerts the admin. The flag stays until an admin settles it with a note.
- **Known limitation, launch blocker:** polling alone cannot fully prevent or detect a double payment (the same QR paid twice). An order is no longer checked once it is paid, and the gateway is asked per QR. Before launch, confirm with NBC whether a dynamic KHQR can be paid twice. If it can, compare the Bakong account statement with `transactions` every day until Phase 2 adds automatic reconciliation.

**One job at a time for each order:** `FulfillOrderJob` has a lock (`WithoutOverlapping`) for 75 seconds. A second job for the same order is dropped, and the running one goes on. Only an order in `manual_review` has no lock: the job never delivers it, but it may have to queue the alert that the worker has lost while it gave up. The lock must stay longer than the timeout of the job (60 seconds) and shorter than `REDIS_QUEUE_RETRY_AFTER` (90 seconds), or a job is lost after a crash. The lock is not what prevents a second delivery: before a request to any supplier, `SupplierClient::claim()` checks the status and the claim under the row lock and ends the lock before the request, and every repeat to Limblox sends the saved `Idempotency-Key` and the same body. Topix gets an order only once: after an unclear answer or a crash, the order goes to `manual_review`. An order never moves to another supplier, also when the settings change after a refusal: `Order::boundSupplier()` reads the first supplier from the saved reference. A refusal removes the claim only while the order has no `fulfillment_ref` (`SupplierClient::releaseClaim()`). When another worker then gets the same order accepted, or gets no clear answer, `saveAccepted()` or `keepClaim()` saves the supplier again. If the order was already settled or has another delivery, the admin gets the `delivery_unclear` alert, and nothing is replaced.

**A Limblox webhook during the last try:** its job is dropped by the lock. So when a Limblox order ends as `delivery_unclear`, the app first saves it for review, then reads `GET /orders/{id}` once more, and only then sends the Telegram message.

**`pcntl` is required:** `docker/php/Dockerfile` must install the `pcntl` PHP extension for the queue worker. Without it, Laravel cannot stop a job that runs longer than its timeout.

**Worker command:**
```bash
php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1
```
The worker reads the settings and the code only when it starts. After a change in development, run `php artisan queue:restart`: Docker starts it again.

**`FulfillOrderJob` steps:**
1. Lock the order. Continue only when it is `paid` or `processing`, and set `processing`. An order with any other status is not delivered, so running the job again never delivers twice. When it is in `manual_review` and its message is neither at Telegram nor in the queue, the job queues that message. If that fails, the job fails and tries again.
2. `SellabilityGuard::assertCanSubmit()` checks the stock again, unless the order was already sent or claimed. A blocked order throws a `PermanentSupplierException` and goes to `manual_review` (`out_of_stock` or `supplier_check_unavailable`) without any supplier request.
3. Call `SmileOneService::fulfill()`, or `RobloxPinDriver::fulfill()` for a gift card, outside the transaction. Record the try in `fulfillment_attempts`.
4. Lock the order again, then set `completed`, `supplier_ref` and `completed_at`. A reserved PIN becomes `used` in the same transaction.
5. An exception leads to another try, at most 3 in total. A `PermanentSupplierException` (for example a rejected key, a wrong SKU or no PIN left) skips the remaining tries.
6. A `DeliveryPendingException` means that the supplier has the order and is still working on it. The job goes back into the queue and asks again after 1, 2, 3, 5, 10, 15 and 20 minutes. After that, the supplier takes too long and the order counts as failed.
7. A `DeliveryReportedLaterException` means that the supplier has the order and tells us the result by itself (Topix). The job ends, and the order stays in `processing`. `TopixOrderService` settles it with the webhook or with `topix:poll-pending`, under the same row lock. For a gift card, it reads the code from Topix first. Without the code, the order stays open.
8. After the final failure, the order becomes `manual_review`, and `SendOrderTelegramNotificationJob` is queued. `failure_reason` is `delivery_unclear` while a supplier has the order or may have it. Otherwise it is `supplier_failed`, `out_of_stock`, `supplier_check_unavailable` or `unsupported_value`, and nothing was delivered.

`PaymentConfirmationService` queues `FulfillOrderJob` inside its database transaction. If queueing fails, the payment rolls back, and the next poll or webhook retry confirms it. If the job starts early, step 1 waits for the commit.

**`SendOrderTelegramNotificationJob`:**
- `OrderNotificationService` queues it after the commit, for a paid and a delivered order. When that fails, the error is only logged: a problem with the queue or with Telegram never undoes a payment or a delivery.
- **After a report of Topix or Limblox, that is not enough**, because the supplier stops when it gets a 2xx. So `AlertQueue` queues the alerts about these reports under the row lock of the order and throws when that fails: the webhook answers 500, and the next report tries again. A key in the cache stops repeats, and is only written after the queue has the job. Reserved, queued, delivered and failed are different things, see API-CONTRACT 4.3. The message about a failed or unclear order also goes through `AlertQueue`. When the worker cannot queue it, the error is only logged, and the next event of Limblox or the next `FulfillOrderJob` about the order queues it. An event that has read the order as `processing` reads it again after it has queued its job, because the worker may have given up in between.
- **`QUEUE_CONNECTION=redis` must be paired with `CACHE_STORE=redis`,** as in `.env.example`. The key that stops repeats says that the queue has the alert, so both must be in the same Redis. With `QUEUE_CONNECTION=database` and `CACHE_STORE=redis`, a crash at the wrong moment undoes the job together with the transaction, but the key stays: the alert is lost, and the webhook still answers 200 for a day.
- **No message twice:** the row lock of the order lets only one webhook or poll confirm a payment, so there is one job. In addition, the job takes a lock in the cache, reads the order again, and stops when the time of the message is already set. Only one case remains: Telegram accepts a message, but its answer gets lost. Nobody can know that, so the message is sent again.
- **A new result while a message is being sent:** the time is only saved while the order still has the result that the message was about. So a late "delivered" is never lost behind "unclear".
- **429:** Telegram says in `parameters.retry_after` how long to wait. The job goes back into the queue for that time, and so does `NotifyAdminJob`. A group allows about 20 messages per minute.
- **When Telegram does not answer,** one try takes up to 32 seconds, and the same worker also delivers the orders. `FulfillOrderJob` is always next in line, so a delivery waits 32 seconds at most. That is the price of the rule to run exactly one queue worker: with a second one, an alert about a paid order can be lost, see section 8 of `Docs/DEPLOYMENT.md`.

**Failure handling:**
- After 3 failed attempts, a permanent failure or 20 minutes of waiting → order moves to `manual_review`.
- `SendOrderTelegramNotificationJob` tells the admin what happened and what to do.
- Failed jobs logged to `failed_jobs` table for debugging.

---

## 8. Security Layers

| Threat | Mitigation |
|---|---|
| Duplicate fulfillment | Idempotency check on `transactions.external_ref` + `DB::transaction()` + `lockForUpdate()` |
| Race condition on PIN | Phase 3: `lockForUpdate()` inside transaction; status `available → reserved → sold` |
| PIN data leak | `Crypt::encrypt()` in DB; never logged in plain text |
| API abuse | Own limits per IP for new orders (10 per minute) and lookups (20), per order for the order status (60), 60 for the rest, 120 per admin on admin routes. See `API-CONTRACT.md` Section 1 |
| Guessing an admin password | `throttle:10,1` on the login. A wrong password, an unknown email and a user who is not an admin get the same answer |
| Reading the orders of other customers | Guests use the random `public_token`. There is no address that opens an order by its number |
| Webhook spoofing | Verify the HMAC-SHA256 of Topix, the HMAC-SHA256 of Limblox (`{webhook-id}.{webhook-timestamp}.{raw body}`, whole `whsec_` secret, base64), or the SHA-256 of AnajakPay, before anything is read from the database. AnajakPay is asked again before an order is paid, and every Limblox event makes the app read `GET /orders/{id}` instead of trusting the event. **PayWay documents no signature:** its webhook is only a reason to ask PayWay, at most once in 3 seconds per order, and nothing in it is trusted |
| QR of a gateway that pays somebody else | `AnajakPayDriver` reads the QR before the customer sees it: our account, our currency, the price of the order. `AbaPayWayDriver` checks the currency, the price and that no other order has the QR. PayWay chooses the account for our merchant ID |
| Link of a gateway that runs a script | `AbaPayWayDriver` keeps only links with `abamobilebank://` or `https://` |
| Old webhook sent again | Topix and Limblox sign the time too. A request more than 5 minutes from now is refused, and a report changes an order only once |
| Real money for unpaid test orders | Topix has no test mode. With `BAKONG_DRIVER=mock`, nothing is ordered there, unless `TOPIX_ALLOW_MOCK_PAYMENTS=true`. An order that was paid in the sandbox of PayWay reaches no real supplier and gets no code of our PIN stock, also after a change to the real address, with the same exception for Topix (`BakongService::isPaidInPayWaySandbox()`). Limblox: a live key is refused with `BAKONG_DRIVER=mock`, and a sandbox key (`lmbx_test_`) is refused in production and whenever payments are real |
| Secret leakage | All secrets in `.env`, never committed; `.env.example` only |
| HTTPS downgrade | `production.conf` redirects 80 → 443 and sends HSTS |
| Script from another site, page in a frame | `security-headers.conf`: Content-Security-Policy, X-Frame-Options and others |
| Debug mode in production | `AppServiceProvider` switches `app.debug` off when `APP_ENV=production`, whatever `APP_DEBUG` says |
| Mock drivers in production | Lookup, payment and supplier answer 503 before the customer pays, alerts fail loudly |
| Supplier key missing or rejected | Lookups and orders answer 503 before the customer pays, and the admin gets one alert per hour and supplier |
| Supplier delivers an order twice | `SupplierClient::order()`: the same idempotency key with every try. A supplier without such keys gets the order only once. Topix refuses a reference that it knows, and we then ask for the status of that order. Limblox gets a UUID v4 key saved in `fulfillment_request_ref` before the first request; every try sends the same key and the same body, and after acceptance the app only reads `GET /orders/{id}` |
| Invalid game IDs | Server-side validation on every lookup and order creation |
| Supplier downtime | Auto-fallback to `manual_review` + Telegram alert |

**Additional rules:**
- No customer accounts in MVP → no password storage risk.
- **Admin auth:** every admin API route except the login uses `auth:sanctum` + `role:admin` (`EnsureAdminRole`). The role is checked on every request.
- **First admin:** `AdminUserSeeder` uses the public default password only in automated tests, and with `APP_ENV=local` while nothing real is connected: `BAKONG_DRIVER`, `SUPPLIER_DRIVER`, `ROBLOX_SUPPLIER_DRIVER` and `ROBLOX_PIN_DRIVER` are empty or `mock`, `ROBLOX_PIN_SUPPLIER` is empty or `stock`, and `TOPIX_ALLOW_MOCK_PAYMENTS` is off. Everywhere else it needs `ADMIN_INITIAL_PASSWORD`. A new password needs at least 12 characters and at most 72 bytes, because bcrypt ignores the rest (a Khmer character has 3 bytes). The seeder never changes an existing admin (see Section 11).
- The admin token is valid for 12 hours, and logout revokes it. The browser keeps it in `localStorage`, where any script on the page could read it. So never render unescaped HTML, and never load scripts from other sites.
- **Trusted devices:** an admin with 2FA can skip the code for 30 days in a browser where it was entered (`TrustedDeviceService`, table `trusted_devices` with hashes only). Such a login has no `owner:2fa` ability, so it cannot route orders. `admin:trusted-devices-revoke`, a new password and a new 2FA setup end the trust. Mock mode asks for no code (`TwoFactorService::isEnforced()`), but production always does.
- The pages of the admin panel are public files without any data. Only the API is protected.
- All webhook endpoints accept only `POST`, and all except the one of PayWay need a verified signature.
- **Roblox PINs:** encrypted in the database, and never complete in a log or in the admin panel. The order status has the PIN only at the address with the `public_token`, which nobody can guess, and never at the address with the order number. This answer has `Cache-Control: no-store`, the page never saves the PIN on the device, and the production Nginx masks the token in its log.
- **`APP_KEY` protects the stock.** Without it, no code can be read. After a change of the key, put the old one into `APP_PREVIOUS_KEYS`: codes can then still be read, but a code that was added before the change is no longer recognized as a duplicate.

---

## 9. Payment Interface Pattern

```php
// app/Interfaces/PaymentInterface.php
interface PaymentInterface {
    public function generateQr(Order $order): array;      // returns { qr_string, qr_image_url, deeplink_url?, reference, expires_at }
    public function verifyTransaction(Order $order, bool $isCustomerWaiting = false): array; // returns { found, external_ref, amount, currency, transaction_hash, paid_at, raw }
}
```
**Implementations:**
```
PaymentInterface
  ├── BakongService       (Phase 1 — dynamic KHQR, picks one of the drivers below)
  │     ├── MockBakongDriver
  │     ├── RealBakongDriver
  │     ├── AnajakPayDriver
  │     └── AbaPayWayDriver     (ABA Pay)
  └── CardGatewayService  (Phase 2+ — Visa/Mastercard)
```

**Payment driver:** `BakongService` picks the driver of a new order from `BAKONG_DRIVER` (`mock`, `real` or `anajakpay`, default `mock`). An open order stays with the gateway that made its QR (`BakongService::driverOf()`). `MockBakongDriver` returns a deterministic `MOCK-KHQR|<order_number>|<amount_khr>|KHR` string that cannot be paid. `RealBakongDriver` builds the KHQR itself and asks the Bakong Open API. `AnajakPayDriver` gets the KHQR from AnajakPay. An order with ABA Pay always uses `AbaPayWayDriver`, or the mock when `BAKONG_DRIVER=mock`. `ABA_DRIVER` turns ABA Pay off. `payway` is not a value of `BAKONG_DRIVER`, because PayWay knows nothing about a Bakong KHQR.

**Mock payment check:** `MockBakongDriver::verifyTransaction()` reports every pending or failed mock order as paid with the correct amount. With `BAKONG_MOCK_PAID=false`, the default, it reports none. Production refuses the mock check, because it would confirm unpaid orders.

**Why:** adding a new gateway in Phase 2+ = write one class, register in `config/services.php`, update `.env`. No changes to order flow.

**Same pattern for suppliers:**
```php
// app/Interfaces/SupplierInterface.php
interface SupplierInterface {
    public function assertCanDeliver(Package $package): void; // before the payment, throws when it cannot be delivered
    public function fulfill(Order $order): array;        // returns { success, supplier_ref, cost_usd? }
}
```
- **Customer out-of-stock protection** (`SellabilityGuard`, `INVENTORY_GUARD=off|log|enforce`, default `off`): a package is checked before the QR is created and again before an order is sent to a supplier. It reads `supplier_products` through the mapping of the delivering supplier (`verified` only). Topix: a listed product in a fresh price list is sold; only a missing one is `OUT_OF_STOCK`; old or failed data is `SUPPLIER_CHECK_UNAVAILABLE`. LimbLox: a fresh pool decides by its number; stale or failed data is decided by the live quote. In `log` mode it only writes `inventory.guard`. See `Docs/API-CONTRACT.md`, 7.1.
- `SmileOneService` picks its driver from `SUPPLIER_DRIVER` (`mock`, `topix`, `smileone` or `nexus`, default `mock`). `topix` delivers MLBB, Free Fire and Robux. The other real drivers only deliver MLBB. Gift cards do not go through `SmileOneService`, see `RobloxPinDriver` below. `supplierNameFor()` returns `ROBLOX_SUPPLIER_DRIVER` (`limblox`, `topix` or `mock`) for Robux Send (`robux_viaid:`) when it is set, and `SUPPLIER_DRIVER` for everything else; `fulfill()` and `driverFor()` both use it. Limblox can deliver only `roblox`, so a wrong global `SUPPLIER_DRIVER=limblox` refuses MLBB and Free Fire before the payment.
- `MockSmileOneDriver` returns `MOCK-SMLE-<order_number>`, and fails for any SKU that contains `FAIL`.
- `TopixSupplierDriver` follows the public documentation of Topix. Two of its answers are special: 409 means that Topix already has this order, and a success only means that Topix has accepted it. The result comes later (Section 7, step 6).
- `LimbloxSupplierDriver` implements `SupplierInterface` and `RecipientCheckInterface`. Before the payment it checks the guards, the balance, and `GET /instant/quote` for the numeric user ID of the order (age check and receive limit; `ACCOUNT_NOT_ELIGIBLE` or `ACCOUNT_RECEIVE_LIMIT`). After the payment it claims the order, buys with `POST /orders/smart` (the one route of the package in `allowedRoutes`, price ceiling from the order), and reads the status only from `GET /orders/{id}`. A refused order goes to `manual_review` as `supplier_failed`; an unclear result as `delivery_unclear`. It never falls back to Topix. See `Docs/integrations/limblox/04-roblox-fulfillment-architecture.md`.
- `TheNexusSupplierDriver` and `FazerCardsPinSupplier` follow the public OpenAPI descriptions of these suppliers. `SmileOneSupplierDriver` is **unverified**: Smile.one publishes no documentation for resellers. None of them was tried with a real account yet. Settings and SKUs are in `API-CONTRACT.md` Section 7.1.
- Player lookup is separate: see `GameLookupInterface`. A driver answers `valid: false` when the player does not exist, and throws `AccountNotEligibleException` when the player exists but must not buy. Any other exception means that the lookup does not work now (503).
- For Robux, `TopixRobloxLookupDriver` reads the account at Roblox and then asks Topix about the same username. The first answer shows customers their own picture and finds banned accounts, the second one says whether our supplier can deliver. With Limblox, `ROBLOX_LOOKUP_DRIVER=roblox` asks only Roblox: Limblox checks the recipient at the quote before the payment.
- **A real driver sends an order only with `SupplierClient::order()`, or after `SupplierClient::claim()` (Topix).** `FulfillOrderJob` retries after a timeout, and the supplier may already have the order. So `order()` saves `orders.fulfillment_supplier` before the request, and sends the same idempotency key (`Order::idempotencyKey()`) with every try. A supplier that knows no such key gets the order only once. When the supplier has accepted the order, `orders.fulfillment_ref` has its number, and every later try only asks about that order.
- **When a supplier clearly refuses the first try,** `fulfillment_supplier` is removed again, and an admin can deliver the order in another way. In every other case it stays, also when the settings change, and the order goes to `manual_review` as `delivery_unclear`.
- To add a supplier: write a driver, add it to `SmileOneService::DRIVERS`, and add its settings to `config/services.php` and to `SupplierClient::REQUIRED_SETTINGS`. If it takes a key in a header and an `Idempotency-Key`, add it to `SupplierClient::KEY_HEADERS` too; for `Authorization: Bearer`, use `BEARER_KEY_HEADERS`. Games other than MLBB go into `SmileOneService::GAMES`; `LimbloxSupplierDriver` is listed for `roblox` only.
- `RobloxPinDriver` delivers Roblox gift cards. The SKU decides where the code comes from:
  - **A card in Robux** (`RBX-PIN-1000 Robux`) is always bought from Topix (`TopixPinSupplier`), with the same checks and the same protection against a second order as a top-up.
  - **A card in USD** (`RBX-PIN-10`) comes from our own stock. `ROBLOX_PIN_DRIVER` is `stock` or `mock` (default). Both take codes from `pin_codes`. `mock` says that the codes are the invented ones of the local seeder. So it is refused in production, and everywhere else while payments are real (`BAKONG_DRIVER` is not `mock`): new orders answer 503, and paid orders go to `manual_review`.
- `PinSupplierInterface` is for shops where we buy a code for one order. For cards in USD, `ROBLOX_PIN_SUPPLIER` is `stock` (default, never buys) or `fazercards` (buys when our own stock has none). A bought code is saved in `pin_codes` as `reserved` for this order, so it never enters the stock. The mock driver never buys, and an admin who completes an order by hand never buys either.

**Same pattern for admin alerts:** `NotifierInterface::send(string $message, bool $isHtml = false)`. `TelegramService` picks its driver from `TG_DRIVER` (`log` or `real`). The default is `real` in production, and elsewhere as soon as the token and the chat ID are set.
- `RealTelegramDriver` sends `POST https://api.telegram.org/bot<token>/sendMessage` with a timeout of 10 seconds. A lost connection and a 5xx are tried two more times. A wrong token or chat ID is not, and a 429 goes back to the job, which waits as long as Telegram says. The error text never contains the token.
- **HTML:** only the messages about orders use it. `SendOrderTelegramNotificationJob` puts every value through one method with `e()` and into `<code>`. So a player name like `<b>_*Ai_SavageBot` cannot break the message, and Telegram makes no link or mention of it. The alerts of `NotifyAdminJob` are plain text.
- **Production guard:** with `TG_DRIVER=log`, an empty token or an empty chat ID, every alert fails with `NotificationUnavailableException` (status 503). Alerts run in the queue, so no customer sees the error. The job ends up in `failed_jobs`, and the text of the alert is in the application log as `telegram.not_ready_in_production`.
- Outside production, an empty token or chat ID only logs a warning.

```
SupplierInterface
  ├── SmileOneService         (top-ups, picks the driver from SUPPLIER_DRIVER)
  │     ├── MockSmileOneDriver
  │     ├── TopixSupplierDriver     (MLBB, Free Fire, Robux)
  │     ├── SmileOneSupplierDriver
  │     └── TheNexusSupplierDriver
  ├── RobloxPinDriver         (Roblox gift cards: in Robux from Topix, in USD from our own stock)
  │     ├── TopixPinSupplier       (buys a card in Robux, PinSupplierInterface)
  │     └── FazerCardsPinSupplier  (buys a missing card in USD, PinSupplierInterface)
  ├── MooGoldService          (Phase 2+ — backup)
  └── SeagmService            (Phase 2+ — backup)
```

---

## 10. Environment Variables (`.env` keys)

```env
# App
SERVICE_MODE=mock                # mock | live; mock does not start with a real driver. Empty = mock, except in production
INVENTORY_SYNC_ENABLED=false     # scheduler checks the stock of Topix and LimbLox
INVENTORY_GUARD=off              # off | log | enforce; customer out-of-stock guard before the QR and before sending
INVENTORY_ALERT_COOLDOWN_MINUTES=60 # open alerts remind at most this often
INVENTORY_STUCK_ORDER_MINUTES=25    # paid order waiting longer opens an order_stuck alert
APP_NAME=TopUpKH
APP_ENV=local
APP_KEY=
APP_URL=https://api.piphoptopup.com.de # the domain of the API
APP_DEBUG=false
ADMIN_INITIAL_PASSWORD=          # first admin in production, at least 12 characters; remove it after the first seed

# Database
DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=topupkh
DB_USERNAME=root
DB_PASSWORD=

# Redis
REDIS_HOST=redis
REDIS_PORT=6379
QUEUE_CONNECTION=redis
CACHE_STORE=redis                # always the same store as QUEUE_CONNECTION, see AlertQueue

# Only when the shop and the API are on two subdomains, as in production
SANCTUM_STATEFUL_DOMAINS=        # domains of the shop, without https://
CORS_ALLOWED_ORIGINS=            # the same, with https://
SESSION_DOMAIN=                  # .piphoptopup.com.de; without it, every order of the shop answers 419

# Bakong Payment
BAKONG_DRIVER=mock               # mock | real | anajakpay; a mock QR cannot be paid
BAKONG_MOCK_PAID=false           # mock only: true = polling reports every unpaid order as paid
BAKONG_API_URL=https://api-bakong.nbc.gov.kh
BAKONG_TOKEN=
BAKONG_MERCHANT_ID=
ANAJAKPAY_BASE_URL=https://anajakpay.com
ANAJAKPAY_API_KEY=               # the Profile ID
ANAJAKPAY_SECRET_KEY=            # signs requests and webhooks
ANAJAKPAY_TIMEOUT=10             # seconds

# ABA Pay (ABA PayWay)
ABA_DRIVER=payway                # payway | empty = off
PAYWAY_BASE_URL=https://checkout-sandbox.payway.com.kh # production needs https://checkout.payway.com.kh
PAYWAY_MERCHANT_ID=              # ABA Pay is off while this, the key or the callback address is empty
PAYWAY_API_KEY=                  # signs requests; a secret, although PayWay calls it the public key
PAYWAY_CALLBACK_URL=https://api.piphoptopup.com.de/api/webhooks/payway # its domain must be in the whitelist at PayWay
PAYWAY_SUCCESS_URL=https://piphoptopup.com.de/orders

# Supplier
MLBB_LOOKUP_DRIVER=mock          # mock | topix | smileone | nexus; production refuses mock, nexus has no lookup
FREE_FIRE_LOOKUP_DRIVER=mock     # mock | topix
ROBLOX_LOOKUP_DRIVER=mock        # mock | topix | roblox; only for Robux. roblox does not ask Topix, so it is for development
ROBLOX_STOCK_GROUP_URL=          # group where customers read when Robux are back; empty = no link
SUPPLIER_DRIVER=mock             # mock | topix | smileone | nexus; production refuses mock
SUPPLIER_MARKUP_PERCENT=10       # first sell price of the packages from TopixPackageSeeder
TOPIX_BASE_URL=https://api.topix.one
TOPIX_API_KEY=
TOPIX_WEBHOOK_SECRET=            # empty = every webhook is rejected, results are found by polling
TOPIX_ORIGIN=https://piphoptopup.com.de # a domain that is registered at Topix
TOPIX_PREFIX=TOPUKH
TOPIX_ALLOW_MOCK_PAYMENTS=false  # true = Topix delivers for real money while BAKONG_DRIVER=mock, and for payments in the sandbox of PayWay
NEXUS_BASE_URL=https://thenexus.store/api/reseller/v1
NEXUS_API_KEY=
SMILE_ONE_BASE_URL=              # with the region, for example https://www.smile.one/ph (unverified)
SMILE_ONE_UID=
SMILE_ONE_EMAIL=
SMILE_ONE_API_KEY=
ROBLOX_PIN_DRIVER=mock           # mock | stock; only for gift cards in USD. mock is refused with real payments
ROBLOX_PIN_SUPPLIER=stock        # stock | fazercards; fazercards buys a code when our stock has none
FAZERCARDS_BASE_URL=https://api.fzr.cards/api/v2
FAZERCARDS_API_KEY=

# Telegram
TG_DRIVER=log                    # log | real; production refuses log
TELEGRAM_BOT_TOKEN=
TELEGRAM_ADMIN_CHAT_ID=
TELEGRAM_ORDER_ALERTS_ENABLED=true  # a message for every paid and every delivered order

# Frontend (frontend/.env, read when Vite starts or builds)
VITE_API_BASE_URL=/api           # same origin; Vite forwards it to nginx in development. On Vercel: https://api.piphoptopup.com.de/api
VITE_SUPPORT_URL=https://t.me/devith_virgo  # link to customer support; when empty, the shop uses this same link
```

**Rules:**
- Never commit `.env` — only `.env.example`.
- Production uses `.env.production` in the project root. Copy it from `.env.production.example`. Git ignores it, and `.dockerignore` keeps it out of the images.
- Rotate Bakong token and supplier API key quarterly.

---

## 11. Run Commands

### Local development
```bash
cd docker

# Install dependencies. Only these two containers have internet. Again after a change in composer.json or package.json.
docker compose run --rm composer-install
docker compose run --rm npm-install

# Start all 7 containers in mock mode, including the queue worker and the scheduler
docker compose up -d

# Migrate + seed
docker compose exec php php artisan migrate
docker compose exec php php artisan db:seed

# Queue worker and scheduler already run in their own containers. After a code change:
docker compose restart queue scheduler

# See the payment polling
docker compose logs -f scheduler

# Frontend dev server (already running via node container on :5173)
# Access: http://localhost:5173

# Admin panel (same dev server)
# Access: http://localhost:5173/admin
# Login after the first db:seed: admin@topupkh.com / password (only with APP_ENV=local and mock drivers).
# With a real payment gateway, supplier or PIN stock, or outside local, db:seed needs ADMIN_INITIAL_PASSWORD (12 characters or more, at most 72 bytes).
# db:seed never changes an admin that exists. Change a password, which also ends the open logins of that admin:
docker compose exec php php artisan admin:password admin@topupkh.com

# Frontend checks
docker compose exec node npm run lint
docker compose exec node npm test
docker compose exec node npm run build

# Pay all open test orders once (mock driver, when BAKONG_MOCK_PAID=false)
docker compose exec -e BAKONG_MOCK_PAID=true php php artisan payments:poll-pending
```

### Mock mode and live mode

`docker compose up -d` always starts mock mode. It does not read `backend/.env`: the containers see `backend/.env.example` instead, and the settings in `docker-compose.yml` outrank that file too. Mock mode has these protections, and each one works without the others:

1. **Settings:** all drivers are mocks, and there are no keys.
2. **App:** `App\Support\ServiceMode` stops the app when a setting is not a mock, and Laravel refuses every request to another server.
3. **Network:** the containers cannot reach the internet. A container with code of the app does not start when it has a default route, and `nginx` does not start when it cannot remove its own.
4. **CI:** `docker/check-compose.php` fails when someone changes 1 or 3.

Known limits of the network protection:

- `nginx` starts as root with `NET_ADMIN`, `SETUID` and `SETGID`, because only that can remove the route. It then runs as the user `nginx` without any capability. It has no key and no code of the app.
- `nginx` can still ask the DNS server for names on the internet, but it cannot connect to them.
- On Linux, `nginx` can reach services of the computer itself that listen on all addresses.
- After a change of the networks in `docker-compose.yml`, run `docker compose up -d --force-recreate`. Otherwise the old `mysql` and `redis` containers lose their names in the new network.

Gift cards in Robux are not sold in mock mode, because they always come from the real Topix. Gift cards in USD are sold with the invented codes of the local seeder. The player lookups give invented names.

**Live mode takes real payments and spends real money at the suppliers.** It uses `backend/.env`, the containers `topup_*` and the volumes from before mock mode existed. It needs its own file and `SERVICE_MODE=live`, for every command. Both modes use the ports 80 and 5173, so stop one before you start the other.

```bash
docker compose stop
SERVICE_MODE=live docker compose -f docker-compose.live.yml up -d
SERVICE_MODE=live docker compose -f docker-compose.live.yml stop
```

- In PowerShell, run `$env:SERVICE_MODE = 'live'` first, and `Remove-Item Env:SERVICE_MODE` when you are done.
- `php artisan` outside Docker reads `backend/.env`. With real drivers it only starts when that file has `SERVICE_MODE=live`. Do not add it there without a reason.
- Never run tests against live mode.

### shadcn/ui components
```bash
# In frontend/. Copies the source of a component to src/components/ui/
npx shadcn@latest add dialog
```
- Keep `"style": "new-york"` in `components.json`. It is the style for Tailwind 3. The newer styles need Tailwind 4 and break the build.
- The colors are CSS variables in `src/index.css`. Sizes and corners are in the variants of each component.
- The checkout uses these components. In the admin panel, the menu, the game selector, the empty states and the charts use them. The rest still uses the older ones in `src/components/`. Use shadcn/ui for new admin pages.
- `sheet`, `empty` and `chart` are shorter than in the registry: they only have the parts that a page uses. The colors of the charts are `--chart-1` and `--chart-2` in `src/index.css`.
- Load a chart on demand (`lazy`), as `DailyReport.jsx` does. Recharts is larger than the rest of the admin panel. A chart always needs the same numbers in a table, for screen readers.
- `react-is` in `package.json` is only there for Recharts. Keep it at the version of `react`.
- `components.json` also knows the registries `@react-bits`, `@motion-primitives` and `@pinui`. Their code is made for Tailwind 4 and often needs a lot of JavaScript. Read it first, then copy only what the page needs.
- After a new package in `package.json`, run `docker compose run --rm npm-install`. After that, and after a change in `tailwind.config.js`, run `docker compose restart node`, which reads the settings again.

### States of an admin page
| State | Use |
|---|---|
| Loading, error, no permission (403) | `FetchStatus` |
| Nothing to list | `EmptyState` |
| Old data, because a refresh failed | `StaleNotice`, with `refresh` and `loadedAt` of `useFetch` |

- `reload` of `useFetch` clears the data first. Use it after a change, and where an admin decides about money. `refresh` keeps the data on the screen, also when it fails.
- The menu (`AdminNav.jsx`) only has pages that work.

### Dark storefront, light admin panel
- The outer element of `CheckoutPage.jsx` has the class `dark`. Inside it, the CSS variables have the values of `.dark` in `src/index.css`, and `dark:` classes work. The admin panel has no such element, so it stays light.
- `public/storefront.js` makes the empty page dark until React has started. It is a file, because the CSP of production blocks scripts inside `index.html`.
- Animate only `transform` and `opacity`. A phone can move these without drawing the page again.
- Endless and simple animations are CSS (`keyframes` in `tailwind.config.js`). `animateWithSpring` in `src/lib/motion.js` moves the selected frame and the steps.
- `prefers-reduced-motion` turns all of them off, and the moving background is not even downloaded. A new animation must follow this too.
- Nothing may lie over the KHQR or move inside its white frame, so that every bank app can read it.

### How the pages are served

| | Development | Production |
|---|---|---|
| React pages (`/`, `/admin/*`) | Vite on port 5173 | Nginx with `docker/nginx/production.conf`, from the files of `npm run build` |
| Address without a file, for example `/admin/orders/5` | Vite sends `index.html` | `try_files $uri /index.html` |
| `/healthz`, `/up` | `nginx` on port 80 | The same Nginx sends it to PHP-FPM |
| `/api/*` | Vite forwards it to `nginx` | The same Nginx sends it to PHP-FPM |

- React Router reads the address in the browser, so opening or reloading any page needs `index.html` as the answer.
- In development, `http://localhost/admin` (port 80) is a 404 from Laravel. The admin panel is at `http://localhost:5173/admin`.
- `production.conf` expects the content of `frontend/dist` in `/var/www/frontend`, and the PHP container under the name `php` with the code in `/var/www/backend`.
- A missing file in `/assets/` is a 404 and never `index.html`. `index.html` is not cached, so customers get a new version at once.

`production.conf` is a template. The image from `docker/nginx/Dockerfile.prod` fills in the domain when it starts, and it needs a certificate. So it does not run next to the development containers.

### Production deploy
`DEPLOYMENT.md` has every step: server, domain, HTTPS, first start, checks, backups, monitoring and updates.

- `docker/docker-compose.prod.yml` runs `nginx`, `php`, `queue`, `scheduler`, `mysql` and `redis`. There is no `node` container: the React app is built into the Nginx image. Only ports 80 and 443 are open.
- The code is copied into the images, and no source folder is mounted. A new version needs `build` and `up -d`.
- The settings come from `.env.production` in the project root. The containers get them as environment variables. The start script (`docker/php/entrypoint.prod.sh`) then runs `config:cache` and `route:cache`, so a changed setting needs a new start of the containers.
- Every container has a memory and a CPU limit, together about 3 GB.

**First admin in production:**
1. Set `ADMIN_INITIAL_PASSWORD` in `.env.production`, at least 12 characters. Without it, `db:seed` stops with an error before it writes anything.
2. Run `php artisan db:seed --force` in a new container (`DEPLOYMENT.md`, step 6). This creates `admin@topupkh.com`, both games and their packages with placeholder prices.
3. Remove the value from `.env.production` and start the containers again, because their settings contain the password too.

- Running `db:seed` again is safe: it skips the admin when any admin exists.
- To change the password later, open `php artisan tinker` and run the lines below. The password is hashed automatically, and the last line logs out all devices.
```php
$admin = App\Models\User::where('email', 'admin@topupkh.com')->sole();
$admin->update(['password' => 'the new password']);
$admin->tokens()->delete();
```

### Useful artisan commands
```bash
php artisan queue:restart             # after every change of the code or of backend/.env: the worker keeps the old ones
php artisan queue:failed              # list failed jobs
php artisan queue:retry all           # retry failed jobs
php artisan schedule:work             # payment polling every 10 seconds
php artisan payments:poll-pending     # check pending payments once
php artisan topix:check               # balance and player check at Topix, never orders anything
php artisan topix:poll-pending        # ask Topix once about orders without a result
php artisan db:seed --class=TopixPackageSeeder  # put everything on sale that Topix sells, switch off what it cannot deliver
```

**Production notes:**
- **Launch blockers:** the complete list is in `PRD-Phase1-MLBB.md`. Do not go live before every point there is done.
- The mock drivers refuse to work when `APP_ENV=production`: lookups return 503 `LOOKUP_UNAVAILABLE`, new orders return 503 `PAYMENT_UNAVAILABLE` or `DELIVERY_UNAVAILABLE`, and orders that are already paid go to `manual_review`.
- The application log is the only record of who settled an order by hand and why (`admin.order.status_changed`).
- Restart the `queue` and `scheduler` containers after every deploy or `.env` change.
- The checkout keeps the last order in the browser for 24 hours after its QR expired, so a customer who returns from the bank app finds it again instead of paying twice.
- Monitoring: Telegram alerts for `manual_review` count > threshold.

---

## 12. Phase Mapping

| Component | Phase 1 (MLBB) | Phase 2 (Free Fire) | Phase 3 (Roblox) |
|---|---|---|---|
| Payment | Bakong KHQR | Bakong KHQR | Bakong KHQR |
| Supplier | Topix, The Nexus or Smile.one | Topix | Topix (Robux, gift cards in Robux), own PIN stock or FazerCards (gift cards in USD) |
| Tables | base 5 tables | base (no change) | + `pin_codes`, `fulfillment_attempts` |
| Services | `MlbbService` | + `FreeFireService` | + `PinStockService`, `RobloxPinDriver`, `RobloxService`, `RobloxProfileService` |
| Jobs | `FulfillOrderJob` | same | same |
| Lookup API | `/api/mlbb/lookup` | + `/api/freefire/lookup` | + `/api/roblox/lookup` (only for Robux) |
| Input type | `uid_zone` | `uid` | `username` |
| Age | none | none | customer confirms 18+ for Robux Send, 16+ for a gift card |
| PIN handling | none | none | encrypted, locked |
| Regions | Global / KH | KH / SG / MY / PH | Global |
| Delivery time | up to 3 minutes | up to 3 minutes | gift card up to 3 minutes, Robux up to 7 days |

**Base tables (Phase 1):** `users`, `games`, `packages`, `orders`, `transactions`
**Support tables (Phase 1):** `order_sequences` (daily order number counter), `personal_access_tokens` (admin tokens)
**Phase 3 addition:** `pin_codes`, `fulfillment_attempts`
**Smart inventory:** `suppliers`, `supplier_products`, `package_supplier_mappings`, `admin_audit_logs`, `supplier_sync_runs`, `stock_observations`, `inventory_alerts`, `notification_deliveries`, `admin_issue_notes`

---

## 13. API Endpoints (Summary)

### Public API
| Method | Endpoint | Phase | Purpose |
|---|---|---|---|
| `GET` | `/api/games` | 1 | List active games |
| `POST` | `/api/mlbb/lookup` | 1 | Fetch IGN by User ID + Zone ID |
| `POST` | `/api/freefire/lookup` | 2 | Fetch nickname by UID |
| `POST` | `/api/roblox/lookup` | 3 | Fetch name, picture and age of a Roblox account by username, for Robux |
| `GET` | `/api/packages?game={slug}` | 1 | List active packages |
| `POST` | `/api/orders` | 1 | Create order + generate KHQR |
| `GET` | `/api/orders/t/{public_token}` | 2 | Poll order status. For a gift card, it has the code |
| `POST` | `/api/orders/{order_number}/pin` | 3 | Read the PIN of a completed Roblox order with its `public_token`. Deprecated: the order status has it |

### Webhooks and monitoring
| Method | Endpoint | Phase | Purpose |
|---|---|---|---|
| `GET` | `/healthz` | 2 | 200 when the database and Redis work, otherwise 503 |
| `POST` | `/api/webhooks/topix` | 3 | Result of an order at Topix (HMAC-SHA256 verified) |
| `POST` | `/api/webhooks/anajakpay` | 3 | AnajakPay reports a payment (SHA-256 verified). The app then asks it |
| `POST` | `/api/webhooks/payway` | 3 | PayWay reports a payment with ABA Pay (no signature). The app then asks it |

### Admin (auth required)
| Method | Endpoint | Purpose |
|---|---|---|
| `POST` | `/api/admin/login` | Get a Bearer token (no auth) |
| `POST` | `/api/admin/logout` | Revoke the token |
| `GET` | `/api/admin/orders` | List + filter orders, with cost and profit |
| `GET` | `/api/admin/orders/{id}` | One order with its payments |
| `PATCH` | `/api/admin/orders/{id}/status` | Settle an order in manual review as completed or failed |
| `PATCH` | `/api/admin/orders/{id}/payment-mismatch` | Settle a payment problem with a note |
| `GET` | `/api/admin/packages?game={slug}` | List all packages with cost price, inactive included |
| `POST` | `/api/admin/packages` | Create a package |
| `PATCH` | `/api/admin/packages/{id}` | Edit a package |
| `PATCH` | `/api/admin/roblox/robux` | Pause the sale of Robux, or start it again |
| `GET` | `/api/admin/roblox/routes` | The three routes of Robux with stock, cost and packages |
| `PATCH` | `/api/admin/roblox/routes/{route}` | Stop or start the sale of one route |
| `POST` | `/api/admin/roblox/routes/{route}/prices` | Set the prices of all packages of a route from the price of Limblox and a markup |
| `GET` | `/api/admin/reports/daily?date={YYYY-MM-DD}` | Daily profit report |
| `GET` | `/api/admin/roblox/pins` | List Roblox PINs with masked codes, and the stock per value |
| `POST` | `/api/admin/roblox/pins` | Add Roblox PINs |
| `GET` | `/api/admin/suppliers` | What each supplier can tell us, and how many mappings it has |
| `PATCH` | `/api/admin/suppliers/{code}` | The balance below which the admin gets an alert |
| `GET` | `/api/admin/inventory/mappings` | List and filter the products of the suppliers that our packages are |
| `PATCH` | `/api/admin/inventory/mappings/{id}` | Verify or disable a mapping |
| `GET` | `/api/admin/inventory/summary` | Health of each supplier and its stock counts |
| `GET` | `/api/admin/inventory/items` | Stock of every package and supplier, with filters and pages |
| `GET` | `/api/admin/inventory/history` | What has changed, newest first |
| `GET` | `/api/admin/inventory/trends` | Data for the charts: pool, latency, failed checks |
| `GET` | `/api/admin/suppliers/{code}/runs` | Results of a check that an admin has started |
| `POST` | `/api/admin/suppliers/{code}/refresh` | Start a check of one supplier now |
| `GET` | `/api/admin/alerts` | Durable alerts, with filters and pages |
| `GET` | `/api/admin/alerts/summary` | Counts for the badge: open, acknowledged, critical open |
| `GET` | `/api/admin/alerts/{id}` | One alert with its Telegram deliveries |
| `PATCH` | `/api/admin/alerts/{id}/acknowledge` | Acknowledge an open alert |
| `PATCH` | `/api/admin/alerts/{id}/resolve` | Resolve an alert with a note (audited) |
| `GET` | `/api/admin/action-center/summary` | Counts of active issues by severity and type |
| `GET` | `/api/admin/action-center/issues` | Unified feed of alerts and actionable orders |
| `GET` | `/api/admin/action-center/issues/{issue}` | One issue with its timeline |
| `POST` | `/api/admin/action-center/issues/{issue}/notes` | Add an internal note |
| `PATCH` | `/api/admin/action-center/issues/{issue}/acknowledge` | Acknowledge an issue |
| `PATCH` | `/api/admin/action-center/issues/{issue}/resolve` | Resolve an issue with a note (audited) |

### Admin pages (React)
| Page | Purpose |
|---|---|
| `/admin/login` | Log in |
| `/admin` | Goes to `/admin/orders` |
| `/admin/orders` | List and filter orders |
| `/admin/orders/:id` | One order with its payments, and the two buttons for an order in manual review |
| `/admin/packages` | List, create and edit the packages of one game, for example `?game=freefire`. Roblox also has the switch that pauses the sale of Robux |
| `/admin/reports` | Daily profit report |
| `/admin/roblox/pins` | Stock of Roblox PINs, low stock warning, form to add codes |
| `/admin/suppliers` | What Topix and LimbLox can tell us, and the check of the mappings |
| `/admin/inventory` | Stock Monitoring: supplier health, the shared pool of LimbLox, charts and the stock of every package |
| `/admin/inventory/history` | Stock History: every change of a status, price or quantity |
| `/admin/alerts` | Alerts: open, acknowledged and resolved alerts, with Telegram delivery state. The menu shows the open count |
| `/admin/action-center` | Action Center: alerts and orders that need an admin, with notes, timeline and safe next steps. The menu shows the active count |

- Without a token, every admin page leads to `/admin/login`. After the login, the admin gets the page they asked for.
- When the API answers 401, the frontend deletes the token and shows the login page.
- The admin pages are a separate JavaScript file, so customers never download them.

---

## 14. Monitoring & Alerts

**Telegram messages about orders** (the first two only with `TELEGRAM_ORDER_ALERTS_ENABLED=true`):
- `PAID`: a payment is confirmed. With the package, the player, the amount, the gateway, the reference of the payment and the MD5 of the QR, which Bakong knows
- `DELIVERED`: the supplier has delivered the order. With its reference, for example `TPX...`. No message has the code of a gift card. An order that an admin settles by hand sends nothing
- `FAILED` or `DELIVERY UNCLEAR`: see the first three alerts below

**Telegram alerts fired on:**
- Order enters `manual_review` (supplier failed)
- Order enters `manual_review`, and the supplier may already have delivered it (`delivery_unclear`). This alert names the supplier and its reference, so that an admin looks there first
- Topix has accepted an order and could not deliver it: the customer needs the money back (`delivery_failed`)
- Our balance at Topix is too low for an order, at most one per hour (`low_supplier_balance`)
- A supplier key is missing or rejected, at most one per hour and supplier
- Late payment, possible duplicate payment, or a paid amount that does not match the order
- Payment for an unknown order
- The payment gateway does not work, or refuses our keys, at most one per hour and gateway
- Webhook signature verification failure (potential attack), at most one per minute

**Planned, not built yet:**
- Order in `paid` for > 60s without `completed`
- Daily profit summary at 23:59 KH time
- PIN stock below 10 remaining (Phase 3)

**Logs:**
- Application: `storage/logs/laravel.log`, also has every order that an admin settled by hand (`admin.order.status_changed`), and every pause of the sale of Robux (`admin.robux.paused`)
- Topix, in the application log: `topix.order.accepted`, `topix.report` (every result, with its source `webhook` or `polling`), `topix.poll.failed`, `topix.webhook.invalid_signature`, `topix.webhook.unknown_order`
- Queue: `storage/logs/queue.log`
- Nginx: `/var/log/nginx/`
- All external API calls logged with request ID for debugging

---

## 15. Definition of Done (Architecture)

- [ ] `docker compose up -d` starts all 7 containers cleanly
- [ ] `php artisan migrate --seed` creates base tables + MLBB and Free Fire seed
- [ ] `POST /api/mlbb/lookup` returns IGN and `POST /api/freefire/lookup` returns the nickname in Postman
- [ ] `POST /api/orders` returns KHQR string
- [ ] Payment found by polling → order status transitions to `paid`
- [ ] Queue worker processes `FulfillOrderJob` within 5s
- [ ] The same payment confirmed twice does NOT create duplicate fulfillment
- [ ] Supplier failure → `manual_review` + Telegram alert received
- [ ] Admin can log in and view daily profit
- [ ] `.env.example` documents all required keys
- [ ] HTTPS enforced; HTTP redirects to HTTPS

---

*Last updated: Phase 3 (Roblox, suppliers)*
*Maintainer: [your name]*
*Related docs: `PRD.md`, `ROADMAP.md`, phase PRDs*
```

---