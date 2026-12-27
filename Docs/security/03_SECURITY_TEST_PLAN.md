# 03 — Security Test Plan

Test ទាំងនេះ **មិនទាន់ត្រូវបាន run** ទេ។ វាសម្រាប់ phase ដែលបានអនុញ្ញាត។

**ច្បាប់សុវត្ថិភាព**
- Run លើ test database និងប្រើ `Http::fake()`។ គ្មាន payment ឬ supplier order ពិត។
- `Queue::fake()` និង fake Telegram។
- Load test លើ local/staging របស់ខ្លួនប៉ុណ្ណោះ ដោយ upstream ក្លែង។
- កុំប្រើ `.env` ដែលមាន live key។

**ស្ថានភាព:** ✅ មាន test ស្រាប់ (តាមឈ្មោះ test) · 🟡 មានមួយផ្នែក · ❌ ត្រូវសរសេរ

## 1. Authentication

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| AUTH-01 | Password ខុសច្រើនដងលើ email តែមួយ ពី IP ខុសគ្នា | 429 តាមគណនី | H-03 | ❌ |
| AUTH-02 | Email មិនមាន និង password ខុស | ចម្លើយដូចគ្នា | — | ✅ |
| AUTH-03 | Password ត្រូវ ប៉ុន្តែគ្មាន 2FA code | មិនបាន session ពេញ | H-03 | ❌ |
| AUTH-04 | ប្រើ TOTP code ដដែលពីរដង | លើកទី 2 បដិសេធ | H-03 | ❌ |
| AUTH-05 | ប្រើ recovery code ពីរដង | លើកទី 2 បដិសេធ | H-03 | ❌ |
| AUTH-06 | Login ជោគជ័យ/បរាជ័យ | មាន log គ្មាន password | H-03 | ❌ |
| AUTH-07 | ប្តូរ password | Session ផ្សេងត្រូវបានបិទ | H-03 | ❌ |
| AUTH-08 | Seed ពេល admin មានស្រាប់ | Password មិនប្តូរ | H-01 | 🟡 |
| AUTH-09 | Seed ជាមួយ live driver គ្មាន `ADMIN_INITIAL_PASSWORD` | បរាជ័យច្បាស់លាស់ | H-01 | ❌ |
| AUTH-10 | Session ID មុន និងក្រោយ login; cookie flags | ID ប្តូរ; HttpOnly, Secure, SameSite | L-01 | ❌ |
| AUTH-11 | Token ផុត 12 ម៉ោង; logout | 401 | — | ✅ |

## 2. Authorization និង IDOR

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| AUTHZ-01 | គ្រប់ admin route គ្មាន token | 401 | — | ✅ |
| AUTHZ-02 | Token របស់ `customer` | 403 | — | ✅ |
| AUTHZ-03 | `support` កែតម្លៃ, បន្ថែម PIN, សម្រេច refund | 403 | L-05 | ❌ |
| AUTHZ-04 | ផ្ញើ `role` ឬ `wallet_balance` បន្ថែម | មិនត្រូវបានរក្សាទុក | L-06 | ❌ |
| IDOR-01 | `GET /api/orders/{orderNumber}` | 404 ក្រោយលុប route | M-02 | ❌ |
| IDOR-02 | ទាយលេខ order តាមលំដាប់ | គ្មានទិន្នន័យអតិថិជន | M-02 | ❌ |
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
| PAY-05 | `POST /webhook/bakong` | 404 ឬត្រូវសួរ gateway មុន paid | M-01 | ❌ |
| PAY-06 | Bakong webhook លើ order AnajakPay | Order មិនប្តូរ | M-01 | ❌ |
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
| WH-05 | Bakong: ប្តូរ `transaction_hash` ជាមួយ signature ចាស់ | បដិសេធ ឬ route មិនមាន | ❌ |
| WH-06 | Body ត្រូវបានកែក្រោយ sign | 401 | ✅ |
| WH-07 | Webhook ជោគជ័យសម្រាប់ order មិនទាន់បង់ | មិន complete | 🟡 |
| WH-08 | Topix webhook ជាមួយ reference របស់ Limblox | មិនប្តូរ order | ❌ |

## 7. Duplicate fulfillment

| ID | Test | លទ្ធផលរំពឹង | Finding | ស្ថានភាព |
|---|---|---|---|---|
| FUL-01 | Object `Order` ចាស់ 2 submit ទៅ Limblox ក្រោយ claim ដោយ object មួយ | សំណើទាំង 2 ប្រើ key **ដូចគ្នា** | M-03 | ❌ |
| FUL-02 | `FulfillOrderJob` 2 លើ order តែមួយ | Supplier POST មួយ | M-03 | ❌ |
| FUL-03 | Timeout រួច retry | Key និង body ដដែល | — | ✅ |
| FUL-04 | Webhook និង polling ដំណាលគ្នា | Complete ម្តង, PIN មួយ | — | 🟡 |
| FUL-05 | Admin កែ SKU ក្រោយបង់ប្រាក់ | ប្រើ SKU ពេលបញ្ជាទិញ | L-04 | ❌ |

FUL-04 គួរ run លើ MySQL ពិត ព្រោះ row lock របស់ SQLite ខុសគ្នា។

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
| INF-01 | `docker ps` លើ dev | Port bind `127.0.0.1` | H-02 |
| INF-02 | `redis-cli ping` គ្មាន password | `NOAUTH` | H-02 |
| INF-03 | `select current_user()` ពី app | មិនមែន `root` | H-02 |
| INF-04 | `docker inspect` production | គ្មាន privileged; `no-new-privileges` | L-09 |
| INF-05 | ឈ្មោះ env ក្នុង php container (បង្ហាញតែឈ្មោះ) | គ្មាន `DB_ROOT_PASSWORD`, `ADMIN_INITIAL_PASSWORD` | M-06 |
| INF-06 | Version របស់ image | នៅក្នុងការគាំទ្រ | M-08 |
| INF-07 | nginx container ភ្ជាប់ទៅ mysql/redis | មិនបាន | L-09 |
| INF-08 | ស្វែងរក secret ក្នុង log (បង្ហាញតែចំនួន) | 0 | L-08 |
| INF-09 | Restore backup ទៅ database សាកល្បង | ចំនួន order ត្រូវគ្នា; decrypt បាន | — |
| INF-10 | ពិនិត្យ port ពីម៉ាស៊ីនផ្សេងដែលខ្លួនជាម្ចាស់ | បិទ | H-02 |

## 11. Dependency

| ID | Test | លទ្ធផលរំពឹង | Finding |
|---|---|---|---|
| DEP-01 | `composer audit --locked` ក្នុង CI | 0 (ឥឡូវ 3) | L-03 |
| DEP-02 | `npm audit --package-lock-only` ក្នុង CI | 0 (ឥឡូវ 0) | L-03 |
| DEP-03 | Image scan (Trivy ឬស្មើ) | គ្មាន Critical/High ដែលមាន fix | M-08 |
| DEP-04 | Secret scan លើ git history | 0 | I-05 |
