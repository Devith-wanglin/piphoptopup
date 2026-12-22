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
5. Bakong webhook confirms payment → triggers fulfillment.

---

## 2. Tech Stack

| Layer | Technology | Version | Notes |
|---|---|---|---|
| Backend | Laravel | 11.x | Unified API + Queue + Admin |
| Frontend | React | 18.x | SPA, Vite build |
| Styling | Tailwind CSS | 3.x | Utility-first |
| Database | MySQL | 8.0 | InnoDB, utf8mb4 |
| Queue / Cache | Redis | 7.x | Laravel queue + cache |
| Web Server | Nginx | 1.25+ | Reverse proxy + static |
| PHP | PHP-FPM | 8.3 | |
| Container | Docker + Compose | latest | |
| Payment | Bakong Open API (KHQR) | v1 | Dynamic QR + md5 verify |
| Supplier | Smile.one (Phase 1) | - | Reseller API |
| Alerts | Telegram Bot API | - | Admin notifications |
| Testing | Postman | - | API collections per phase |

---

## 3. Docker Containers

| Service | Image | Port | Volume | Purpose |
|---|---|---|---|---|
| `nginx` | nginx:alpine | 80, 443 | `./docker/nginx` | Reverse proxy, SSL |
| `php` | php:8.3-fpm | - | `./backend` | Laravel app |
| `mysql` | mysql:8.0 | 3306 | `mysql_data` | Database |
| `redis` | redis:7-alpine | 6379 | `redis_data` | Queue + cache |
| `node` | node:20-alpine | 5173 | `./frontend` | React dev server |
| `queue` | php:8.3-fpm | - | `./backend` | `queue:work` runner |

**Network:** all services on one Docker bridge network `app_net`.
**Persistent volumes:** `mysql_data`, `redis_data` (backed up in production).

---

## 4. Folder Structure

```
project/
├── backend/                          # Laravel application
│   ├── app/
│   │   ├── Http/
│   │   │   ├── Controllers/
│   │   │   │   ├── Api/              # Public API (lookup, orders)
│   │   │   │   └── Admin/            # Admin panel controllers
│   │   │   ├── Middleware/
│   │   │   └── Requests/             # Form validation
│   │   ├── Models/                   # Eloquent models
│   │   ├── Services/                 # Business logic
│   │   │   ├── Games/
│   │   │   │   ├── GameService.php       # Lists active games for GET /api/games
│   │   │   │   ├── PackageService.php    # Lists active packages for GET /api/packages
│   │   │   │   ├── MlbbService.php       # MLBB player lookup with a 5-minute cache
│   │   │   │   ├── FreeFireService.php
│   │   │   │   ├── RobloxService.php
│   │   │   │   └── Lookup/
│   │   │   │       └── MockMlbbLookupDriver.php  # Fake lookup until Smile.one credentials exist
│   │   │   ├── Payment/
│   │   │   │   ├── BakongService.php        # Payment QR through the driver set in BAKONG_DRIVER
│   │   │   │   ├── MockBakongDriver.php     # Fake KHQR until Bakong credentials exist
│   │   │   │   └── ExchangeRateService.php  # Converts USD prices to KHR
│   │   │   ├── Orders/
│   │   │   │   ├── OrderService.php         # Creates orders and returns their status to guests
│   │   │   │   └── OrderNumberService.php   # Issues TKH-YYYYMMDD-NNNN numbers
│   │   │   └── Supplier/
│   │   │       └── SmileOneService.php
│   │   ├── Interfaces/               # Contracts
│   │   │   ├── PaymentInterface.php
│   │   │   ├── SupplierInterface.php
│   │   │   └── GameLookupInterface.php
│   │   ├── Jobs/                     # Queue jobs
│   │   │   ├── FulfillOrderJob.php
│   │   │   ├── VerifyPaymentJob.php
│   │   │   └── AssignPinJob.php      # Phase 3 only
│   │   └── Exceptions/
│   ├── database/
│   │   ├── migrations/
│   │   └── seeders/
│   ├── routes/
│   │   ├── api.php                   # Public API routes
│   │   └── web.php                   # Admin + webhook routes
│   ├── config/
│   ├── .env.example
│   └── composer.json
│
├── frontend/                         # React SPA
│   ├── src/
│   │   ├── pages/
│   │   │   ├── Checkout/             # 3-step guest checkout
│   │   │   └── Admin/                # Admin dashboard
│   │   ├── components/
│   │   ├── api/                      # Axios client
│   │   ├── hooks/
│   │   └── main.jsx
│   ├── index.html
│   ├── vite.config.js
│   └── package.json
│
├── docker/
│   ├── nginx/
│   │   └── default.conf
│   ├── php/
│   │   └── Dockerfile
│   └── docker-compose.yml
│
├── docs/
│   ├── PRD.md                        # Master PRD
│   ├── PRD-Phase1-MLBB.md
│   ├── PRD-Phase2-FreeFire.md
│   ├── PRD-Phase3-Roblox.md
│   ├── ARCHITECTURE.md               # THIS FILE
│   └── ROADMAP.md
│
├── postman/
│   └── collection.json
│
└── .github/
    └── workflows/
        └── deploy.yml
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
[6] Bakong → POST /webhook/bakong  (with md5 hash)
      │
      ▼
[7] Laravel verifies md5 signature
      │  idempotency check: external_ref already processed?
      │  if new → update order status = paid
      │  dispatch FulfillOrderJob to Redis queue
      ▼
[8] Queue worker runs FulfillOrderJob
      │  calls SmileOneService → supplier API
      ▼
[9a] Supplier success → order.status = completed
      │  supplier_ref saved
      ▼
[10] Frontend polls GET /api/orders/{order_number}
      │  sees completed → shows success screen

[9b] Supplier failure / timeout → order.status = manual_review
      │  TelegramService → alert admin
      │  Admin resolves manually in panel
```

---

## 6. Database Relationships

```
games (1) ─────< (N) packages
games (1) ─────< (N) orders
packages (1) ──< (N) orders
orders (1) ────< (N) transactions
packages (1) ──< (N) pin_stocks        [Phase 3 only]
orders (1) ────< (N) pin_stocks        [Phase 3 only]
```

**Key design decisions:**
- `orders` vs `transactions` are separate: one order may have multiple payment attempts.
- `pin_stocks` only exists from Phase 3 (Roblox). Phase 1–2 never touch it.
- `user_id` on `orders` is nullable (guest checkout). `users` table is admin-only in MVP.
- `packages` stores both `cost_price` (from supplier) and `sell_price` (shown to user) → profit calculated per order.
- `orders.cost_price_snapshot` is copied from `packages.cost_price` when the order is created, so later price edits do not change past profit. Profit reports use the snapshot and fall back to `packages.cost_price` when it is null. It is never exposed to guests.
- `orders` also stores the payment QR (`qr_string`, `qr_image_url`, `expires_at`) and `failure_reason` (for example `payment_expired`). All of these columns are nullable.
- `order_sequences` (`date` primary key, `last_number`) holds one counter per UTC day. `OrderNumberService` locks the row with `lockForUpdate()`, so two orders never get the same number. A number is skipped when QR generation fails.

**Indexes:**
- `orders.order_number` (unique)
- `orders.status` (for admin filtering + queue scans)
- `transactions.external_ref` (unique — idempotency guard)
- `pin_stocks.status` + `pin_stocks.package_id` (fast PIN assignment)

---

## 7. Queue & Jobs

**Queue names:** `high`, `default`, `low`

| Job | Queue | Timeout | Retries | Purpose |
|---|---|---|---|---|
| `VerifyPaymentJob` | high | 30s | 3 | Confirm Bakong webhook |
| `FulfillOrderJob` | high | 60s | 3 | Call supplier API |
| `AssignPinJob` | high | 10s | 1 | Assign Roblox PIN (Phase 3) |
| `NotifyAdminJob` | default | 10s | 2 | Telegram alert |
| `DailyReportJob` | low | 120s | 1 | Daily profit summary |

**Worker command:**
```bash
php artisan queue:work --queue=high,default,low --tries=3 --timeout=60
```

**Failure handling:**
- After 3 failed attempts → order moves to `manual_review`.
- `NotifyAdminJob` fires Telegram alert.
- Failed jobs logged to `failed_jobs` table for debugging.

---

## 8. Security Layers

| Threat | Mitigation |
|---|---|
| Duplicate fulfillment | Idempotency check on `transactions.external_ref` + `DB::transaction()` + `lockForUpdate()` |
| Race condition on PIN | Phase 3: `lockForUpdate()` inside transaction; status `available → reserved → sold` |
| PIN data leak | `Crypt::encrypt()` in DB; never logged in plain text |
| API abuse | `throttle:60,1` middleware on all public routes |
| Webhook spoofing | Verify Bakong md5 hash before processing |
| Secret leakage | All secrets in `.env`, never committed; `.env.example` only |
| HTTPS downgrade | Nginx redirects 80 → 443; HSTS enabled |
| Invalid game IDs | Server-side validation on every lookup and order creation |
| Supplier downtime | Auto-fallback to `manual_review` + Telegram alert |

**Additional rules:**
- No customer accounts in MVP → no password storage risk.
- Admin panel behind Laravel auth + `role=admin` middleware.
- All webhook endpoints accept only `POST` with verified signature.
- Roblox eligibility (Phase 3) re-checked server-side before every Send, not trusted from client.

---

## 9. Payment Interface Pattern

```php
// app/Interfaces/PaymentInterface.php
interface PaymentInterface {
    public function generateQr(Order $order): array;      // returns { qr_string, qr_image_url, reference, expires_at }
}
```
`verifyWebhook()` and `getStatus()` will be added together with the Bakong webhook.

**Implementations:**
```
PaymentInterface
  ├── BakongService       (Phase 1 — dynamic KHQR)
  ├── AbaPayWayService    (Phase 2+ — post registration)
  └── CardGatewayService  (Phase 2+ — Visa/Mastercard)
```

**Bakong driver:** `BakongService` picks its driver from `BAKONG_DRIVER` (`mock` or `bakong`, default `mock`). `MockBakongDriver` returns a deterministic `MOCK-KHQR|<order_number>|<amount_khr>|KHR` string that cannot be paid. The real `bakong` driver is not implemented yet and returns 503 `PAYMENT_UNAVAILABLE`.

**Why:** adding a new gateway in Phase 2+ = write one class, register in `config/services.php`, update `.env`. No changes to order flow.

**Same pattern for suppliers:**
```php
// app/Interfaces/SupplierInterface.php
interface SupplierInterface {
    public function lookupPlayer(string $gameSlug, array $input): array;
    public function fulfill(Order $order): array;        // returns { success, supplier_ref }
}
```
```
SupplierInterface
  ├── SmileOneService     (Phase 1 — primary)
  ├── MooGoldService      (Phase 2+ — backup)
  └── SeagmService        (Phase 2+ — backup)
```

---

## 10. Environment Variables (`.env` keys)

```env
# App
APP_NAME=TopUpKH
APP_ENV=local
APP_KEY=
APP_URL=https://topupkh.example.com
APP_DEBUG=false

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

# Bakong Payment
BAKONG_DRIVER=mock               # mock | bakong; a mock QR cannot be paid
BAKONG_API_URL=https://api-bakong.nbc.gov.kh
BAKONG_TOKEN=
BAKONG_MERCHANT_ID=
BAKONG_WEBHOOK_SECRET=

# Supplier
MLBB_LOOKUP_DRIVER=mock          # mock | smileone; never mock in production
SUPPLIER_PRIMARY=smileone
SMILEONE_API_URL=
SMILEONE_API_KEY=
SUPPLIER_MARKUP_PERCENT=10

# Telegram
TELEGRAM_BOT_TOKEN=
TELEGRAM_ADMIN_CHAT_ID=

# Frontend
VITE_API_BASE_URL=https://topupkh.example.com/api
VITE_APP_NAME=TopUpKH
```

**Rules:**
- Never commit `.env` — only `.env.example`.
- Production uses a separate `.env.production` mounted at deploy time.
- Rotate Bakong token and supplier API key quarterly.

---

## 11. Run Commands

### Local development
```bash
# Start all containers
docker compose up -d

# Install dependencies
docker compose exec php composer install
docker compose exec node npm install

# Migrate + seed
docker compose exec php php artisan migrate
docker compose exec php php artisan db:seed

# Start queue worker
docker compose exec php php artisan queue:work --queue=high,default,low

# Frontend dev server (already running via node container on :5173)
# Access: http://localhost:5173
```

### Production deploy
```bash
# Build & push images
docker compose -f docker-compose.prod.yml build
docker compose -f docker-compose.prod.yml push

# On server
docker compose -f docker-compose.prod.yml pull
docker compose -f docker-compose.prod.yml up -d
docker compose exec php php artisan migrate --force
docker compose exec php php artisan config:cache
docker compose exec php php artisan route:cache
```

### Useful artisan commands
```bash
php artisan queue:restart             # reload workers after deploy
php artisan queue:failed              # list failed jobs
php artisan queue:retry all           # retry failed jobs
php artisan schedule:work             # daily report scheduler
```

**Production notes:**
- **Launch blocker:** Production requires `MLBB_LOOKUP_DRIVER=smileone` + real credentials; mock is dev/test only. `MlbbService` logs a critical error and returns 503 when production uses the mock.
- HTTPS via Let's Encrypt (certbot) or Cloudflare.
- Daily MySQL backup → `mysqldump` to S3.
- Queue workers run as supervisor-managed processes.
- Monitoring: Telegram alerts for `manual_review` count > threshold.

---

## 12. Phase Mapping

| Component | Phase 1 (MLBB) | Phase 2 (Free Fire) | Phase 3 (Roblox) |
|---|---|---|---|
| Payment | Bakong KHQR | Bakong KHQR | Bakong KHQR |
| Supplier | Smile.one | Smile.one | Smile.one + PIN stock |
| Tables | base 5 tables | base (no change) | + `pin_stocks` |
| Services | `MlbbService` | + `FreeFireService` | + `RobloxService` |
| Jobs | `FulfillOrderJob` | same | + `AssignPinJob` |
| Lookup API | `/api/mlbb/lookup` | + `/api/freefire/lookup` | + `/api/roblox/lookup` |
| Input type | `uid_zone` | `uid` | `username` + method |
| Eligibility | none | none | 16+ / Kids / Select check |
| PIN handling | none | none | encrypted, locked |
| Regions | Global / KH | KH / SG / MY / PH | Global |
| Delivery time | 1–5s | 1–5s | 1–5s or instant PIN |

**Base tables (Phase 1):** `users`, `games`, `packages`, `orders`, `transactions`
**Support table (Phase 1):** `order_sequences` (daily order number counter)
**Phase 3 addition:** `pin_stocks` only

---

## 13. API Endpoints (Summary)

### Public API
| Method | Endpoint | Phase | Purpose |
|---|---|---|---|
| `POST` | `/api/mlbb/lookup` | 1 | Fetch IGN by User ID + Zone ID |
| `POST` | `/api/freefire/lookup` | 2 | Fetch nickname by UID |
| `POST` | `/api/roblox/lookup` | 3 | Fetch Display Name + Avatar + eligibility |
| `GET` | `/api/packages?game={slug}` | 1 | List active packages |
| `POST` | `/api/orders` | 1 | Create order + generate KHQR |
| `GET` | `/api/orders/{order_number}` | 1 | Poll order status |

### Webhooks
| Method | Endpoint | Phase | Purpose |
|---|---|---|---|
| `POST` | `/webhook/bakong` | 1 | Payment confirmation (md5 verified) |

### Admin (auth required)
| Method | Endpoint | Purpose |
|---|---|---|
| `GET` | `/admin/orders` | List + filter orders |
| `PATCH` | `/admin/orders/{id}/status` | Change order status |
| `GET` | `/admin/reports/daily` | Daily profit report |
| `POST` | `/admin/packages/{id}` | Edit package pricing |
| `POST` | `/admin/pin-stocks/upload` | Upload Roblox PINs (Phase 3) |

---

## 14. Monitoring & Alerts

**Telegram alerts fired on:**
- Order enters `manual_review` (supplier failed)
- Order in `paid` for > 60s without `completed`
- Daily profit summary at 23:59 KH time
- PIN stock below 10 remaining (Phase 3)
- Webhook signature verification failure (potential attack)

**Logs:**
- Application: `storage/logs/laravel.log`
- Queue: `storage/logs/queue.log`
- Nginx: `/var/log/nginx/`
- All external API calls logged with request ID for debugging

---

## 15. Definition of Done (Architecture)

- [ ] `docker compose up -d` starts all 6 containers cleanly
- [ ] `php artisan migrate --seed` creates base tables + MLBB seed
- [ ] `POST /api/mlbb/lookup` returns IGN in Postman
- [ ] `POST /api/orders` returns KHQR string
- [ ] Bakong webhook → order status transitions to `paid`
- [ ] Queue worker processes `FulfillOrderJob` within 5s
- [ ] Double webhook does NOT create duplicate fulfillment
- [ ] Supplier failure → `manual_review` + Telegram alert received
- [ ] Admin can log in and view daily profit
- [ ] `.env.example` documents all required keys
- [ ] HTTPS enforced; HTTP redirects to HTTPS

---

*Last updated: Phase 1 kickoff*
*Maintainer: [your name]*
*Related docs: `PRD.md`, `ROADMAP.md`, phase PRDs*
```

---