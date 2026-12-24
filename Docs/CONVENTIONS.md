# ១ File សម្រាប់ Agent — Copy-Paste បានភ្លាម

---

## 📄 File ១ — `docs/CONVENTIONS.md`

```markdown
# CONVENTIONS.md — Coding Rules & Conventions

> Every developer and AI agent MUST follow these rules.
> When in doubt, prefer consistency over cleverness.

---

## 1. Language

- **Code, comments, identifiers, commits, branches:** English ONLY.
- **UI text:** simple Khmer, only in `frontend/src/locales/`. `Docs/UI-TEXT.md` says which words to use. Technical field names in the admin panel stay English.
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
  'user_id' => ['required', 'string', 'digits_between:6,15'],
  'zone_id' => ['required', 'string', 'digits_between:2,5'],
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
  - Exception: outside `local` and `testing`, `AdminUserSeeder` only creates the first admin, with `ADMIN_INITIAL_PASSWORD`. It never changes an existing one.

---

## 4. React (Frontend) Conventions

### Structure
```
src/
├── pages/        ← route-level components
├── components/   ← reusable UI
│   └── ui/       ← shadcn/ui components
├── lib/          ← cn() for the shadcn/ui components, spring animation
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
- shadcn/ui components in `src/components/ui/` keep the file names and code style of their registry, so one file can have several components. Change their look in their variants. On the page, use `className` for layout only.
- Import them with the alias `@/`, which stands for `src/`: `import { Button } from '@/components/ui/button';`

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

- `API-CONTRACT.md` is the source of truth for paths, authentication, statuses and error codes.
- All API routes under `/api/*`, the admin API under `/api/admin/*`. Only the payment webhook is outside (`/webhook/bakong`).
- **Admin API: Sanctum Bearer tokens, no sessions.** The token comes from `POST /api/admin/login`. Every other admin route uses `middleware(['auth:sanctum', 'role:admin'])`.
- `/admin/*` without `/api` are pages of the React app. Laravel never handles them.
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
  | 503 | An external service is not available |
- Rate limit: `throttle:60,1` on all public routes. The webhook and the admin API have their own limits (see `API-CONTRACT.md` Section 1).
- Never leak stack traces in production (`APP_DEBUG=false`).

---

## 6. Security Rules

- All secrets in `.env` only. Never in code, never in frontend.
- Never log secrets or PIN codes.
- Encrypt sensitive columns with the `encrypted` cast (e.g., `pin_codes.code`).
- Verify webhook signatures before any DB write.
- Use `DB::transaction()` + `lockForUpdate()` for any state change that could race.
- Idempotency guard on every webhook handler. Payments always go through `PaymentConfirmationService`: it recognizes a repeated message, and it records a second payment of the same order instead of dropping it.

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
| Queue jobs | `FulfillOrderJob`, `NotifyAdminJob` |
| Payment polling command | `payments:poll-pending` |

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

## API contract

The early copy of the API contract that was here is removed, because it was out of date. Use [`API-CONTRACT.md`](API-CONTRACT.md) only.

---

## 📌 ចំណាំសំខាន់ៗ ៣ ចំណុច

| ចំណុច | ហេតុអ្វីសំខាន់ |
|---|---|
| **API-CONTRACT.md ត្រូវច្បាស់** | បើ frontend/backend មិនត្រូវគ្នា → Agent ធ្វើខុស → អ្នកជួសជុលយូរ |
| **CONVENTIONS.md ត្រូវអនុវត្ត** | បើ Agent មិនធ្វើតាម → code មិនស្អាត → ពិបាក maintain ពេល Phase 2 |
| **ប្រាប់ Agent ធ្វើមួយជំហានម្តងៗ** | កុំឱ្យវាធ្វើ Setup + Feature ក្នុងពេលតែមួយ → ងាយច្រឡំ |

---

**ឥឡូវអ្នកត្រៀមរួច 100% ហើយ។** បើចង់បាន `ROADMAP.md` (week-by-week) ឬ `.gitignore` ពេញលេញ → ប្រាប់ខ្ញុំ។ បើអ្នកចង់ ខ្ញុំអាចសរសេរ **prompt ដំបូង** សម្រាប់ Agent ឱ្យបានលម្អិតបន្ថែមទៀត។