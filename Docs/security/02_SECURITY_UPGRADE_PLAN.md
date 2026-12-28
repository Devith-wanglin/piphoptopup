# 02 — Security Upgrade Plan

ផែនការនេះដោះស្រាយ finding ក្នុង [01_SECURITY_AUDIT.md](01_SECURITY_AUDIT.md)។ **គ្មាន phase ណាចាប់ផ្តើមទេ បើគ្មានការអនុញ្ញាតជាលាយលក្ខណ៍អក្សរសម្រាប់ phase នោះ។**

**ស្ថានភាព 28 ធ្នូ 2026:** Phase 1 និង 2 ធ្វើបានតែមួយផ្នែក ក្នុង PR #30, #31 និង #35 ដែលជា draft ហើយ **មិនទាន់ merge**។ ផ្នែកតូចមួយនៃ Phase 3 (command ប្តូរ password) និង Phase 6 (guard) ក៏មានក្នុង PR #30 និង #35 ដែរ។ Phase 4 និង 5 មិនទាន់ចាប់ផ្តើម។ ន័យនៃសញ្ញា ✅ 🔍 🟡 ❌ ❓ និង finding M1–M3, L1–L6, D-1 ដល់ D-5 នៅ [01 ផ្នែក 14](01_SECURITY_AUDIT.md#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026)។

ទំហំការងារ: **S** = ឯកសារតិច, **M** = ច្រើនឯកសារ ឬ migration, **L** = ប៉ះ backend, frontend និង test ច្រើន។

## 1. គោលដៅ architecture

1. Admin ប្រើ Sanctum SPA session (cookie `HttpOnly`, `Secure`, `SameSite`) និង TOTP 2FA។
2. RBAC: `owner`, `manager`, `support` ដោយ Laravel Gates/Policies។
3. Order ក្លាយជា paid **តែ** ក្រោយ backend សួរ gateway។
4. Supplier order មួយ = job មួយក្នុងពេលតែមួយ = idempotency key មួយ។
5. គ្រប់សកម្មភាព admin និង refund មានកំណត់ត្រាក្នុង database។
6. MySQL និង Redis មិនបើកក្រៅ Docker network ទេ។

## 2. Roadmap

| Phase | គោលបំណង | Findings | ទំហំ | Migration | ហានិភ័យ payment/supplier |
|---|---|---|---|---|---|
| **1** | បិទចន្លោះ local environment | H-01, H-02, L-08 | S | ទេ | ទាប: ត្រូវ restart container |
| **2** | Payment និង fulfillment integrity | M-01, M-02, M-03, I-02, I-03 | S–M | ទេ | **មធ្យម**: ប៉ះ flow លុយ |
| **3** | Admin authentication | H-03, L-01, L-02 | L | បាទ | ទាប |
| **4** | Audit log, refund, RBAC, SKU snapshot | M-04, M-05, L-04, L-05, L-06, L-07 | L | បាទ | មធ្យម: ប៉ះ state របស់ order |
| **5** | Production infrastructure | M-06, M-07, M-08, L-09 | M | ទេ (MySQL upgrade) | មធ្យម: data upgrade |
| **6** | DevSecOps | L-03, I-04, I-05, I-06 | S | ទេ | ទាប |

លំដាប់ណែនាំ: **1 → 2 → 3 → 4 → 5 → 6**។ Phase 6 អាចធ្វើមុនបាន ព្រោះឯករាជ្យ។ Phase 1–5 ត្រូវចប់មុន launch។

---

## 3. Phase 1 — Local environment

**ការងារ**

| ការងារ | ស្ថានភាព |
|---|---|
| ម្ចាស់ប្តូរ password admin #1 | ធ្វើរួច |
| `docker/docker-compose.yml`: bind `127.0.0.1:` សម្រាប់ 80, 3306, 6379។ Port 5173 នៅបើកដោយចេតនា (Q2) | ✅ PR #30 |
| `AdminUserSeeder`: មិនប៉ះ admin ដែលមានស្រាប់; ទាមទារ `ADMIN_INITIAL_PASSWORD` ពេលមាន live driver | ✅ PR #30 |
| M3 (គ្រប់ setting ពិត) និង L2 (ប្រវែង password) | ✅ PR #30 (`e921486`) |
| Mode mock តាមលំនាំដើម; mode live ត្រូវជ្រើសរើសច្បាស់; port ទាំងអស់រួម 5173 bind `127.0.0.1` (Q10, Q14) | ✅ PR #35 (`09a3446`) |
| Redis `requirepass` (mode live) | ❌ អនុម័ត មិនទាន់ធ្វើ |
| MySQL user ដាច់ពី root | 🟡 Mode mock: PR #35។ Mode live: អនុម័ត មិនទាន់ធ្វើ |
| Log local: `daily` | ❌ អនុម័ត មិនទាន់ធ្វើ |

ដូច្នេះ H-02 ដោះស្រាយបានតែមួយផ្នែក ហើយ Phase 1 **មិនទាន់ចប់**។

**ឯកសារ:** `docker/docker-compose.yml`, `backend/database/seeders/AdminUserSeeder.php`, `backend/.env.example`, test នៃ seeder។
`backend/.env` ម្ចាស់កែដោយខ្លួនឯង។

**Compatibility:** ទូរស័ព្ទក្នុង Wi-Fi បើក dev site បានតែតាម port 5173 (Vite) ដែលម្ចាស់សម្រេចឱ្យនៅបើក (Q2)។ Vite បញ្ជូន `/api` បន្ត ដូច្នេះទំព័រ admin login ក៏ទៅដល់តាម port នេះដែរ។ MySQL volume ដែលមានស្រាប់ មិនបង្កើត user ថ្មីដោយស្វ័យប្រវត្តិ ត្រូវបង្កើតដោយដៃ។

ចំណុចខាងលើពិតសម្រាប់ PR #30។ ក្រោយ merge PR #35, port 5173 ក៏ bind `127.0.0.1` ដែរ ដូច្នេះទូរស័ព្ទបើក dev site លែងបាន (Q14)។

**Rollback:** revert compose និងត្រឡប់ `.env` ចាស់។ កុំលុប volume។

**Acceptance:** `docker ps` បង្ហាញ `127.0.0.1` សម្រាប់ 80, 3306 និង 6379 ហើយមានតែ 5173 បើកទៅ network (ដោយចេតនា Q2; ក្រោយ PR #35 គ្មាន port ណាបើកទេ); Redis គ្មាន password → `NOAUTH`; test AUTH-08, AUTH-09, INF-01 ដល់ INF-03 ជាប់។

## 4. Phase 2 — Payment និង fulfillment

**ការងារ**

| ការងារ | ស្ថានភាព |
|---|---|
| លុប `POST /webhook/bakong` (Q3 អនុម័ត 28 ធ្នូ 2026) | ✅ PR #31 |
| លុប `GET /api/orders/{orderNumber}` (Q4 អនុម័ត 28 ធ្នូ 2026) | ✅ PR #31 |
| Limblox: ប្រើ key ដែលបានរក្សាទុក ក្រោយ `claim()` | 🔍 PR #31 |
| `FulfillOrderJob`: `WithoutOverlapping` តាម order ID | 🔍 PR #31 |
| M1 (claim របស់គ្រប់ supplier) និង L1 (webhook ពេលសួរលើកចុងក្រោយ) | 🔍 PR #31 (`1a8bb17`) |
| D-1 (gift card យឺតរបស់ Topix) និង D-2 (race បញ្ច្រាស) | 🔍 PR #31 (`1a8bb17`) |
| Topix webhook: filter `fulfillment_supplier` (WH-08) | 🔍 PR #31 (`1a8bb17`) |
| AnajakPay client: `withoutRedirecting()` (I-03) | ❌ |
| D-3 (alert ពេល supplier ទទួល order ដែល admin បានបញ្ចប់) | ❌ |
| D-4 (`408`, `409`, `425` របស់ The Nexus និង FazerCards) | ❌ ❓ ត្រូវការចម្លើយពី supplier |

ការងារបន្ទាប់ ជា PR ដាច់ ហើយ **មិនទាន់ធ្វើ**: M2 និង D-5 (alert សម្រាប់ order ជាប់) រួច L4 (SKU snapshot មាន migration)។

**មុន merge PR #31:** មនុស្សផ្សេង review `claim()`, `releaseClaim()` និង `saveOutcome()` — ❌ មិនទាន់ធ្វើ។ Test រួមជាមួយ PR #30 និង #35 — ✅ ចប់ក្នុង local (tree `40e39139b04787a8b130c8c80412b1023e8c35a8`, [01 ផ្នែក 14.5](01_SECURITY_AUDIT.md#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026))។ GitHub CI លើ code រួម — ❌ មិនទាន់ run។

**ឯកសារ:** `backend/routes/{api,web}.php`, `LimbloxSupplierDriver.php`, `FulfillOrderJob.php`, `TopixOrderService.php`, `AnajakPayDriver.php`, `BakongService.php`, `BakongWebhook*`, `Api/OrderController.php`, `OrderService.php`, tests, `Docs/API-CONTRACT.md`, `postman/collection.json`។

**Compatibility:** Frontend មិនប្រើ endpoint ទាំងពីរទេ។ ពិនិត្យ nginx log ថាគ្មាន client ខាងក្រៅប្រើ។

**ចំណុចត្រូវប្រយ័ត្ន**
- `WithoutOverlapping` លើ `FulfillOrderJob`: ការ release គិតជា attempt ហើយ `WAITING_TIMES` អាស្រ័យលើ `attempts()`។ Lock ត្រូវមានអាយុលើសពី job timeout 60 វិ។
- Order `processing` ពេល deploy ត្រូវរក្សា `fulfillment_request_ref` ដដែល។
- តម្រង supplier របស់ Topix មិនត្រូវបំបាត់ករណី `fulfillment_supplier` ត្រូវបានកំណត់មុនចម្លើយមកដល់។

**Rollback:** revert PR។ គ្មាន migration។ ក្រោយ deploy ឬ rollback ត្រូវ run `php artisan queue:restart` ព្រោះ worker អាន code តែពេលចាប់ផ្តើម។

**Acceptance:** PAY-05, PAY-06, IDOR-01, FUL-01, FUL-02, WH-* ជាប់ និង test ចាស់ទាំងអស់ green។ គ្មាន order ពិត។

## 5. Phase 3 — Admin authentication

**ការងារ**
- `statefulApi()`, `SANCTUM_STATEFUL_DOMAINS`, `config/cors.php` allowlist។
- Login ប្រើ `web` guard និង `session()->regenerate()`; logout ប្រើ `invalidate()`។
- Axios: `withCredentials`, `withXSRFToken`; លុប token ពី `localStorage`។
- TOTP 2FA និង recovery codes (encrypted / hashed)។
- Limiter: email+IP, email, IP។ Login log និង Telegram alert។
- ប្តូរ password; revoke sessions ផ្សេង។

**Technology:** Sanctum (មានស្រាប់)។ 2FA: Laravel Fortify ឬ library TOTP តូចមួយ — ត្រូវការអនុញ្ញាតឱ្យ install package។

**Migration strategy (គ្មាន downtime យូរ)**
1. បន្ថែម columns 2FA (nullable)។
2. Deploy backend ដែលទទួល cookie **និង** Bearer ជាបណ្តោះអាសន្ន។
3. Deploy frontend ថ្មី។
4. ឱ្យ admin ទាំងអស់ចុះឈ្មោះ 2FA។
5. បិទ Bearer login ហើយ revoke token ចាស់ (អាយុអតិបរមា 12 ម៉ោង)។

**Rollback:** ត្រឡប់ backend/frontend ចាស់ក្នុងជំហាន 2–4។ Column ថ្មីអាចទុកបាន។ រក្សា console command សម្រាប់ reset 2FA ពេលបាត់ទូរស័ព្ទ។

**Acceptance:** គ្មាន token ក្នុង browser storage; CSRF ខ្វះ → 419; session ID ប្តូរក្រោយ login; admin គ្មាន 2FA ចូល route ហិរញ្ញវត្ថុមិនបាន។

## 6. Phase 4 — Audit, refund, RBAC

**ការងារ**
- `admin_audit_logs` append-only សម្រាប់ login, package, PIN, order, refund។
- `refunds`: `order_id`, amount, currency, status, reference, admin, note។ មិនផ្ញើប្រាក់ស្វ័យប្រវត្តិ។
- Role `owner/manager/support` និង Gates; admin បច្ចុប្បន្ន → `owner`។
- `orders.sku_snapshot` (nullable; order ចាស់ fallback ទៅ package)។
- ព្រមានពេលតម្លៃលក់ទាបជាងតម្លៃដើម។
- រយៈពេលបង្ហាញ PIN។

**Compatibility:** Migration បន្ថែមប៉ុណ្ណោះ (additive)។ Role enum ត្រូវពង្រីកមុន map។ មិនកែ migration ចាស់។

**Rollback:** code ចាស់ដំណើរការជាមួយ column ថ្មីបាន។ ប្តូរ role ត្រឡប់ដោយ map `owner → admin`។

**Acceptance:** AUTHZ-*, ADM-*, PAY-08, PAY-09, FUL-05 ជាប់។

## 7. Phase 5 — Production infrastructure

**ការងារ**
- បំបែក env app និង MySQL root។
- nginx `limit_req` / `limit_conn`; FPM pool ដាច់សម្រាប់ webhook/admin។
- Update nginx, Node, MySQL 8.4 LTS; pin digest។
- `no-new-privileges`, `cap_drop`, network `edge` និង `data` ដាច់ពីគ្នា។
- Backup encrypted ក្រៅ server; សាក restore; `APP_KEY` រក្សាទុកដាច់។
- WAF/CDN និង real IP allowlist។

**ការប្រុងប្រយ័ត្ន:** MySQL data directory **មិនអាច downgrade** ពី 8.4 ទៅ 8.0 ទេ។ Rollback គឺ restore ពី backup។ សាកលើ database ចម្លងមុន។ `limit_req` មិនត្រូវទប់ webhook ហើយអតិថិជនច្រើនអាច share IP តែមួយ។

**ទំនាក់ទំនង:** PR #12 (ops scripts) នៅបើក ហើយមាន deploy/backup/restore។ គួរ review វាមុន phase នេះ។

**Acceptance:** INF-04 ដល់ INF-07, RATE-03, RATE-04 ជាប់លើ staging។

## 8. Phase 6 — DevSecOps

- CI: `composer audit --locked`, `npm audit`, secret scan, image scan។
- Dependabot: `docker` និង `github-actions`។
- Update `league/commonmark` ≥ 2.11.1 និង `nesbot/carbon` ≥ 3.17.0។
- `guard.yml`: បន្ថែម key `sk_` និង `whsec_` របស់ Limblox — ✅ PR #35។ (ផែនការដើមសរសេរ `lmbx_live_` ដែលមិនមែនទម្រង់ពិត។) Scan git history: ❌។

**Rollback:** revert lockfile។ **Acceptance:** DEP-* ជាប់។

## 9. ច្បាប់រួមសម្រាប់គ្រប់ phase

- Branch និង draft PR ដាច់; ម្ចាស់ merge ដោយខ្លួនឯង។
- Test ប្រើ `Http::fake()` ប៉ុណ្ណោះ។
- មុន merge: backend test, frontend test, lint, build, Pint ត្រូវ green។
- Phase ដែលមាន migration: backup មុន។
- Secret ថ្មី: បន្ថែមតែឈ្មោះក្នុង `.env.example`។
