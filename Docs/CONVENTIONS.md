# ២ Files សម្រាប់ Agent — Copy-Paste បានភ្លាម

---

## 📄 File ១ — `docs/CONVENTIONS.md`

```markdown
# CONVENTIONS.md — Coding Rules & Conventions

> Every developer and AI agent MUST follow these rules.
> When in doubt, prefer consistency over cleverness.

---

## 1. Language

- **Code, comments, identifiers, commits, branches:** English ONLY.
- **UI text:** English (Phase 1). Khmer optional later.
- **Docs (PRD, ARCHITECTURE):** English.
- Never mix Khmer in code identifiers or variable names.

---

## 2. Git Workflow

### Branches
| Type | Pattern | Example |
|---|---|---|
| Feature | `feature/<phase>-<scope>` | `feature/phase1-mlbb-lookup` |
| Fix | `fix/<scope>` | `fix/bakong-webhook-md5` |
| Docs | `docs/<scope>` | `docs/api-contract` |
| Chore | `chore/<scope>` | `chore/update-deps` |

- `main` = always deployable. Never commit directly to `main`.
- One feature = one branch = one Pull Request.
- Rebase on `main` before merging.

### Commits — Conventional Commits
```
<type>(<scope>): <subject>

[optional body]
```
**Types:** `feat`, `fix`, `docs`, `style`, `refactor`, `test`, `chore`, `perf`
**Scopes (examples):** `mlbb`, `order`, `bakong`, `supplier`, `admin`, `docker`, `db`

Examples:
```
feat(mlbb): add player lookup endpoint
fix(bakong): verify md5 hash before updating order
docs(prd): add Phase 1 acceptance criteria
chore(docker): add queue worker service
```

### Pull Requests
- Title = same as main commit.
- Description must list:
  1. What changed
  2. How to test (commands + expected result)
  3. Related PRD section / acceptance criteria
- Must pass CI (tests + build).
- **Never merge your own PR without review** (even AI agent → user reviews).

### Never commit
- `.env` or any secret
- `vendor/`, `node_modules/`
- `storage/logs/*`
- Compiled assets (`dist/`, `build/`)
- Large binaries, database dumps

---

## 3. Laravel (Backend) Conventions

### PHP style
- Follow **PSR-12**.
- Use **strict types** in every file:
  ```php
  <?php
  declare(strict_types=1);
  ```
- Run `./vendor/bin/pint` before every commit.
- Use **typed properties** and **return types** always.
- No `dd()`, `dump()`, `var_dump()`, `print_r()` in committed code.

### Folder responsibilities
| Folder | Responsibility | Never |
|---|---|---|
| `Controllers/Api` | HTTP in/out only | Business logic |
| `Controllers/Admin` | Admin panel endpoints | Business logic |
| `Requests/` | Input validation | DB queries |
| `Services/` | Business logic + external API calls | HTTP response |
| `Jobs/` | Async work | Direct HTTP response |
| `Models/` | Eloquent relations + scopes | Complex logic |
| `Interfaces/` | Contracts | Implementation |
| `Exceptions/` | Custom exceptions | Logic |

### Controller rules
- One controller = one resource (`OrderController`, `MlbbController`).
- Max ~10 lines per method. Delegate to Service.
- Always return `JsonResponse` with explicit status.
- Never call `Model::query()` directly in controller.

✅ Correct:
```php
public function lookup(LookupMlbbRequest $request, MlbbService $service): JsonResponse
{
    $result = $service->lookupPlayer(
        $request->validated('user_id'),
        $request->validated('zone_id'),
    );

    return response()->json($result);
}
```

❌ Wrong:
```php
public function lookup(Request $request) {
    $url = "https://api.mlbb.com/...?id=".$request->user_id;
    $data = file_get_contents($url);
    return response()->json(json_decode($data));
}
```

### Service rules
- One service = one external domain (`MlbbService`, `BakongService`, `SmileOneService`).
- Constructor-inject dependencies via DI.
- Throw custom exceptions (not generic `Exception`).
- Never return HTTP responses. Return arrays or DTOs.
- Use `Http::timeout(10)` for all external calls — **never** `file_get_contents()` or raw cURL.
- Log external calls with correlation ID:
  ```php
  Log::info('mlbb.lookup', ['user_id' => $id, 'result' => $result]);
  ```

### Job rules
- All jobs implement `ShouldQueue`.
- Jobs must be **idempotent** — safe to run twice.
- Jobs must set `$tries`, `$timeout`, `$backoff`.
- Jobs must call `$this->fail()` on permanent errors.
- Never call external APIs from controllers — always dispatch a job.

### Model rules
- Use `$fillable` (not `$guarded = []`).
- Cast: `'status' => OrderStatus::class` (enum) for status columns.
- Cast: `'raw_payload' => 'array'` for JSON columns.
- Relationships always typed with return type:
  ```php
  public function game(): BelongsTo { return $this->belongsTo(Game::class); }
  ```
- No business logic in models — use Services.

### Validation
- ALL input validated via `FormRequest`.
- Never trust client input. Re-validate critical fields server-side.
- Example rule:
  ```php
  'user_id' => ['required', 'string', 'regex:/^\d{6,12}$/'],
  'zone_id' => ['required', 'string', 'regex:/^\d{2,5}$/'],
  ```

### Transactions & locking
```php
DB::transaction(function () use ($order) {
    $fresh = Order::whereKey($order->id)->lockForUpdate()->first();
    if ($fresh->status !== OrderStatus::PendingPayment) {
        return; // idempotency guard
    }
    $fresh->update(['status' => OrderStatus::Paid]);
    FulfillOrderJob::dispatch($fresh);
});
```

### Database
- Migration naming: `YYYY_MM_DD_HHMMSS_create_orders_table.php`.
- Always add indexes for foreign keys and status columns.
- Use `unsignedBigInteger` for FKs.
- All tables `utf8mb4_unicode_ci`.
- Never edit a merged migration — create a new one.
- Seeders must be **idempotent** (`updateOrCreate`).
  - Exception: `PackageSeeder` uses `firstOrCreate`, so seeding again never resets prices edited by an admin.

---

## 4. React (Frontend) Conventions

### Structure
```
src/
├── pages/        ← route-level components
├── components/   ← reusable UI
├── api/          ← axios client + endpoint functions
├── hooks/        ← custom hooks
├── utils/        ← pure helpers
└── main.jsx
```

### Rules
- Functional components + hooks ONLY (no class components).
- One component per file. File name = Component name (`OrderStatus.jsx`).
- Use `.jsx` extension for components.
- Props destructured in signature:
  ```jsx
  export default function PackageCard({ pkg, onSelect }) { ... }
  ```
- Never call `fetch`/`axios` directly in components — use `src/api/`.
- All API calls via `src/api/client.js` (single axios instance with baseURL + interceptors).
- Loading + error states for every async call.
- No inline styles — Tailwind classes only.

### Naming
- Components: `PascalCase` (`CheckoutPage.jsx`)
- Hooks: `useCamelCase` (`useOrderPolling.js`)
- Functions/vars: `camelCase`
- Constants: `SCREAMING_SNAKE_CASE`

### Example API wrapper
```js
// src/api/orders.js
import client from './client';

export const createOrder = (payload) =>
  client.post('/orders', payload).then(r => r.data);

export const pollOrder = (orderNumber) =>
  client.get(`/orders/${orderNumber}`).then(r => r.data);
```

---

## 5. API Rules

- All API routes under `/api/*`.
- RESTful verbs: `GET` read, `POST` create, `PATCH` update, `DELETE` remove.
- Always return JSON, never HTML.
- Consistent error shape:
  ```json
  { "error": { "code": "INVALID_PLAYER_ID", "message": "..." } }
  ```
- Success shape: `{ "data": ... }` OR flat object (documented in API-CONTRACT).
- Status codes:
  | Code | When |
  |---|---|
  | 200 | Success (GET/PATCH) |
  | 201 | Created (POST) |
  | 400 | Validation failed |
  | 401 | Unauthenticated |
  | 403 | Forbidden (non-admin) |
  | 404 | Not found |
  | 422 | Unprocessable (business error) |
  | 429 | Rate limited |
  | 500 | Server error |
- Rate limit: `throttle:60,1` on all public routes.
- Never leak stack traces in production (`APP_DEBUG=false`).

---

## 6. Security Rules

- All secrets in `.env` only. Never in code, never in frontend.
- Never log secrets or PIN codes.
- Encrypt sensitive columns with `Crypt::encrypt()` (e.g., `pin_stocks.pin_code`).
- Verify webhook signatures before any DB write.
- Use `DB::transaction()` + `lockForUpdate()` for any state change that could race.
- Idempotency guard on every webhook handler:
  ```php
  if (Transaction::where('external_ref', $ref)->exists()) {
      return response()->json(['ok' => true]); // already processed
  }
  ```

---

## 7. Testing Rules

### Backend
- Every Service method has at least one feature test.
- Test happy path + failure path + edge case.
- Use `RefreshDatabase` trait.
- Mock external APIs with `Http::fake()` — **never hit real APIs in tests**.

### Frontend
- Component tests for interactive parts only (Phase 1: checkout step).
- Use Testing Library + Vitest.
- Snapshot tests are NOT a substitute for behavior tests.

### Required tests before merge
- `php artisan test` passes
- `npm run build` succeeds
- Manual Postman run for new endpoints (saved to `postman/collection.json`)

---

## 8. Documentation Rules

- Update `API-CONTRACT.md` when adding/changing any endpoint.
- Update `PRD-PhaseX.md` when changing scope.
- Every new `.env` variable → add to `.env.example` with comment.
- Every new Service → add one-line purpose in `ARCHITECTURE.md` Section 4.

---

## 9. Naming Glossary (use these exact names)

| Concept | Name |
|---|---|
| Order number | `order_number` (e.g., `TKH-20250101-0001`) |
| Game slug (MLBB) | `mlbb` |
| Game slug (Free Fire) | `freefire` |
| Game slug (Roblox) | `roblox` |
| Order statuses | `pending_payment`, `paid`, `processing`, `completed`, `manual_review`, `failed` |
| Payment gateway (Phase 1) | `bakong` |
| Supplier (Phase 1) | `smileone` |
| Currency codes | `USD`, `KHR` |
| Bakong webhook route | `/webhook/bakong` |
| Queue names | `high`, `default`, `low` |
| Queue jobs | `FulfillOrderJob`, `VerifyPaymentJob`, `NotifyAdminJob` |

---

## 10. Definition of Done (per task)

A task is DONE when:
- [ ] Code follows these conventions
- [ ] `php artisan test` passes
- [ ] `./vendor/bin/pint` clean
- [ ] `npm run build` succeeds
- [ ] New endpoint tested in Postman and saved
- [ ] `.env.example` updated if new var added
- [ ] No TODO / dd / console.log in committed code
- [ ] PR description filled with test steps
```

---

## 📄 File ២ — `docs/API-CONTRACT.md` (Phase 1 only)

```markdown
# API-CONTRACT.md — Phase 1 (MLBB)

> Contract between backend and frontend. Every endpoint here MUST be implemented exactly as described.
> Base URL (local): `http://localhost/api`
> Content-Type: `application/json`
> Auth: none for public endpoints. Admin endpoints require Laravel session (Sanctum/Guard).

---

## 1. Common

### Headers
```
Content-Type: application/json
Accept: application/json
```

### Success response shape
Most endpoints return a flat JSON object. `GET /api/orders/{order_number}` returns `{ "data": {...} }` — see per-endpoint spec.

### Error response shape (always this exact structure)
```json
{
  "error": {
    "code": "ERROR_CODE_ENUM",
    "message": "Human-readable message"
  }
}
```

### Standard error codes
| Code | HTTP | When |
|---|---|---|
| `VALIDATION_FAILED` | 400 | FormRequest validation failed |
| `INVALID_PLAYER` | 422 | Game lookup says ID invalid |
| `LOOKUP_UNAVAILABLE` | 503 | Game API down |
| `PACKAGE_NOT_FOUND` | 404 | package_id doesn't exist / inactive |
| `ORDER_NOT_FOUND` | 404 | order_number not found |
| `ORDER_ALREADY_PAID` | 409 | creating duplicate payment |
| `RATE_LIMITED` | 429 | too many requests |
| `WEBHOOK_INVALID_SIGNATURE` | 401 | Bakong md5 mismatch |
| `SERVER_ERROR` | 500 | unexpected error |

### Rate limiting
- All `/api/*` endpoints: `60 requests / minute / IP`.
- 429 response includes `Retry-After` header.

### Order statuses (enum)
`pending_payment` → `paid` → `processing` → `completed`
Failure branches: `manual_review`, `failed`

---

## 2. Endpoints (Phase 1)

### 2.1 Lookup MLBB Player

**Purpose:** Auto-fetch In-Game Name (IGN) before payment.

```
POST /api/mlbb/lookup
```

**Request body**
```json
{
  "user_id": "123456789",
  "zone_id": "1234"
}
```

**Validation**
- `user_id`: required, string, digits only, 6–15 chars
- `zone_id`: required, string, digits only, 2–5 chars
- Input stripping: if client sends `"123456789 (1234)"`, backend must split to `user_id=123456789`, `zone_id=1234`.

**Success 200**
```json
{
  "valid": true,
  "ign": "ProGamerKH",
  "user_id": "123456789",
  "zone_id": "1234",
  "region": "KH"
}
```

**Failure 422 — invalid player**
```json
{
  "error": {
    "code": "INVALID_PLAYER",
    "message": "Player ID or Zone ID not found"
  }
}
```

**Failure 503 — lookup API down**
```json
{
  "error": {
    "code": "LOOKUP_UNAVAILABLE",
    "message": "Unable to verify player right now. Please try again."
  }
}
```

**Backend notes**
- Calls `MlbbService::lookupPlayer()`.
- Cache result 5 minutes per `user_id+zone_id` to avoid hitting API repeatedly.
- Timeout 10s. On timeout → return 503.

---

### 2.2 List Packages

**Purpose:** Show available packages for a game.

```
GET /api/packages?game=mlbb
```

**Query params**
| Param | Required | Values |
|---|---|---|
| `game` | yes | `mlbb` (only in Phase 1) |

**Success 200**
```json
{
  "game": {
    "slug": "mlbb",
    "name": "Mobile Legends: Bang Bang",
    "region_notice": "Global / Cambodia"
  },
  "packages": [
    {
      "id": 1,
      "name": "56 Diamonds",
      "sku": "MLBB-DIA-56",
      "sell_price_usd": "0.99",
      "sell_price_khr": 4000,
      "badge_note": null,
      "delivery_time": "1-5 seconds"
    },
    {
      "id": 2,
      "name": "Weekly Diamond Pass",
      "sku": "MLBB-WDP",
      "sell_price_usd": "1.49",
      "sell_price_khr": 6000,
      "badge_note": "Max stack 10 weeks",
      "delivery_time": "1-5 seconds"
    },
    {
      "id": 3,
      "name": "Twilight Pass",
      "sku": "MLBB-TWLIGHT",
      "sell_price_usd": "9.99",
      "sell_price_khr": 40000,
      "badge_note": "1x per account",
      "delivery_time": "1-5 seconds"
    }
  ]
}
```

**Failure 404 — unknown game**
```json
{
  "error": {
    "code": "PACKAGE_NOT_FOUND",
    "message": "Game not found"
  }
}
```

**Backend notes**
- Only return `is_active = true`.
- Never return `cost_price`.
- `sell_price_khr` computed from USD × exchange rate (config).

---

### 2.3 Create Order + Generate KHQR

**Purpose:** Create order, generate Bakong dynamic KHQR, return QR to display.

```
POST /api/orders
```

**Request body**
```json
{
  "game": "mlbb",
  "package_id": 1,
  "player_id": "123456789",
  "zone_id": "1234"
}
```

**Validation**
- `game`: required, must equal `mlbb` in Phase 1
- `package_id`: required, integer, must exist + `is_active=true` + belong to game
- `player_id`: required, digits only, 6–15 chars
- `zone_id`: required, digits only, 2–5 chars

**Success 201**
```json
{
  "order_number": "TKH-20250101-0001",
  "status": "pending_payment",
  "game": "mlbb",
  "package_name": "56 Diamonds",
  "player_id": "123456789",
  "zone_id": "1234",
  "player_name": "ProGamerKH",
  "amount_usd": "0.99",
  "amount_khr": 4000,
  "payment": {
    "method": "bakong",
    "qr_string": "000201010212...",
    "qr_image_url": "https://api-bakong.../qr/TKH-20250101-0001.png",
    "expires_at": "2025-01-01T12:30:00Z",
    "reference": "TKH-20250101-0001"
  },
  "created_at": "2025-01-01T12:00:00Z"
}
```

**Failure 422 — invalid player** (must re-validate server-side!)
```json
{
  "error": {
    "code": "INVALID_PLAYER",
    "message": "Player ID or Zone ID not found"
  }
}
```

**Failure 404 — package not found / inactive**
```json
{
  "error": {
    "code": "PACKAGE_NOT_FOUND",
    "message": "Package is not available"
  }
}
```

**Backend notes**
- Re-run `MlbbService::lookupPlayer()` server-side before creating order — never trust client `player_name`.
- Generate `order_number` with format `TKH-YYYYMMDD-NNNN` (counter per day).
- `amount_khr` = `amount_usd × EXCHANGE_RATE` (config `BAKONG_EXCHANGE_RATE`).
- Call `BakongService::generateQr($order)` to get `qr_string`.
- Store order with `status = pending_payment`.
- KHQR expires in 30 minutes (default). Store `expires_at`.
- If player invalid → do NOT create order.

---

### 2.4 Poll Order Status

**Purpose:** Frontend polls every 2–3s to see when payment confirms + fulfillment completes.

```
GET /api/orders/{order_number}
```

**Path params**
- `order_number`: string, format `TKH-YYYYMMDD-NNNN`

**Success 200**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "pending_payment",
    "game": "mlbb",
    "package_name": "56 Diamonds",
    "player_id": "123456789",
    "zone_id": "1234",
    "player_name": "ProGamerKH",
    "amount_usd": "0.99",
    "amount_khr": 4000,
    "payment": {
      "method": "bakong",
      "qr_string": "000201010212...",
      "qr_image_url": "https://...",
      "expires_at": "2025-01-01T12:30:00Z"
    },
    "supplier_ref": null,
    "created_at": "2025-01-01T12:00:00Z",
    "paid_at": null,
    "completed_at": null
  }
}
```

**When order is completed:**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "completed",
    "supplier_ref": "SMLE-XYZ-123",
    "paid_at": "2025-01-01T12:01:30Z",
    "completed_at": "2025-01-01T12:01:33Z"
  }
}
```

**When order is manual_review:**
```json
{
  "data": {
    "order_number": "TKH-20250101-0001",
    "status": "manual_review",
    "paid_at": "2025-01-01T12:01:30Z",
    "note": "We are processing your order manually. Please wait."
  }
}
```

**Failure 404**
```json
{
  "error": {
    "code": "ORDER_NOT_FOUND",
    "message": "Order not found"
  }
}
```

**Backend notes**
- Guest access: no auth needed (order_number is the secret).
- Order number must be unguessable enough (counter-based is OK because it's only shown to buyer; rate limit prevents brute force).
- Poll interval recommendation for frontend: 2s, max 5 minutes, then stop.
- Never return `cost_price`, `supplier_sku`, or admin notes.

---

### 2.5 Bakong Webhook (internal)

**Purpose:** Bakong sends payment confirmation.

```
POST /webhook/bakong
```

**Request body (from Bakong — shape may vary by API version)**
```json
{
  "external_ref": "TKH-20250101-0001",
  "amount": 0.99,
  "currency": "USD",
  "transaction_hash": "abc123...",
  "md5_hash": "def456...",
  "timestamp": "2025-01-01T12:01:30Z",
  "raw": { }
}
```

**Backend must:**
1. Verify `md5_hash` against Bakong secret. If mismatch → **401** + log + Telegram alert.
2. Check idempotency: `transactions.external_ref` already processed? → return **200** (do not re-process).
3. Find order by `external_ref` (which equals `order_number`). If not found → **404** + alert.
4. In a transaction with `lockForUpdate`:
   - Verify order is still `pending_payment`. If not → return **200** (idempotent).
   - Update order → `status = paid`, `paid_at = now`.
   - Insert `transactions` row with `external_ref`, `md5_hash`, `raw_payload`, `status=verified`.
   - Dispatch `FulfillOrderJob` to queue.
5. Return **200** with `{ "ok": true }`.

**Response (always 200 on success or already-processed)**
```json
{ "ok": true }
```

**Response on bad signature**
```json
{
  "error": {
    "code": "WEBHOOK_INVALID_SIGNATURE",
    "message": "Invalid webhook signature"
  }
}
```
HTTP 401.

**Backend notes**
- Webhook route is in `routes/web.php` (no CSRF — use `withoutMiddleware(['csrf'])`).
- Timeout: respond < 3s. Do fulfillment in queue job, not in webhook.
- Log every webhook payload to `transactions.raw_payload`.
- If Bakong retries the webhook (it does), idempotency guard must prevent double fulfillment.

---

## 3. Admin Endpoints (Phase 1)

Auth: admin session required (`middleware(['auth', 'role:admin'])`).

### 3.1 List Orders
```
GET /admin/orders?status=completed&game=mlbb&from=2025-01-01&to=2025-01-31&page=1
```
Response: paginated order list (omit `raw_payload`, keep `cost_price` visible to admin).

### 3.2 View Order
```
GET /admin/orders/{id}
```
Returns full order + `transactions` + `cost_price` + profit.

### 3.3 Update Order Status (manual)
```
PATCH /admin/orders/{id}/status
```
Body:
```json
{ "status": "completed", "note": "Manual fulfillment via supplier portal" }
```
Allowed: `manual_review → completed | failed`.

### 3.4 Edit Package Pricing
```
PATCH /admin/packages/{id}
```
Body:
```json
{ "sell_price_usd": "1.29", "is_active": true, "badge_note": "New" }
```

### 3.5 Daily Profit Report
```
GET /admin/reports/daily?date=2025-01-01
```
Response:
```json
{
  "date": "2025-01-01",
  "currency": "USD",
  "orders_completed": 12,
  "revenue_usd": "23.88",
  "cost_usd": "16.70",
  "profit_usd": "7.18",
  "orders_manual_review": 1,
  "orders_failed": 0
}
```

---

## 4. Postman Collection Structure

Save all requests to `postman/collection.json` with folders:

```
TopUpKH Phase 1/
├── Public/
│   ├── MLBB Lookup (success)
│   ├── MLBB Lookup (invalid player)
│   ├── List Packages
│   ├── Create Order
│   ├── Poll Order
│   └── Poll Order (not found)
├── Webhook/
│   └── Bakong Confirm (valid signature)
├── Admin/
│   ├── List Orders
│   ├── Update Order Status
│   └── Daily Report
└── Env/
    └── local  (base_url = http://localhost/api)
```

Environment variables to define:
- `base_url`
- `order_number` (set by Create Order test)
- `admin_token` (from login)

---

## 5. Integration Contract Rules

- **Frontend MUST** use the exact request/response shapes above.
- **Backend MUST** return exact field names — no renaming.
- Any change to contract → update this file first, then code.
- Breaking changes → bump to `API-CONTRACT-v2.md` or mark `@deprecated` with 1-phase sunset.
- All timestamps are ISO 8601 UTC (`2025-01-01T12:00:00Z`).
- All amounts:
  - USD: string with 2 decimals (`"0.99"`)
  - KHR: integer (`4000`)
- `order_number` is the public identifier. Never expose internal `id` to guest frontend.
- **Never return:** `cost_price`, `supplier_sku`, `backup_sku`, `raw_payload`, `md5_hash`, internal admin notes.

---

## 6. Sequence Diagram (for reference)

```mermaid
sequenceDiagram
    participant F as Frontend
    participant B as Backend
    participant G as MLBB API
    participant Bak as Bakong
    participant Q as Queue
    participant S as Supplier

    F->>B: POST /api/mlbb/lookup {user_id, zone_id}
    B->>G: lookup
    G-->>B: ign
    B-->>F: {valid, ign}

    F->>B: GET /api/packages?game=mlbb
    B-->>F: packages[]

    F->>B: POST /api/orders {package_id, player_id, zone_id}
    B->>B: re-validate player
    B->>Bak: generate dynamic QR
    Bak-->>B: qr_string
    B-->>F: {order_number, qr_string, expires_at}

    Note over F: user scans QR & pays

    Bak->>B: POST /webhook/bakong (md5)
    B->>B: verify md5 + idempotency
    B->>B: order → paid
    B->>Q: dispatch FulfillOrderJob
    B-->>Bak: {ok: true}

    Q->>S: fulfill(order)
    S-->>Q: {success, supplier_ref}
    Q->>B: order → completed

    F->>B: GET /api/orders/{order_number} (poll)
    B-->>F: {status: completed}
    F-->>F: show success screen
```
```

---

## ✅ របៀបប្រើ (៣ ជំហាន)

1. **Copy** ខាងលើ → បញ្ចូលក្នុង ២ files៖
   - `docs/CONVENTIONS.md`
   - `docs/API-CONTRACT.md`
2. **បង្កើត `.env` ពិត** (copy ពី `.env.example` រួចបំពេញ keys) និង **`.gitignore`**។
3. **Push ទៅ GitHub** → បង្កើត branch `feature/phase1-mlbb` → ប្រាប់ Agent៖

```
Read in order:
1. docs/PRD.md
2. docs/PRD-Phase1-MLBB.md
3. docs/ARCHITECTURE.md
4. docs/CONVENTIONS.md
5. docs/API-CONTRACT.md

Task: Setup only (no features yet).
- Verify `cd docker && docker compose up -d` starts 6 containers cleanly
- Laravel skeleton + migrate base 5 tables (no pin_stocks)
- React + Vite skeleton with empty 3-step checkout page
- Seed MLBB game row (slug=mlbb, input_type=uid_zone) + admin user

Stop after this and report. I will test before next task.
```

---

## 📌 ចំណាំសំខាន់ៗ ៣ ចំណុច

| ចំណុច | ហេតុអ្វីសំខាន់ |
|---|---|
| **API-CONTRACT.md ត្រូវច្បាស់** | បើ frontend/backend មិនត្រូវគ្នា → Agent ធ្វើខុស → អ្នកជួសជុលយូរ |
| **CONVENTIONS.md ត្រូវអនុវត្ត** | បើ Agent មិនធ្វើតាម → code មិនស្អាត → ពិបាក maintain ពេល Phase 2 |
| **ប្រាប់ Agent ធ្វើមួយជំហានម្តងៗ** | កុំឱ្យវាធ្វើ Setup + Feature ក្នុងពេលតែមួយ → ងាយច្រឡំ |

---

**ឥឡូវអ្នកត្រៀមរួច 100% ហើយ។** បើចង់បាន `ROADMAP.md` (week-by-week) ឬ `.gitignore` ពេញលេញ → ប្រាប់ខ្ញុំ។ បើអ្នកចង់ ខ្ញុំអាចសរសេរ **prompt ដំបូង** សម្រាប់ Agent ឱ្យបានលម្អិតបន្ថែមទៀត។