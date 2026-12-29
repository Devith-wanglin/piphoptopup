# 03 — Security Test Plan

ផែនការ test សម្រាប់ phase ដែលបានអនុញ្ញាត។ ធ្វើបច្ចុប្បន្នភាព 28 ធ្នូ 2026៖ ជួរដែលសរសេរ PR #30 (`e921486`), PR #31 (`1a8bb17`) ឬ PR #35 (`09a3446`) មាន test ដែល pass ហើយ **តែមិនទាន់ merge ចូល `main`**។ ចំនួន test នៅ [01 ផ្នែក 14.5](01_SECURITY_AUDIT.md#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026)។

**ច្បាប់សុវត្ថិភាព**
- Run លើ test database និងប្រើ `Http::fake()`។ គ្មាន payment ឬ supplier order ពិត។
- `Queue::fake()` និង fake Telegram។
- Load test លើ local/staging របស់ខ្លួនប៉ុណ្ណោះ ដោយ upstream ក្លែង។
- កុំប្រើ `.env` ដែលមាន live key។

**ស្ថានភាព:** ✅ មាន test ស្រាប់ (តាមឈ្មោះ test) · 🟡 មានមួយផ្នែក · ❌ ត្រូវសរសេរ

សញ្ញា ✅ និយាយតែអំពី test។ Test នៃ PR #31 pass តែ code របស់វា **មិនទាន់មាន review ឯករាជ្យ** ទេ។

## 1. Authentication

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| AUTH-01 | Password ខុសច្រើនដងលើ email តែមួយ ពី IP ខុសគ្នា | 429 តាមគណនី | H-03 | ❌ |
| AUTH-02 | Email មិនមាន និង password ខុស | ចម្លើយដូចគ្នា | — | ✅ |
| AUTH-03 | Password ត្រូវ ប៉ុន្តែគ្មាន 2FA code | មិនបាន session ពេញ | H-03 | ❌ |
| AUTH-04 | ប្រើ TOTP code ដដែលពីរដង | លើកទី 2 បដិសេធ | H-03 | ❌ |
| AUTH-05 | ប្រើ recovery code ពីរដង | លើកទី 2 បដិសេធ | H-03 | ❌ |
| AUTH-06 | Login ជោគជ័យ/បរាជ័យ | មាន log គ្មាន password | H-03 | ❌ |
| AUTH-07 | ប្តូរ password | Session ផ្សេងត្រូវបានបិទ | H-03 | 🟡 តែតាម command `admin:password` (PR #30) |
| AUTH-08 | Seed ពេល admin មានស្រាប់ | Password មិនប្តូរ | H-01 | ✅ PR #30 |
| AUTH-09 | Seed ជាមួយ live driver គ្មាន `ADMIN_INITIAL_PASSWORD` | បរាជ័យច្បាស់លាស់ | H-01 | ✅ PR #30 រួមទាំង setting ពិតទាំងអស់ (M3) |
| AUTH-10 | Session ID មុន និងក្រោយ login; cookie flags | ID ប្តូរ; HttpOnly, Secure, SameSite | L-01 | ❌ |
| AUTH-11 | Token ផុត 12 ម៉ោង; logout | 401 | — | ✅ |
| AUTH-12 | Password ខ្មែរ 4, 11, 12 តួអក្សរ; លើស 72 byte | បដិសេធ, បដិសេធ, ទទួល; បដិសេធ | L2 | ✅ PR #30 |

## 2. Authorization និង IDOR

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| AUTHZ-01 | គ្រប់ admin route គ្មាន token | 401 | — | ✅ |
| AUTHZ-02 | Token របស់ `customer` | 403 | — | ✅ |
| AUTHZ-03 | `support` កែតម្លៃ, បន្ថែម PIN, សម្រេច refund | 403 | L-05 | ❌ |
| AUTHZ-04 | ផ្ញើ `role` ឬ `wallet_balance` បន្ថែម | មិនត្រូវបានរក្សាទុក | L-06 | ❌ |
| IDOR-01 | `GET /api/orders/{orderNumber}` | 404 ក្រោយលុប route | M-02 | ✅ PR #31 |
| IDOR-02 | ទាយលេខ order តាមលំដាប់ | គ្មានទិន្នន័យអតិថិជន | M-02 | ✅ PR #31 |
| IDOR-03 | Token របស់ order A ជាមួយលេខ order B លើ `/pin` | 404 | — | 🟡 |
| IDOR-04 | មើល PIN ក្រោយផុតរយៈពេល | មិនបង្ហាញ code | L-07 | ❌ |

## 3. Injection និង XSS

| ID | Test | លទ្ធផលរំពឹង | ស្ថានភាព |
|---|---|---|---|
| SQL-01 | តួអក្សរពិសេសក្នុង `game`, `order_number`, `status`, `from`, `to` | 400 ឬបញ្ជីទទេ គ្មាន 500 | ❌ |
| SQL-02 | តួអក្សរពិសេសក្នុង `{publicToken}` និង `{id}` | 404 | 🟡 |
| XSS-01 | ឈ្មោះ player មាន HTML ក្នុង checkout និង admin | បង្ហាញជាអក្សរ | ❌ |
| XSS-02 | ឈ្មោះ player មាន HTML ក្នុង Telegram | Escaped | 🟡 |
| XSS-03 | ពិនិត្យ browser storage ក្រោយ admin login | គ្មាន credential | ❌ |
| XSS-04 | CSP លើ production build | Inline script ត្រូវបានទប់ | ❌ |

## 4. CSRF និង CORS (ក្រោយ Phase 3)

| ID | Test | លទ្ធផលរំពឹង | ស្ថានភាព |
|---|---|---|---|
| CSRF-01 | `PATCH` admin មាន cookie គ្មាន XSRF token | 419 | ❌ |
| CSRF-02 | Webhook គ្មាន CSRF token មាន signature ត្រូវ | ដំណើរការ | ✅ |
| CSRF-03 | Origin មិនស្គាល់ | គ្មាន CORS allow header | ❌ |

## 5. Payment manipulation

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| PAY-01 | ផ្ញើ `amount`, `price`, `status`, `currency` ក្នុង `POST /orders` | មិនត្រូវបានប្រើ | — | 🟡 |
| PAY-02 | Gateway រាយការណ៍ចំនួនខុស | `manual_review` គ្មាន delivery | — | ✅ |
| PAY-03 | បង់យឺត / បង់ស្ទួន | Review ឬ flag; delivery មិនស្ទួន | — | ✅ |
| PAY-04 | QR ចូលគណនីផ្សេង ឬ QR ស្ទួន | គ្មាន order | — | 🟡 |
| PAY-05 | `POST /webhook/bakong` | 404 ឬត្រូវសួរ gateway មុន paid | M-01 | 🟡 លុប route (PR #31) គ្មាន test ផ្ទាល់ |
| PAY-06 | Bakong webhook លើ order AnajakPay | Order មិនប្តូរ | M-01 | 🟡 លុប route (PR #31) គ្មាន test ផ្ទាល់ |
| PAY-07 | Mock driver ក្នុង production | 503 | — | ✅ |
| PAY-08 | Order paid → supplier fail | បង្កើត refund `due` | M-04 | ❌ |
| PAY-09 | កត់ refund ពីរដង | លើកទី 2 បដិសេធ | M-04 | ❌ |

## 6. Webhook

| ID | Test | លទ្ធផលរំពឹង | ស្ថានភាព |
|---|---|---|---|
| WH-01 | គ្មាន/ខុស signature (AnajakPay, Topix, Limblox) | 401 គ្មានការប្តូរ | ✅ |
| WH-02 | Secret ទទេ | 401 | ✅ |
| WH-03 | Timestamp លើស 5 នាទី (Topix, Limblox) | 401 | ✅ |
| WH-04 | Replay ក្នុង 5 នាទី | គ្មាន delivery ឬ transaction ទី 2 | ✅ |
| WH-05 | Bakong: ប្តូរ `transaction_hash` ជាមួយ signature ចាស់ | បដិសេធ ឬ route មិនមាន | 🟡 លុប route (PR #31) គ្មាន test ផ្ទាល់ |
| WH-06 | Body ត្រូវបានកែក្រោយ sign | 401 | ✅ |
| WH-07 | Webhook ជោគជ័យសម្រាប់ order មិនទាន់បង់ | មិន complete | 🟡 |
| WH-08 | Topix webhook ជាមួយ reference របស់ Limblox | មិនប្តូរ order | ✅ PR #31 |

## 7. Duplicate fulfillment

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| FUL-01 | Object `Order` ចាស់ 2 submit ទៅ Limblox ក្រោយ claim ដោយ object មួយ | សំណើទាំង 2 ប្រើ key **ដូចគ្នា** | M-03 | ✅ PR #31 |
| FUL-02 | `FulfillOrderJob` 2 លើ order តែមួយ | Supplier POST មួយ | M-03 | ✅ PR #31 |
| FUL-03 | Timeout រួច retry | Key និង body ដដែល | — | ✅ |
| FUL-04 | Webhook និង polling ដំណាលគ្នា | Complete ម្តង, PIN មួយ | — | 🟡 |
| FUL-05 | Admin កែ SKU ក្រោយបង់ប្រាក់ | ប្រើ SKU ពេលបញ្ជាទិញ | L-04 | ❌ |
| FUL-06 | Worker យឺតលើ order ដែលបានបញ្ចប់ (គ្រប់ supplier) | គ្មាន supplier POST | M1 | ✅ PR #31 |
| FUL-07 | ការបដិសេធមកក្រោយ `fulfillment_ref` ត្រូវបានរក្សាទុក | Claim នៅដដែល | M1 | ✅ PR #31 |
| FUL-08 | Webhook Limblox ពេល job សួរលើកចុងក្រោយ | `completed`; purchase POST តែមួយ | L1 | ✅ PR #31 |
| FUL-09 | Order `paid` ចាស់គ្មាន job | Alert មួយ គ្មាន supplier POST | M2 | ❌ |
| FUL-10 | Supplier ទទួល order ក្រោយការបដិសេធរបស់ worker ផ្សេង | Supplier និង `fulfillment_ref` នៅជាមួយគ្នា; alert បើ order បានបញ្ចប់ | M1 | ✅ PR #31 |
| FUL-11 | ចម្លើយមិនច្បាស់របស់ worker ទី 2 មកមុនការបដិសេធរបស់ worker ទី 1 | Claim នៅដដែល; `delivery_unclear` | D-2 | ✅ PR #31 |
| FUL-12 | Topix រាយការណ៍ gift card ក្រោយបដិសេធ រួមទាំងពេល `TOPIX_PREFIX` ប្តូរ | Code មួយ; reference ដដែល; alert មួយ | D-1 | ✅ PR #31 (Topix ក្លែង) |
| FUL-13 | Admin បញ្ចប់ order ពេលសំណើទី 1 បើក រួច supplier ទទួល | Alert មួយ | D-3 | ❌ |
| FUL-14 | `408`, `409`, `425` លើសំណើទី 1 ទៅ The Nexus និង FazerCards | `delivery_unclear` | D-4 | ❌ រង់ចាំចម្លើយពី supplier |
| FUL-15 | Worker ស្លាប់ក្រោយ `manual_review` មុនផ្ញើ alert | Alert នៅតែផ្ញើ | D-5 | ❌ |

FUL-04 គួរ run លើ MySQL ពិត ព្រោះ row lock របស់ SQLite ខុសគ្នា។ សម្រាប់ `1a8bb17` ការសាកដោយដៃលើ MySQL 8 បោះចោល៖ 10 ឯកសារ test (345 pass) និង race ដោយ process ពិត (ទិសបញ្ច្រាស 4 × 25 ជុំ, ចៃដន្យ 185 ជុំ, 0 កំហុស)។ CI មិនទាន់មាន race test លើ MySQL ទេ។

**Test រួមនៃ PR #30, #35 និង #31: ✅ ចប់ក្នុង local (28 ធ្នូ 2026)** លើ tree `40e39139b04787a8b130c8c80412b1023e8c35a8`៖ backend 1129 pass (ពីរដង រួមទាំងក្នុង container mock), MySQL 8.0.46 345 pass, frontend 203 pass, 0 fail។ Race នៃ FUL-11 (D-2) pass។ FUL-12 (D-1) មានតែ automated test គ្មាន race ដោយ process ពិតដាច់ដោយឡែក។

**មិនទាន់ run:** GitHub CI លើ tree រួមនេះ។

## 8. Rate limiting និង availability

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| RATE-01 | លើស limit របស់ endpoint នីមួយៗ | 429 | — | ✅ |
| RATE-02 | ក្លែង `X-Forwarded-For` | IP មិនប្តូរ | — | ❌ |
| RATE-03 | Lookup ដំណាលគ្នា ពេល upstream ក្លែងយឺត 10 វិ (staging) | Webhook និង `/healthz` នៅឆ្លើយ | M-07 | ❌ |
| RATE-04 | លើស limit nginx | 429 មុនដល់ PHP | M-07 | ❌ |

## 9. Admin security

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| ADM-01 | ប្តូរ order ពី `failed`/`completed` | បដិសេធ | — | ✅ |
| ADM-02 | បញ្ជី PIN | បង្ហាញតែ 4 តួចុងក្រោយ | — | ✅ |
| ADM-03 | កែតម្លៃ ឬ SKU | Audit row: admin, before, after, IP | M-05 | ❌ |
| ADM-04 | កែ ឬលុប audit row តាម app | មិនអាចធ្វើបាន | M-05 | ❌ |

## 10. Docker និង infrastructure

| ID | Test | លទ្ធផលរំពឹង | Finding |
|---|---|---|---|
| INF-01 | `docker ps` លើ dev | 80, 3306, 6379 bind `127.0.0.1`; មានតែ 5173 បើក ដោយចេតនា (Q2)។ ធ្វើក្នុង PR #30 | H-02 |
| INF-02 | `redis-cli ping` គ្មាន password | `NOAUTH` (**មិនទាន់ធ្វើ**) | H-02 |
| INF-03 | `select current_user()` ពី app | មិនមែន `root` (**មិនទាន់ធ្វើ**) | H-02 |
| INF-04 | `docker inspect` production | គ្មាន privileged; `no-new-privileges` | L-09 |
| INF-05 | ឈ្មោះ env ក្នុង php container (បង្ហាញតែឈ្មោះ) | គ្មាន `DB_ROOT_PASSWORD`, `ADMIN_INITIAL_PASSWORD` | M-06 |
| INF-06 | Version របស់ image | នៅក្នុងការគាំទ្រ | M-08 |
| INF-07 | nginx container ភ្ជាប់ទៅ mysql/redis | មិនបាន | L-09 |
| INF-08 | ស្វែងរក secret ក្នុង log (បង្ហាញតែចំនួន) | 0 | L-08 |
| INF-09 | Restore backup ទៅ database សាកល្បង | ចំនួន order ត្រូវគ្នា; decrypt បាន | — |
| INF-10 | ពិនិត្យ port ពីម៉ាស៊ីនផ្សេងដែលខ្លួនជាម្ចាស់ | បិទ លើកលែងតែ 5173 (Q2) | H-02 |

**Mode mock (PR #35, ✅ សាករួច)។** ENV-01 និង ENV-05 run ក្នុង CI។ ENV-02 ដល់ ENV-04 សាកដោយដៃក្នុង container ដាច់ ហើយ pass ម្តងទៀតលើ tree រួមរបស់ R2។

| ID | Test | លទ្ធផលរំពឹង |
|---|---|---|
| ENV-01 | Driver ពិត, mode ខុស ឬ mode ទទេ ក្រៅ production | App មិនចាប់ផ្តើម |
| ENV-02 | `backend/.env` មាន driver ពិត និង `SERVICE_MODE=live` រួចបើក compose ធម្មតា | `php`, `queue`, `scheduler` នៅ mock និងមិនឃើញ key |
| ENV-03 | ភ្ជាប់ internet ពី `php`, `queue`, `scheduler`, `node`, `nginx` ក៏ក្រោយ restart | ភ្ជាប់មិនបាន |
| ENV-04 | Order MLBB, gift card USD និង gift card Robux | MLBB និង USD `completed` ដោយ `mock`; gift card Robux 503 គ្មាន order |
| ENV-05 | Compose ធម្មតាមាន driver ពិត, internet ឬ port បើក | `guard` fail |

INF-01 និង INF-10 ពិពណ៌នា PR #30។ ក្រោយ PR #35, port 5173 ក៏ bind `127.0.0.1` ដែរ (Q14)។

## 11. Dependency

| ID | Test | លទ្ធផលរំពឹង | Finding |
|---|---|---|---|
| DEP-01 | `composer audit --locked` ក្នុង CI | 0 (ឥឡូវ 3) | L-03 |
| DEP-02 | `npm audit --package-lock-only` ក្នុង CI | 0 (ឥឡូវ 0) | L-03 |
| DEP-03 | Image scan (Trivy ឬស្មើ) | គ្មាន Critical/High ដែលមាន fix | M-08 |
| DEP-04 | Secret scan លើ git history | 0 (**មិនទាន់ធ្វើ**; PR #35 scan តែឯកសារបច្ចុប្បន្ន រួម key របស់ Limblox) | I-05 |
