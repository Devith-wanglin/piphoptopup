# បន្ថែម Mermaid Diagrams + `docker-compose.yml`

ខាងក្រោមនេះមាន ២ ផ្នែក៖
1. **Mermaid diagrams** — បន្ថែមចូលក្នុង `ARCHITECTURE.md` (GitHub បង្ហាញរូបភាពស្វ័យប្រវត្តិ)
2. **`docker-compose.yml`** — file ពេញលេញដាក់ក្នុង `docker/docker-compose.yml`

---

## ផ្នែក ១ — Mermaid Diagrams (បន្ថែមក្នុង `ARCHITECTURE.md`)

បន្ថែម section នេះចូលក្នុង `ARCHITECTURE.md` (ឧ. ក្រោម Section 1)៖

````markdown
---

## 1A. Diagrams (Mermaid)

### System Architecture

```mermaid
flowchart TB
    User([User Browser])
    Admin([Admin Browser])

    subgraph Docker["Docker Network: app_net"]
        Nginx[Nginx<br/>:80 / :443]
        React[React SPA<br/>Vite :5173]
        PHP[PHP-FPM<br/>Laravel :9000]
        Queue[Queue Worker<br/>queue:work]
        MySQL[(MySQL<br/>:3306)]
        Redis[(Redis<br/>:6379)]
    end

    subgraph External["External Services"]
        Bakong[Bakong Open API<br/>KHQR]
        Supplier[Supplier APIs<br/>Topix / The Nexus / Smile.one / FazerCards]
        Telegram[Telegram Bot API]
        GameAPI[Game Lookup APIs<br/>MLBB / FF / Roblox]
    end

    User -->|HTTPS| Nginx
    Admin -->|HTTPS| Nginx
    Nginx --> React
    Nginx --> PHP
    PHP --> MySQL
    PHP --> Redis
    PHP -->|generate QR| Bakong
    PHP -->|lookup player| GameAPI
    PHP -->|dispatch job| Redis
    Redis -->|consume| Queue
    Queue -->|fulfill order| Supplier
    Queue -->|alert admin| Telegram
    PHP -->|find payments| Bakong
    Supplier -->|webhook, only Topix| PHP
    Queue --> MySQL
```

### Request Flow (Happy Path + Failure Path)

```mermaid
sequenceDiagram
    autonumber
    participant U as User
    participant F as React SPA
    participant L as Laravel API
    participant G as Game API
    participant B as Bakong
    participant Q as Redis Queue
    participant W as Queue Worker
    participant S as Supplier API
    participant T as Telegram

    U->>F: Enter User ID + Zone ID
    F->>L: POST /api/mlbb/lookup
    L->>G: lookup player
    G-->>L: { ign, valid }
    L-->>F: show IGN
    U->>F: Select package
    F->>L: POST /api/orders
    L->>B: generate dynamic KHQR
    B-->>L: { qr_string, reference }
    L-->>F: return QR + order_number
    U->>B: Scan & pay KHQR
    L->>B: POST /v1/check_transaction_by_md5 (every 10 seconds)
    B-->>L: payment
    L->>L: lock + idempotency
    L->>Q: dispatch FulfillOrderJob
    L-->>F: (poll) status = paid
    Q->>W: consume job
    W->>S: fulfill(order)

    alt Supplier success
        S-->>W: { success, supplier_ref }
        W->>L: order.status = completed
        F->>L: GET /api/orders/t/{public_token}
        L-->>F: completed
        F-->>U: ✅ Success screen
    else Supplier reports later (Topix)
        S-->>W: accepted, { order_id }
        S->>L: POST /api/webhooks/topix (HMAC)
        L->>L: verify signature, order.status = completed or failed
        F->>L: GET /api/orders/t/{public_token}
        L-->>F: completed or failed
    else Supplier fail / timeout
        S-->>W: error
        W->>L: order.status = manual_review
        W->>T: send admin alert
        F->>L: GET /api/orders/t/{public_token}
        L-->>F: manual_review
        F-->>U: "We will process shortly"
    end
```

### Database ER Diagram

```mermaid
erDiagram
    USERS ||--o{ ORDERS : "admin (nullable)"
    GAMES ||--o{ PACKAGES : has
    GAMES ||--o{ ORDERS : "ordered via"
    PACKAGES ||--o{ ORDERS : "selected in"
    ORDERS ||--o{ TRANSACTIONS : "payment attempts"
    ORDERS ||--o{ PIN_CODES : "assigned (Roblox)"
    ORDERS ||--o{ FULFILLMENT_ATTEMPTS : "delivery attempts"

    USERS {
        bigint id PK
        string name
        string email UK
        string password
        enum role "admin|customer"
        decimal wallet_balance
        timestamps
    }

    GAMES {
        bigint id PK
        string slug UK
        string name
        enum input_type "username|uid|uid_zone"
        string region_notice
        boolean is_active
        boolean robux_paused "only Roblox"
        timestamps
    }

    PACKAGES {
        bigint id PK
        bigint game_id FK
        string name
        string primary_sku
        string backup_sku
        enum delivery_type "api_direct|pin_stock"
        decimal cost_price
        decimal sell_price
        string badge_note
        boolean is_active
        timestamps
    }

    ORDERS {
        bigint id PK
        string order_number UK
        bigint user_id FK "nullable"
        bigint game_id FK
        bigint package_id FK
        string player_id
        string zone_id "nullable"
        string player_name
        decimal amount_usd
        decimal amount_khr
        string payment_method
        enum status "pending_payment|paid|processing|completed|manual_review|failed"
        string supplier_ref "nullable"
        string delivered_pin "nullable"
        timestamps
    }

    TRANSACTIONS {
        bigint id PK
        bigint order_id FK
        string gateway
        string md5_hash
        string external_ref UK
        decimal amount
        string currency
        string status
        json raw_payload
        timestamps
    }

    PIN_CODES {
        bigint id PK
        text code "encrypted"
        string code_hash UK
        decimal value_usd "nullable"
        enum status "available|reserved|used|void"
        bigint order_id FK "nullable"
        timestamp used_at "nullable"
        timestamps
    }

    FULFILLMENT_ATTEMPTS {
        bigint id PK
        bigint order_id FK
        string method
        enum status "success|failed"
        text error_message "nullable"
        decimal cost_usd "nullable"
        string supplier_ref "nullable"
        timestamps
    }
```

### Order Status State Machine

```mermaid
stateDiagram-v2
    [*] --> pending_payment: order created + KHQR shown
    pending_payment --> paid: payment found at the gateway
    pending_payment --> failed: payment timeout (30 min)

    paid --> processing: FulfillOrderJob dispatched
    processing --> completed: supplier success
    processing --> manual_review: supplier fail / timeout
    processing --> failed: Topix reports an error, admin refunds

    manual_review --> completed: admin resolves manually
    manual_review --> failed: admin marks failed + refund

    completed --> [*]
    failed --> [*]
```

### Phase Roadmap

```mermaid
gantt
    title Top-Up Game MVP — 3-Phase Roadmap
    dateFormat YYYY-MM-DD
    axisFormat %b %d

    section Phase 1 — MLBB
    Setup Docker + Laravel + React      :p1a, 2025-01-01, 5d
    MLBB lookup + package seed          :p1b, after p1a, 4d
    Bakong KHQR integration             :p1c, after p1b, 5d
    Supplier + Queue jobs               :p1d, after p1c, 4d
    Admin panel + testing + launch      :p1e, after p1d, 5d

    section Phase 2 — Free Fire
    Free Fire lookup + seed             :p2a, after p1e, 4d
    Region notice + test                :p2b, after p2a, 3d
    Launch                              :p2c, after p2b, 2d

    section Phase 3 — Roblox
    Eligibility + lookup API            :p3a, after p2c, 5d
    PIN stock + encryption + lock       :p3b, after p3a, 6d
    Send method + Gift Card method      :p3c, after p3b, 5d
    Concurrency test + launch           :p3d, after p3c, 4d
```
````

---

## ផ្នែក ២ — `docker/docker-compose.yml` (ពេញលេញ)

```yaml
# docker/docker-compose.yml
# Top-Up Game Web App — local development stack
# Usage: cd docker && docker compose up -d

services:

  # ─────────────────────────────────────────────
  # Nginx — reverse proxy + static
  # ─────────────────────────────────────────────
  nginx:
    image: nginx:1.25-alpine
    container_name: topup_nginx
    ports:
      - "80:80"
      - "443:443"
    volumes:
      - ./nginx/default.conf:/etc/nginx/conf.d/default.conf:ro
      - ../backend:/var/www/backend:ro
      - ../frontend/dist:/var/www/frontend:ro
      - nginx_logs:/var/log/nginx
    depends_on:
      - php
      - node
    networks:
      - app_net
    restart: unless-stopped

  # ─────────────────────────────────────────────
  # PHP-FPM — Laravel application
  # ─────────────────────────────────────────────
  php:
    build:
      context: ./php
      dockerfile: Dockerfile
    container_name: topup_php
    volumes:
      - ../backend:/var/www/backend
      - php_vendor:/var/www/backend/vendor
    environment:
      - APP_ENV=${APP_ENV:-local}
      - DB_HOST=mysql
      - DB_PORT=3306
      - DB_DATABASE=${DB_DATABASE:-topupkh}
      - DB_USERNAME=${DB_USERNAME:-root}
      - DB_PASSWORD=${DB_PASSWORD:-secret}
      - REDIS_HOST=redis
      - REDIS_PORT=6379
      - QUEUE_CONNECTION=redis
    depends_on:
      mysql:
        condition: service_healthy
      redis:
        condition: service_healthy
    networks:
      - app_net
    restart: unless-stopped

  # ─────────────────────────────────────────────
  # Queue Worker — Laravel queue:work
  # ─────────────────────────────────────────────
  queue:
    build:
      context: ./php
      dockerfile: Dockerfile
    container_name: topup_queue
    command: php artisan queue:work --queue=high,default,low --tries=3 --timeout=60 --sleep=1
    volumes:
      - ../backend:/var/www/backend
      - php_vendor:/var/www/backend/vendor
    environment:
      - APP_ENV=${APP_ENV:-local}
      - DB_HOST=mysql
      - DB_PORT=3306
      - DB_DATABASE=${DB_DATABASE:-topupkh}
      - DB_USERNAME=${DB_USERNAME:-root}
      - DB_PASSWORD=${DB_PASSWORD:-secret}
      - REDIS_HOST=redis
      - REDIS_PORT=6379
      - QUEUE_CONNECTION=redis
    depends_on:
      mysql:
        condition: service_healthy
      redis:
        condition: service_healthy
    networks:
      - app_net
    restart: unless-stopped

  # ─────────────────────────────────────────────
  # MySQL 8.0 — database
  # ─────────────────────────────────────────────
  mysql:
    image: mysql:8.0
    container_name: topup_mysql
    ports:
      - "127.0.0.1:3306:3306"  # only this computer; remove in production
    environment:
      - MYSQL_DATABASE=${DB_DATABASE:-topupkh}
      - MYSQL_ROOT_PASSWORD=${DB_PASSWORD:-secret}
      - MYSQL_USER=${DB_USER:-topup}
      - MYSQL_PASSWORD=${DB_USER_PASSWORD:-topuppass}
    volumes:
      - mysql_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "localhost", "-p${DB_PASSWORD:-secret}"]
      interval: 10s
      timeout: 5s
      retries: 5
      start_period: 30s
    networks:
      - app_net
    restart: unless-stopped

  # ─────────────────────────────────────────────
  # Redis 7 — queue + cache
  # ─────────────────────────────────────────────
  redis:
    image: redis:7-alpine
    container_name: topup_redis
    ports:
      - "127.0.0.1:6379:6379"  # only this computer; remove in production
    command: redis-server --appendonly yes --maxmemory 256mb --maxmemory-policy allkeys-lru
    volumes:
      - redis_data:/data
    healthcheck:
      test: ["CMD", "redis-cli", "ping"]
      interval: 10s
      timeout: 3s
      retries: 5
    networks:
      - app_net
    restart: unless-stopped

  # ─────────────────────────────────────────────
  # Node — React dev server (Vite)
  # ─────────────────────────────────────────────
  node:
    image: node:20-alpine
    container_name: topup_node
    working_dir: /app
    command: sh -c "npm install && npm run dev -- --host 0.0.0.0"
    ports:
      - "5173:5173"
    volumes:
      - ../frontend:/app
      - node_modules:/app/node_modules
    environment:
      - VITE_API_BASE_URL=http://localhost/api
    networks:
      - app_net
    restart: unless-stopped

# ─────────────────────────────────────────────
# Networks
# ─────────────────────────────────────────────
networks:
  app_net:
    driver: bridge

# ─────────────────────────────────────────────
# Volumes (persistent data)
# ─────────────────────────────────────────────
volumes:
  mysql_data:
  redis_data:
  nginx_logs:
  php_vendor:
  node_modules:
```

---

## ផ្នែក ៣ — File បន្ថែមដែលត្រូវការ (ខ្លីៗ)

### `docker/php/Dockerfile`

```dockerfile
FROM php:8.3-fpm

# System deps
RUN apt-get update && apt-get install -y \
    git curl zip unzip libzip-dev libpng-dev libonig-dev libxml2-dev \
    && rm -rf /var/lib/apt/lists/*

# PHP extensions
RUN docker-php-ext-install pdo_mysql mbstring zip bcmath gd

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Redis extension
RUN pecl install redis && docker-php-ext-enable redis

WORKDIR /var/www/backend

# Copy app (dev: mounted as volume)
COPY --chown=www-data:www-data . /var/www/backend

USER www-data

EXPOSE 9000
CMD ["php-fpm"]
```

### `docker/nginx/default.conf`

```nginx
server {
    listen 80;
    server_name localhost;

    root /var/www/backend/public;
    index index.php;

    # Laravel API + admin
    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    # PHP-FPM
    location ~ \.php$ {
        fastcgi_pass php:9000;
        fastcgi_index index.php;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
    }

    # React dev proxy (optional — you can hit :5173 directly)
    location /app/ {
        proxy_pass http://node:5173/;
        proxy_http_version 1.1;
        proxy_set_header Upgrade $http_upgrade;
        proxy_set_header Connection "upgrade";
        proxy_set_header Host $host;
    }

    location ~ /\.(?!well-known).* {
        deny all;
    }
}
```

### `.env.example` (repo root — ត្រូវចម្លងទៅ `.env`)

```env
# ── Docker compose vars ──
APP_ENV=local
DB_DATABASE=topupkh
DB_USERNAME=root
DB_PASSWORD=secret
DB_USER=topup
DB_USER_PASSWORD=topuppass

# ── Laravel app ──
APP_NAME=TopUpKH
APP_URL=http://localhost
APP_KEY=

# ── Bakong ──
BAKONG_API_URL=https://api-bakong.nbc.gov.kh
BAKONG_TOKEN=
BAKONG_MERCHANT_ID=

# ── Supplier ──
MLBB_LOOKUP_DRIVER=mock
FREE_FIRE_LOOKUP_DRIVER=mock
ROBLOX_LOOKUP_DRIVER=mock
ROBLOX_STOCK_GROUP_URL=
SUPPLIER_DRIVER=mock
SUPPLIER_MARKUP_PERCENT=10
TOPIX_BASE_URL=https://api.topix.one
TOPIX_API_KEY=
TOPIX_WEBHOOK_SECRET=
TOPIX_ORIGIN=https://piphoptopup.com.de
TOPIX_PREFIX=TOPUKH
NEXUS_BASE_URL=https://thenexus.store/api/reseller/v1
NEXUS_API_KEY=
SMILE_ONE_BASE_URL=
SMILE_ONE_UID=
SMILE_ONE_EMAIL=
SMILE_ONE_API_KEY=
ROBLOX_PIN_SUPPLIER=stock
FAZERCARDS_BASE_URL=https://api.fzr.cards/api/v2
FAZERCARDS_API_KEY=

# ── Telegram ──
TELEGRAM_BOT_TOKEN=
TELEGRAM_ADMIN_CHAT_ID=

# ── Frontend ──
VITE_API_BASE_URL=http://localhost/api
VITE_APP_NAME=TopUpKH
```

---

## ✅ របៀបដំណើរការ (Quick Start)

```bash
# 1. Clone repo & enter
cd project

# 2. Copy env
cp .env.example .env

# 3. Start stack
cd docker
docker compose up -d

# 4. Install Laravel deps (first time)
docker compose exec php composer install

# 5. Generate key
docker compose exec php php artisan key:generate

# 6. Migrate + seed
docker compose exec php php artisan migrate --seed

# 7. Access
# API:      http://localhost/api
# Frontend: http://localhost:5173
# MySQL:    127.0.0.1:3306 (only from this computer)
# Redis:    127.0.0.1:6379 (only from this computer)
```

**Verify all 6 containers are running:**
```bash
docker compose ps
# Expected: nginx, php, queue, mysql, redis, node — all "Up"
```

---

## 📌 ចំណាំសំខាន់

| ចំណុច | សេចក្តីពន្យល់ |
|---|---|
| **Production** | បង្កើត `docker-compose.prod.yml` — ដក `node` dev server, ដក port 3306/6379 ចេញពី public, បន្ថែម certbot/SSL |
| **Queue worker** | `queue` service ត្រូវ restart ក្រោយ deploy → `docker compose exec queue php artisan queue:restart` |
| **MySQL backup** | `docker compose exec mysql mysqldump -u root -p topupkh > backup.sql` (schedule daily) |
| **Volume reset** | បើចង់លុប data ទាំងអស់ → `docker compose down -v` (ប្រយ័ត្ន!) |
| **Network** | Service ទាំងអស់និយាយគ្នាតាមឈ្មោះ service (`mysql`, `redis`, `php`) មិនមែន `localhost` |

---

តើអ្នកចង់ឱ្យខ្ញុំបង្កើត **`docker-compose.prod.yml`** (សម្រាប់ production) ឬ **`ROADMAP.md`** (week-by-week schedule) បន្ថែមទេ? ប្រាប់ខ្ញុំបាន។