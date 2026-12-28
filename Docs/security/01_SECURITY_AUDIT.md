# 01 — Security Audit: PiphopTopup (TopUpKH)

- **កាលបរិច្ឆេទ:** 27 ធ្នូ 2026
- **Commit ដែលបាន audit:** `af7be89` (branch `main`)
- **របៀប:** READ-ONLY។ គ្មានការកែ source code, migration, payment, supplier order ឬ deploy ទេ។
- **Environment:** local development (Docker លើ Windows)។ មិនទាន់ deploy។
- **ឯកសារយោង:** OWASP Top 10, OWASP ASVS
- **ធ្វើបច្ចុប្បន្នភាព:** 28 ធ្នូ 2026។ ផ្នែក 1–13 ជារូបភាពនៅ commit ខាងលើ។ ស្ថានភាពនៃការជួសជុល និង finding ថ្មី (M1–M3, L1–L6, D-1 ដល់ D-5) នៅ [ផ្នែក 14](#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026)។

ឯកសារពាក់ព័ន្ធ: [Upgrade Plan](02_SECURITY_UPGRADE_PLAN.md) · [Test Plan](03_SECURITY_TEST_PLAN.md) · [Architecture](04_SECURITY_ARCHITECTURE.md) · [Decision Log](05_SECURITY_DECISION_LOG.md)

---

## 1. Executive summary

**រកមិនឃើញ finding កម្រិត CRITICAL ទេ។** តម្លៃ និងស្ថានភាពបង់ប្រាក់សម្រេចដោយ backend។ Webhook ទាំង 4 ពិនិត្យ signature ហើយបដិសេធសំណើទាំងអស់ពេល secret ទទេ។ មិនមាន SQL injection ឬ XSS ដែលបានរកឃើញទេ។

ចំណុចខ្សោយធំគឺ **environment** និង **admin access** មិនមែន payment logic ទេ៖ កុំព្យូទ័រ dev មាន live API key ប៉ុន្តែប្រើ password លំនាំដើម ហើយ Redis គ្មាន password។

| កម្រិត | ចំនួន | ID |
|---|---|---|
| CRITICAL | 0 | — |
| HIGH | 3 | H-01, H-02, H-03 |
| MEDIUM | 8 | M-01 ដល់ M-08 |
| LOW | 9 | L-01 ដល់ L-09 |
| INFORMATIONAL | 7 | I-01 ដល់ I-07 |

**ការវាយតម្លៃរួម:** payment និង fulfillment logic រឹងមាំ។ **មិនទាន់គួរ launch** ទេ រហូតដល់ដោះស្រាយ H-01 ដល់ H-03 និង M-01 ដល់ M-08។

ការ audit នេះមិនធានាថាគ្មានចំណុចខ្សោយផ្សេងទៀតទេ។ សូមមើលអ្វីដែលមិនបានផ្ទៀងផ្ទាត់ នៅផ្នែក 12។

### ន័យនៃស្ថានភាព

| ស្ថានភាព | ន័យ |
|---|---|
| **Confirmed** | ឃើញផ្ទាល់ក្នុង code ឬ config |
| **Potential** | code មានចំណុចខ្សោយ ប៉ុន្តែត្រូវមានលក្ខខណ្ឌពិសេស |
| **Missing control** | មិនមែន bug ប៉ុន្តែខ្វះការការពារ |
| **Not verified** | ត្រូវធ្វើតេស្តនៅ phase ដែលបានអនុញ្ញាត |

---

## 2. Architecture ពិតប្រាកដ

| ផ្នែក | អ្វីដែលមានពិត |
|---|---|
| Backend | Laravel 13.48.0, PHP 8.4, Sanctum 4.5.0 |
| Frontend | React 19.3, Vite 8.4, Axios 1.22, React Router 7 |
| Data | MySQL 8.0.46, Redis 7.4 (queue និង cache) |
| អតិថិជន | **គ្មានគណនី** (guest checkout)។ ប្រើ `public_token` (UUID v4) ដើម្បីមើល order |
| Admin | Sanctum **Bearer token** 12 ម៉ោង រក្សាទុកក្នុង `localStorage` |
| Payment | `BAKONG_DRIVER=anajakpay` ក្នុង local |
| Supplier | Topix (MLBB, Free Fire, gift card) និង Limblox (Robux Send) |

មិនមាន JWT, OAuth ឬ Sanctum SPA cookie ទេ។ មិនមាន endpoint ចុះឈ្មោះ ឬ reset password ទេ។ Flow និង diagram លម្អិតនៅ [04_SECURITY_ARCHITECTURE.md](04_SECURITY_ARCHITECTURE.md)។

---

## 3. Authentication assessment

| ចំណុច | លទ្ធផល | ភស្តុតាង |
|---|---|---|
| Password hashing | ល្អ: bcrypt, 12 rounds | `backend/app/Models/User.php:41` |
| Account enumeration | ល្អ: ចម្លើយដូចគ្នា និង Laravel `Timebox` ទប់ timing | `AdminAuthService.php:26-29` |
| Token expiry | ល្អ: 12 ម៉ោង | `AdminAuthService.php:15,33` |
| Logout | ល្អ: លុប token បច្ចុប្បន្នពី server | `AdminAuthService.php:44-47` |
| CSRF លើ admin API | មិនពាក់ព័ន្ធឥឡូវ: ប្រើ `Authorization` header មិនមែន cookie | `frontend/src/api/admin/client.js:11` |
| Rate limit | មានមួយផ្នែក: 10/នាទី/IP គ្មាន limit តាមគណនី | `routes/api.php:46` → H-03 |
| 2FA, login log, ប្តូរ password | **មិនមាន** | H-03 |
| Token storage | `localStorage` | L-01 |

**ការណែនាំ:** ប្តូរ admin ទៅ **Sanctum SPA cookie/session**។ Frontend និង API នៅ origin តែមួយ ដូច្នេះវាសមជាង JWT ឬ OAuth។ ហេតុផលនៅ [05_SECURITY_DECISION_LOG.md](05_SECURITY_DECISION_LOG.md)។

## 4. Authorization assessment

| ចំណុច | លទ្ធផល |
|---|---|
| Admin routes | គ្រប់ route លើកលែង login មាន `auth:sanctum` និង `role:admin` (`routes/api.php:48`) ហើយមាន test |
| Policies / Gates | មិនមាន។ មាន role 2 ប៉ុណ្ណោះ: `admin`, `customer` → L-05 |
| តម្លៃ, role, user ID ពី frontend | Backend **មិនទទួលយក**។ `CreateOrderRequest` ទទួលតែ game, package_id, player_id, zone_id, age_verified |
| BOLA / IDOR | `GET /api/orders/{orderNumber}` ងាយទាយលេខ → M-02។ PIN មិនលេចតាមផ្លូវនេះទេ |
| Mass assignment ពី request | មិនឃើញ: controller ប្រើ `validated()`។ ចំណុចទុកមុននៅ L-06 |

## 5. Payment security assessment

| សំណួរ | ចម្លើយ | ភស្តុតាង |
|---|---|---|
| អតិថិជនកែតម្លៃបានទេ? | **ទេ** យកពី database | `OrderService.php:75-76` |
| កែ currency ឬចំនួនបានទេ? | **ទេ** ខុសចំនួន → `manual_review` | `PaymentConfirmationService.php:134-145` |
| QR បង់ចូលគណនីខុសបានទេ? | **ទេ** ពិនិត្យគណនី ចំនួន currency និង QR ស្ទួន | `AnajakPayDriver.php:166-190` |
| Webhook AnajakPay ធ្វើឱ្យ order ក្លាយជា paid ដោយខ្លួនឯងបានទេ? | **ទេ** វាគ្រាន់តែឱ្យ backend សួរ gateway | `PaymentPollingService.php:124-130` |
| Webhook ស្ទួន / replay | គ្មានផលទ្វេ: row lock និង `external_ref` unique | `PaymentConfirmationService.php:93-98` |
| Paid ដោយគ្មានភស្តុតាងពី gateway? | **មានផ្លូវមួយ**: Bakong webhook (ឥឡូវបិទ) | M-01 |
| Mock ក្នុង production? | **ត្រូវបានបដិសេធ** | `BakongService.php:140-144` |
| Refund | គ្មាន workflow ឬស្ថានភាព "ត្រូវសងប្រាក់" | M-04 |

## 6. Supplier integration assessment

| ចំណុច | Topix | Limblox |
|---|---|---|
| Key នៅ backend តែប៉ុណ្ណោះ | ✅ | ✅ |
| Webhook HMAC-SHA256 លើ raw body, `hash_equals` | ✅ `TopixWebhookSignature.php:37` | ✅ `LimbloxWebhookSignature.php:33-35` |
| Timestamp ±5 នាទី | ✅ | ✅ |
| Timeout / មិនតាម redirect | ✅ `SupplierClient.php:289-295` | ✅ |
| ការពារការបញ្ជាទិញស្ទួន | ✅ reference ថេរ អានឡើងវិញក្រោយ claim | ⚠️ មាន race តូច → M-03 |
| UUID v4 idempotency key | មិនពាក់ព័ន្ធ | ✅ រក្សាទុកមុនផ្ញើ |
| Status ពី webhook | ប្រើ status ដែលបាន sign (I-02) | អាន `GET /orders/{id}` ឡើងវិញ |

Webhook ក្លែងក្លាយ ឬខូចទម្រង់ មិនអាចប្តូរ order បានទេ បើ secret មិនលេច។ Webhook Limblox មិនធ្វើឱ្យ order ដែល **មិនទាន់បង់** ទៅជា completed ទេ (`LimbloxOrderService.php:57-73`)។ `completeReported()` ក៏បដិសេធ `pending_payment` និង `failed` ដែរ (`FulfillmentService.php:146`)។ `wallet_balance` មិនត្រូវបានប្រើក្នុង flow ណាទេ។

---

## 7. Findings — HIGH

### H-01 — Admin password លំនាំដើម ក្នុង environment ដែលមាន live key

| | |
|---|---|
| **Severity / ស្ថានភាព** | HIGH — **Confirmed** (local) |
| **ឯកសារ** | `backend/database/seeders/AdminUserSeeder.php:21-22`, `backend/.env.example:15` |
| **Endpoint** | `POST /api/admin/login` |
| **ពន្យល់** | ពេល `APP_ENV=local` seeder កំណត់ password admin ជាពាក្យលំនាំដើមដែលសរសេរក្នុង repo។ Run seed ម្តងទៀត វា **កំណត់ត្រឡប់** ជាលំនាំដើមវិញ (`updateOrCreate`) |
| **ភស្តុតាង** | `Hash::check` បែប read-only: admin #1 នៅប្រើ password លំនាំដើម, admin #2 មិនប្រើ។ `.env` local មាន AnajakPay, Topix និង Limblox key |
| **ផលប៉ះពាល់** | អ្នកចូលបាន អាចប្តូរតម្លៃ package។ PIN ពី stock គ្មានការពិនិត្យតម្លៃដើមទេ ដូច្នេះអាចលក់កាតថ្លៃក្នុងតម្លៃ $0.01 (`RobloxPinDriver.php:65-83`) |
| **Exploitability** | ងាយ បើអ្នកវាយប្រហារទៅដល់ port 80 ឬ 5173។ Repo ជា private ហើយ Windows Firewall កំណត់ block inbound |
| **ដំណោះស្រាយ** | ប្តូរ password admin #1 ភ្លាម។ កែ seeder ឱ្យប្រើ `ADMIN_INITIAL_PASSWORD` ពេលមាន live driver ហើយមិនសរសេរជាន់ admin ដែលមានស្រាប់ |
| **Regression tests** | AUTH-08, AUTH-09 |

### H-02 — Redis គ្មាន password និង MySQL root password ខ្សោយ បើកលើគ្រប់ network interface

| | |
|---|---|
| **Severity / ស្ថានភាព** | HIGH — Config **Confirmed**; ការចូលពីម៉ាស៊ីនផ្សេង **Not verified** |
| **ឯកសារ** | `docker/docker-compose.yml:105-106, 109, 122-126` និង `30-32` |
| **Endpoint** | TCP 6379, 3306 (ហើយ 80, 5173) |
| **ពន្យល់** | `"6379:6379"` bind លើ `0.0.0.0`។ Queue job របស់ Laravel ជា serialized PHP object។ អ្នកសរសេរចូល Redis បាន អាចបញ្ចូល job ក្លែងក្លាយ ដែលអាចឈានដល់ការរត់ code ឬការបញ្ជាទិញពី supplier |
| **ភស្តុតាង** | `docker ps`: `0.0.0.0:6379`, `0.0.0.0:3306`។ `requirepass` ទទេ, `protected-mode no`។ App ភ្ជាប់ជា `root@%` ហើយ password មាន 6 តួ (តម្លៃ default ក្នុង compose) |
| **ផលប៉ះពាល់** | អាន/កែ order, លុប queue, លួចទិន្នន័យ, ចាយប្រាក់នៅ supplier |
| **Exploitability** | ត្រូវចូលដល់ port។ Wi-Fi បច្ចុប្បន្នជា profile Public ហើយ firewall policy ជា `BlockInbound`។ រកមិនឃើញ allow rule របស់ Docker ប៉ុន្តែការស្វែងរកធ្វើដោយគ្មានសិទ្ធិ Administrator |
| **ដំណោះស្រាយ** | Bind ទៅ `127.0.0.1:` ទាំង 4 port។ បន្ថែម Redis password។ បង្កើត MySQL user ដាច់ពី root។ `docker-compose.prod.yml` បានដោះស្រាយរួចហើយ (គ្មាន port DB, មាន `requirepass`, មាន user ដាច់) |
| **Regression tests** | INF-01, INF-02, INF-03 |

### H-03 — Admin គ្មាន 2FA, គ្មាន limit តាមគណនី និងគ្មាន login log

| | |
|---|---|
| **Severity / ស្ថានភាព** | HIGH — **Missing control** (ត្រូវមានមុន production) |
| **ឯកសារ** | `backend/routes/api.php:46`, `backend/app/Services/Admin/AdminAuthService.php:22-39` |
| **Endpoint** | `POST /api/admin/login` |
| **ពន្យល់** | Password មួយ គឺជារបាំងតែមួយ។ Limit គិតតាម IP ប៉ុណ្ណោះ។ គ្មាន log ពេល login ជោគជ័យ ឬបរាជ័យ។ គ្មាន endpoint ប្តូរ password ឬ revoke token ទាំងអស់ |
| **ភស្តុតាង** | `throttle:10,1,admin-login` មាន key តាម IP។ `AdminAuthService` គ្មាន `Log::` ទេ។ Route list គ្មាន 2FA/password |
| **ផលប៉ះពាល់** | Account takeover → តម្លៃ, order, stock PIN |
| **Exploitability** | មធ្យម: phishing, password ប្រើឡើងវិញ ឬ brute force ពី IP ច្រើន។ IP មួយនៅតែសាកបានប្រហែល 14,400 ដង/ថ្ងៃ |
| **ដំណោះស្រាយ** | TOTP 2FA និង recovery codes, limiter តាម email+IP និងតាម email, log និង Telegram alert, ប្តូរ password, revoke sessions |
| **Regression tests** | AUTH-01 ដល់ AUTH-07 |

---

## 8. Findings — MEDIUM

### M-01 — Bakong webhook អាចធ្វើឱ្យ order ក្លាយជា paid ដោយមិនសួរ gateway

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Confirmed** ក្នុង code; ឥឡូវ **បិទ** (secret ទទេ)។ បើកំណត់ secret គួរចាត់ទុកជា HIGH |
| **ឯកសារ** | `backend/app/Services/Payment/BakongService.php:113-132`, `BakongWebhookService.php:31-45`, `PaymentConfirmationService.php:50`, `backend/routes/web.php:18-20` |
| **Endpoint** | `POST /webhook/bakong` |
| **ពន្យល់** | (1) Signature ជា `md5(ref\|amount\|currency\|secret)` មិនមែន HMAC។ (2) `timestamp` និង `transaction_hash` មិនត្រូវបាន sign ដូច្នេះ replay បាន។ (3) ចម្លើយត្រូវបានជឿភ្លាម។ (4) ស្វែងរក order តាមលេខប៉ុណ្ណោះ មិនពិនិត្យ `payment_method` ដូច្នេះប៉ះពាល់ order AnajakPay ដែរ |
| **ភស្តុតាង** | អាន code។ `BAKONG_WEBHOOK_SECRET` មិនបានកំណត់ក្នុង local → `verifyWebhook()` ត្រឡប់ `false` |
| **ផលប៉ះពាល់** | បើ secret លេច: ទទួលទំនិញដោយមិនបង់។ បើចាប់បាន webhook ត្រឹមត្រូវមួយ: ប្តូរ `transaction_hash` ដើម្បីបង្កើត "duplicate payment" ក្លែងក្លាយ ហើយសុំ refund |
| **Exploitability** | ទាបឥឡូវ ព្រោះ secret ទទេ |
| **ដំណោះស្រាយ** | លុប route នេះ ព្រោះ `Docs/API-CONTRACT.md:811` សរសេរថារកមិនឃើញ webhook ផ្លូវការរបស់ Bakong។ ជម្រើសទីពីរ: ឱ្យវាគ្រាន់តែ trigger `verifyTransaction()` ដូច AnajakPay |
| **Regression tests** | PAY-05, PAY-06, WH-05 |

### M-02 — មើល order អ្នកដទៃបាន ដោយទាយលេខ (IDOR)

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Confirmed** |
| **ឯកសារ** | `backend/routes/api.php:25`, `OrderService.php:119-122, 157-194, 289-303`, `OrderNumberService.php:32` |
| **Endpoint** | `GET /api/orders/{orderNumber}` |
| **ពន្យល់** | លេខ `TKH-YYYYMMDD-0001` រត់តាមលំដាប់ ហើយ endpoint មិនត្រូវការ token |
| **ភស្តុតាង** | សម្រាប់ order `pending/paid/processing` ចម្លើយមាន `player_id`, `player_name`, ចំនួនប្រាក់។ Order pending មាន QR ដែរ។ PIN **មិន** លេច (`OrderService.php:173`) |
| **ផលប៉ះពាល់** | លេចទិន្នន័យអតិថិជន និងចំនួនលក់ប្រចាំថ្ងៃ; ជួយ scammer ក្លែងជា support |
| **Exploitability** | ងាយ: 60 លេខ/នាទី/IP |
| **ដំណោះស្រាយ** | លុប endpoint។ វា `deprecated` ហើយ frontend ប្រើតែ `/orders/t/{token}` (`frontend/src/api/orders.js:7`)។ nginx log local: សំណើចុងក្រោយនៅ 23 ធ្នូ 2026 ពី frontend មុន commit `6b2264d` |
| **Regression tests** | IDOR-01, IDOR-02 |

### M-03 — Race ក្នុង Limblox idempotency key អាចបញ្ជាទិញពីរដង

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Potential** (កំហុសក្នុង code ច្បាស់; ត្រូវមាន job 2 ដំណាលគ្នា) |
| **ឯកសារ** | `backend/app/Services/Suppliers/LimbloxSupplierDriver.php:122-135`, `backend/app/Jobs/FulfillOrderJob.php` |
| **Endpoint** | Queue `high` → Limblox `POST /orders/smart` |
| **ពន្យល់** | `$key` បង្កើត **មុន** `claim()`។ បើ job B ចាញ់ claim វា refresh order តែនៅផ្ញើ `$key` ចាស់របស់ខ្លួន មិនមែន key ដែលបានរក្សាទុក។ Limblox ឃើញ key 2 ផ្សេងគ្នា → order 2 |
| **ភស្តុតាង** | Topix ធ្វើត្រូវ: អាន `$order->fulfillment_request_ref` ក្រោយ claim (`TopixSupplierDriver.php:83-94`)។ `FulfillOrderJob` គ្មាន `WithoutOverlapping`។ `start()` អនុញ្ញាត order ដែល `processing` ស្រាប់ (`FulfillmentService.php:343-346`) |
| **ផលប៉ះពាល់** | ផ្ញើ Robux ពីរដង ខាតប្រាក់ហាង |
| **Exploitability** | ទាប: code ធម្មតា dispatch តែម្តង, `retry_after` 90 វិ > timeout 60 វិ, webhook dispatch តែក្រោយមាន `fulfillment_ref`។ អតិថិជនមិនអាចបង្កផ្ទាល់ទេ |
| **ដំណោះស្រាយ** | ក្រោយ `claim()` ប្រើ `$order->fulfillment_request_ref`។ បន្ថែម `WithoutOverlapping` តាម order លើ `FulfillOrderJob` |
| **Regression tests** | FUL-01, FUL-02 |

### M-04 — Order បង់ប្រាក់រួចតែ fail គ្មានការតាមដានការសងប្រាក់

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Confirmed** / Missing control |
| **ឯកសារ** | `FulfillmentService.php:202-208`, `AdminOrderService.php:135-138` |
| **Endpoint** | `PATCH /api/admin/orders/{id}/status` |
| **ពន្យល់** | ពេល Topix រាយការណ៍ error ឬ cancel, order ដែលបាន **បង់រួច** ទៅជា `failed`។ Admin ប្តូរបានតែពី `manual_review` ដូច្នេះមិនអាចកត់ថាបានសងឬនៅ |
| **ភស្តុតាង** | គ្មាន status, column ឬ service សម្រាប់ refund។ មានតែ Telegram alert |
| **ផលប៉ះពាល់** | ភ្លេចសងប្រាក់, សងពីរដង, គណនេយ្យមិនត្រូវ |
| **Exploitability** | មិនមែនការវាយប្រហារ; កើតពេល supplier បរាជ័យ |
| **ដំណោះស្រាយ** | បន្ថែម refund record (`due → refunded`) ជាមួយ admin, ចំនួន, reference។ បញ្ជីក្នុង admin panel |
| **Regression tests** | PAY-08, PAY-09 |

### M-05 — Audit trail មិនពេញលេញ

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Confirmed** / Missing control |
| **ឯកសារ** | `AdminPackageService.php:83-111`, `AdminOrderService.php:155-162` |
| **Endpoint** | `POST /api/admin/packages`, `PATCH /api/admin/packages/{id}` |
| **ពន្យល់** | បង្កើត/កែ package (តម្លៃ, SKU) **មិនមាន log** ទេ ហើយ service មិនទទួល admin ID។ សកម្មភាពផ្សេងមានតែក្នុង file log ដែលអាចលុបបាន |
| **ភស្តុតាង** | `create()` និង `update()` គ្មាន `Log::`; `pauseRobux()` មាន |
| **ផលប៉ះពាល់** | មិនដឹងថាអ្នកណាប្តូរតម្លៃ; ស៊ើបអង្កេតមិនបាន |
| **Exploitability** | ជួយលាក់ដានក្រោយ account ត្រូវបានលួច |
| **ដំណោះស្រាយ** | តារាង `admin_audit_logs` append-only: admin, action, before/after, IP, ពេលវេលា |
| **Regression tests** | ADM-03, ADM-04 |

### M-06 — Production app container ទទួល DB root password ដែលមិនត្រូវការ

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Confirmed** (តម្រូវការមុន production) |
| **ឯកសារ** | `docker/docker-compose.prod.yml:17`, `.env.production.example:25, 44` |
| **Endpoint** | មិនពាក់ព័ន្ធ |
| **ពន្យល់** | `env_file` ផ្ញើ **គ្រប់** variable ទៅ php, queue និង scheduler រួមទាំង `DB_ROOT_PASSWORD` និង `ADMIN_INITIAL_PASSWORD` |
| **ភស្តុតាង** | `x-app` ប្រើ `env_file: ../.env.production` ទាំងមូល |
| **ផលប៉ះពាល់** | បើ PHP ត្រូវបានលួចចូល អ្នកវាយប្រហារបាន MySQL root ភ្លាម ធ្វើឱ្យ user ដាច់គ្មានន័យ |
| **Exploitability** | ត្រូវមានចំណុចខ្សោយផ្សេងជាមុន |
| **ដំណោះស្រាយ** | បំបែក env: `.env.production` (app) និង `.env.mysql` (root)។ លុប `ADMIN_INITIAL_PASSWORD` ក្រោយ seed |
| **Regression tests** | INF-05 |

### M-07 — IP មួយអាចធ្វើឱ្យ PHP worker ជាប់រវល់អស់

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — **Potential** (ត្រូវ load test) |
| **ឯកសារ** | `docker/php/production-fpm.conf:5`, `backend/routes/api.php:29-32`, `docker/nginx/production.conf` |
| **Endpoint** | `/api/{mlbb,freefire,roblox}/lookup`, `POST /api/orders` |
| **ពន្យល់** | Production មាន PHP worker 12។ IP មួយអាចផ្ញើ lookup 60 និង order 10 ក្នុងមួយនាទី ហើយសំណើនីមួយៗអាចរង់ចាំសេវាខាងក្រៅច្រើនវិនាទី។ Throttle របស់ Laravel ដំណើរការ **ក្រោយ** ចាប់យក worker |
| **ភស្តុតាង** | `pm.max_children = 12`; nginx គ្មាន `limit_req` ឬ `limit_conn`; supplier timeout 10 វិ |
| **ផលប៉ះពាល់** | ហាងឈប់ឆ្លើយ; webhook និងការពិនិត្យការបង់ប្រាក់យឺត |
| **Exploitability** | មធ្យម ជាពិសេសពេល supplier យឺត |
| **ដំណោះស្រាយ** | nginx `limit_req`/`limit_conn`, WAF/CDN, FPM pool ដាច់សម្រាប់ webhook និង admin |
| **Regression tests** | RATE-03, RATE-04 |

### M-08 — Container image ហួសការគាំទ្រ (EOL)

| | |
|---|---|
| **Severity / ស្ថានភាព** | MEDIUM — Version **Confirmed**; កាលបរិច្ឆេទ EOL ត្រូវពិនិត្យនៅគេហទំព័រផ្លូវការមុនជ្រើស version |
| **ឯកសារ** | `docker/nginx/Dockerfile.prod:2, 11`, `docker/docker-compose.prod.yml:101`, `docker/docker-compose.yml:4, 103, 139` |
| **Endpoint** | ទាំងអស់ (nginx ជាសេវា public) |
| **ពន្យល់** | nginx 1.25 ជា mainline ចាស់ដែលឈប់ទទួល patch។ Node 20 និង MySQL 8.0 ដល់ EOL ខែមេសា 2026 |
| **ភស្តុតាង** | កំពុងរត់: nginx 1.25.5, Node 20.20.2, MySQL 8.0.46 |
| **ផលប៉ះពាល់** | ចំណុចខ្សោយថ្មីនឹងមិនត្រូវបានជួសជុល |
| **Exploitability** | អាស្រ័យលើ CVE; មិនបាន scan image ក្នុង audit នេះ |
| **ដំណោះស្រាយ** | nginx stable បច្ចុប្បន្ន, Node LTS ដែលនៅគាំទ្រ, MySQL 8.4 LTS (backup និងសាក restore មុន)។ បន្ថែម `docker` ក្នុង `.github/dependabot.yml` |
| **Regression tests** | INF-06, DEP-03 |

---

## 9. Findings — LOW

| ID | Finding និងការពន្យល់ | ឯកសារ / Endpoint / ភស្តុតាង | ផលប៉ះពាល់ និង Exploitability | ដំណោះស្រាយ | Tests | ស្ថានភាព |
|---|---|---|---|---|---|---|
| **L-01** | Admin token ក្នុង `localStorage` អានបានដោយ JavaScript | `frontend/src/utils/adminSession.js:26` | XSS អាចលួច token 12 ម៉ោង។ រកមិនឃើញ XSS ហើយ CSP production ទប់ inline script | Sanctum SPA cookie `HttpOnly` | AUTH-10, XSS-03 | Confirmed |
| **L-02** | CORS អនុញ្ញាតគ្រប់ origin (default របស់ Laravel) | គ្មាន `backend/config/cors.php`; `api/*` | ទាប: គ្មាន credentials។ ត្រូវរឹតមុនប្រើ cookie | Allowlist domain ផ្ទាល់ | CSRF-03 | Confirmed |
| **L-03** | Advisory 3 ក្នុង package 2: `league/commonmark` <2.11.1 (medium), `nesbot/carbon` <3.17.0 (medium, low)។ CI មិន run audit | `backend/composer.lock`; `.github/workflows/` | DoS។ មិនឃើញ code ផ្ទាល់របស់ app បញ្ជូន input អតិថិជនទៅមុខងារទាំងនេះ | Update patch; បន្ថែម `composer audit` និង `npm audit` ក្នុង CI | DEP-01, DEP-02 | Confirmed (reachability: Not verified) |
| **L-04** | ការដឹកជញ្ជូនប្រើ SKU បច្ចុប្បន្នរបស់ package មិនមែន SKU ពេលបញ្ជាទិញ | `LimbloxSupplierDriver.php:121`, `TopixSupplierDriver.php:82` | Admin កែ SKU ពេលអតិថិជនកំពុងបង់ → ទទួលទំនិញខុស។ ត្រូវមានសិទ្ធិ admin | រក្សាទុក `sku_snapshot` លើ order | FUL-05 | Confirmed |
| **L-05** | Role admin តែមួយ មានសិទ្ធិទាំងអស់; token ability `*` | `AdminAuthService.php:33`, `EnsureAdminRole.php:19` | បុគ្គលិក support កែតម្លៃបាន។ ឥឡូវមាន admin 2 | RBAC: owner, manager, support | AUTHZ-03 | Missing control |
| **L-06** | `role` និង `wallet_balance` នៅក្នុង `$fillable` | `backend/app/Models/User.php:24-30` | គ្មាន endpoint ប្រើឥឡូវ; គ្រោះថ្នាក់បើបន្ថែម register/profile | ដកចេញពី `$fillable` | AUTHZ-04 | Potential |
| **L-07** | `public_token` មិនផុតកំណត់ ហើយបង្ហាញ PIN ជានិច្ច | `OrderService.php:131-134, 173-175`; `GET /api/orders/t/{token}` | អ្នកមាន link ឬទូរស័ព្ទអាចមើល PIN។ Token ទាយមិនបាន ហើយ nginx លាក់វាពី log | កំណត់រយៈពេលបង្ហាញ PIN; កាត់ចេញពី browser ក្រោយបញ្ចប់ | IDOR-04 | Confirmed |
| **L-08** | Log local 41 MB មិន rotate, level debug, មាន player ID និងឈ្មោះ | `backend/storage/logs/laravel.log`, `PlayerLookupService.php:78` | លេចទិន្នន័យបើ share file។ ស្វែងរក secret 7 ក្នុង log: **0** | `daily`, retention, បិទបាំង player data | INF-08 | Confirmed |
| **L-09** | Production container ខ្វះ hardening: គ្មាន `no-new-privileges`, `cap_drop`, `read_only`; network រួមមួយ; composer/git ក្នុង image | `docker/docker-compose.prod.yml`, `docker/php/Dockerfile.prod:5, 11` | ពង្រីកការខូចខាតបើ container ត្រូវបានលួច។ App រត់ជា `www-data` រួចហើយ | Hardening, បំបែក network edge/data, multi-stage build | INF-04, INF-07 | Missing control |

## 10. Findings — INFORMATIONAL

| ID | ចំណុច | ការណែនាំ |
|---|---|---|
| **I-01** | AnajakPay webhook ប្រើ `sha256(secret + fields)` មិនមែន HMAC ហើយមិនពិនិត្យអាយុ `req_time` (`AnajakPayDriver.php:135-159`)។ វាជារូបមន្តរបស់ gateway។ ផលប៉ះពាល់ត្រូវបានទប់ ព្រោះ backend សួរ gateway ជានិច្ច | រក្សា re-query ជានិច្ច |
| **I-02** | Topix webhook រកតែ `fulfillment_request_ref` មិនពិនិត្យ supplier (`TopixOrderService.php:57`) ហើយជឿ status ដែលបាន sign | បន្ថែម filter supplier; ពិចារណា `trackOrder()` មុន complete |
| **I-03** | HTTP client របស់ AnajakPay មិនបិទ redirect ខណៈ key នៅក្នុង URL (`AnajakPayDriver.php:202-211`) | បន្ថែម `withoutRedirecting()` |
| **I-04** | `.mcp.json` run package `npx` ពី GitHub ដោយគ្មាន pin version | Pin commit ឬលុប បើមិនប្រើ |
| **I-05** | `guard.yml` ស្គាល់ទម្រង់ secret ខ្លះ ប៉ុន្តែគ្មាន `lmbx_live_` និង `whsec_` ហើយមិន scan history | បន្ថែម pattern ឬ gitleaks |
| **I-06** | Branch protection មិនអាចប្រើបានលើ GitHub plan បច្ចុប្បន្ន (private repo) | Upgrade plan ឬរក្សាវិន័យ PR |
| **I-07** | Dev nginx បង្ហាញ `X-Powered-By`, version និងគ្មាន security headers | ទទួលយកបានសម្រាប់ local; production បានដោះស្រាយ |

---

## 11. អ្វីដែលពិនិត្យហើយ មិនឃើញបញ្ហា

| ចំណុច | លទ្ធផល |
|---|---|
| SQL Injection | មាន raw query តែមួយ (`PinStockService.php:160`) ជា string ថេរ គ្មាន input |
| XSS | គ្មាន `dangerouslySetInnerHTML`, `innerHTML`, `eval`។ Telegram HTML ប្រើ `e()` |
| SSRF | URL ខាងក្រៅមកពី config ឬ constant មិនមែនពី user |
| File upload, path traversal, open redirect, deserialization ផ្ទាល់ | **Not applicable**: រកមិនឃើញមុខងារនេះក្នុង app code |
| Debug mode ក្នុង production | ត្រូវបានបង្ខំឱ្យបិទ (`AppServiceProvider.php:17-19`) |
| PIN | Encrypted at rest, masked សម្រាប់ admin, row lock |
| Secret ក្នុង Git | គ្មាន `.env` ត្រូវបាន track; scan history តាម pattern: 0 លទ្ធផល |
| Production HTTP | TLS 1.2/1.3, HSTS, CSP, nosniff, frame deny, Referrer-Policy មានក្នុង config |
| npm audit | 0 vulnerability |

## 12. Not verified

- ការចូលដល់ port 6379/3306 ពីម៉ាស៊ីនផ្សេងក្នុង Wi-Fi
- ឥរិយាបថពិតរបស់ AnajakPay, Topix, Limblox (មិនបានទាក់ទង)
- CVE ក្នុង Docker image (មិនបាន scan)
- Load/DoS, race test ជាក់ស្តែង, TLS របស់ server ពិត
- Test suite **មិនត្រូវបាន run** ក្នុង audit នេះ; បានអានតែបញ្ជី test
- Driver ដែលមិនប្រើ (Smile.one, The Nexus, FazerCards) ពិនិត្យតែតាម `SupplierClient` រួម

## 13. កំណត់ត្រាសកម្មភាព audit

- អាន source, config, git history; `composer audit --locked`; `npm audit --package-lock-only`; query `SELECT` តាម tinker។
- ពិនិត្យ `.env` ដោយបង្ហាញតែ "មាន/ទទេ" និងប្រវែង។ គ្មានតម្លៃ secret ក្នុងឯកសារនេះ។
- ផលរំខានតូច: `curl -I http://localhost/` មួយដង បង្កើត anonymous session មួយជួរក្នុងតារាង `sessions` (ផុតកំណត់ក្នុង 2 ម៉ោង)។

## 14. ស្ថានភាពជួសជុល (28 ធ្នូ 2026)

**គ្មានអ្វីក្នុងផ្នែកនេះ merge ចូល `main` ឬ deploy ទេ។** PR #29, #30, #31 និង #35 នៅបើកជា draft។ Project **មិនទាន់រួចរាល់សម្រាប់ production** ទេ។

| សញ្ញា | ស្ថានភាព | ន័យ |
|---|---|---|
| ✅ | **អនុវត្ត និងតេស្ត** | Code ក្នុង PR ហើយ test និង CI pass |
| 🔍 | **អនុវត្ត និងតេស្ត មិនទាន់ review ឯករាជ្យ** | ដូច ✅ តែវាប៉ះការទិញពី supplier ដូច្នេះត្រូវមានមនុស្សផ្សេង review មុន merge |
| 🟡 | **មួយផ្នែក** | មានការងារនៅសល់ ដូចសរសេរក្នុងជួរ |
| ❌ | **មិនទាន់ធ្វើ** | គ្មាន code |
| ❓ | **មិនទាន់ផ្ទៀង** | ត្រូវការចម្លើយពី provider |

គ្មាន PR ណាមាន review ពីមនុស្សផ្សេងនៅលើ GitHub ទេ។ សញ្ញា ✅ មានន័យថាតេស្តរួច មិនមែនថា review រួចទេ។

### 14.1 Finding ដើមដែលបានប៉ះ

Finding ដែលមិនមានក្នុងតារាងនេះ **មិនទាន់ធ្វើ** ទេ។

| ID | ស្ថានភាព | អ្វីដែលធ្វើរួច | អ្វីដែលនៅសល់ |
|---|---|---|---|
| H-01 | ✅ PR #30 | Seeder មិនប៉ះ admin ដែលមានស្រាប់; ទាមទារ `ADMIN_INITIAL_PASSWORD` ពេលមាន setting ពិត; command `admin:password` | Merge |
| H-02 | 🟡 PR #30, #35 | MySQL, Redis និង nginx bind តែ `127.0.0.1` (#30)។ Mode mock មាន database និង MySQL user ដាច់ ហើយមិនបើក port MySQL ឬ Redis (#35) | Mode live: Redis password និង MySQL user ដាច់ពី root **អនុម័ត មិនទាន់ធ្វើ** |
| H-03 | 🟡 PR #30 | Command `admin:password` ប្តូរ password និងបិទ login ទាំងអស់របស់ admin នោះ | 2FA, limit តាមគណនី, login log: **មិនទាន់ធ្វើ** (Phase 3) |
| M-01 | ✅ PR #31 | លុប `POST /webhook/bakong` | Merge |
| M-02 | ✅ PR #31 | លុប `GET /api/orders/{orderNumber}` | Merge |
| M-03 | 🔍 PR #31 | Key ដែលបានរក្សាទុកតែមួយ; job មួយក្នុងមួយ order | Review, merge |
| L-08 | ❌ អនុម័ត មិនទាន់ធ្វើ | — | Log local `daily` |
| I-02 (WH-08) | 🔍 PR #31 | Topix webhook លើ order របស់ supplier ផ្សេង → 404 | Review, merge។ `trackOrder()` មុន complete មិនទាន់ធ្វើ |
| I-03 | ❌ | — | `withoutRedirecting()` ក្នុង AnajakPay client |
| I-05 (L3) | 🟡 PR #35 | Guard ស្គាល់ key `sk_` និង `whsec_` របស់ Limblox ហើយមាន test ផ្ទាល់ | Scan git history |

### 14.2 Finding ពី review នៃ PR #29–#31

ID ទាំងនេះគ្មានសញ្ញា `-` ក្រោយអក្សរទេ៖ **M1 មិនមែន M-01** ហើយ **L4 មិនមែន L-04**។

| ID | Finding | ស្ថានភាព |
|---|---|---|
| **M1** | Topix, Nexus និង FazerCards: worker យឺតអាចផ្ញើ order ដែលបានបញ្ចប់ ហើយការបដិសេធយឺតអាចលុប claim របស់ order ដែល supplier បានទទួល | 🔍 PR #31 (`1a8bb17`): `claim()` ពិនិត្យ status ក្រោម row lock; `releaseClaim()` លុប claim តែពេលគ្មាន worker ផ្សេងបានផ្ញើម្តងទៀត; `saveAccepted()` រក្សា supplier និង reference ជាមួយគ្នា។ ទិសបញ្ច្រាសនៃ race នេះគឺ D-2 |
| **M2** | Order `paid`/`processing` អាចជាប់ដោយគ្មានអ្នកដឹង បើ queue បាត់ job | ❌ PR ដាច់: alert ដល់ admin ប៉ុណ្ណោះ មិនទិញឡើងវិញស្វ័យប្រវត្តិ។ ធ្វើមុន L4 ហើយរួមជាមួយ D-5 |
| **M3** | Seeder នៅអនុញ្ញាត password លំនាំដើម ពេល `ROBLOX_PIN_DRIVER=stock`, `ROBLOX_PIN_SUPPLIER=fazercards` ឬ `TOPIX_ALLOW_MOCK_PAYMENTS=true` | ✅ PR #30 (`e921486`) |
| **L1** | Regression ក្នុង PR #31: webhook Limblox ដែលមកពេល job សួរលើកចុងក្រោយ ត្រូវបោះចោល | 🔍 PR #31 (`1a8bb17`): រក្សាទុក `manual_review` មុន រួចសួរ Limblox ម្តងទៀត រួចទើបជូនដំណឹង |
| **L2** | ប្រវែង password រាប់ byte មិនមែនតួអក្សរ | ✅ PR #30 (`e921486`): យ៉ាងតិច 12 តួអក្សរ និងមិនលើស 72 byte (ដែនកំណត់ bcrypt) |
| **L3** | `guard.yml` មិនស្គាល់ key live និង webhook secret របស់ Limblox (ដូច I-05) | ✅ PR #35 (`09a3446`)។ **កែតម្រូវ:** key live ចាប់ផ្តើមដោយ `sk_` មិនមែន `lmbx_live_` ដូច I-05 សរសេរទេ |
| **L4** | SKU អាចប្តូររវាងការផ្ញើ 2 ដង (ពាក់ព័ន្ធ L-04) | ❌ PR ដាច់ មាន migration ក្រោយ M2 |
| **L5** | ការបង់ QR ដដែលលើកទី 2 មិនត្រូវបានរកឃើញ ព្រោះក្រោយ `paid` គ្មានការសួរ gateway ទៀត | ❌ និង ❓ មិនទាន់ដឹងថា gateway អនុញ្ញាតឱ្យបង់ 2 ដងឬទេ។ បណ្តោះអាសន្ន: ផ្ទៀង statement ប្រចាំថ្ងៃដោយដៃ |
| **L6** | ឯកសារក្នុង folder នេះមិនត្រូវនឹងការងារពិត | ✅ PR #29 |

### 14.3 Finding ពី review លើកទី 2 នៃ PR #31

**D-1 ដល់ D-5 ជា finding។ វាមិនមែន D-01 ដល់ D-09 ក្នុង [Decision Log](05_SECURITY_DECISION_LOG.md) ទេ។**

| ID | Finding | ស្ថានភាព |
|---|---|---|
| **D-1** | Topix បដិសេធ gift card រួចរាយការណ៍ថាបានផ្ញើ៖ code មិនត្រូវបានរក្សាទុក | 🔍 PR #31 (`1a8bb17`): ផ្ញើ reference ដដែលម្តងទៀតដើម្បីយក code ហើយ alert មួយដង។ ការមិនទិញកាតទី 2 អាស្រ័យលើ `409` របស់ Topix (14.5) |
| **D-2** | ទិសបញ្ច្រាសនៃ M1: ចម្លើយមិនច្បាស់របស់ worker ទី 2 មក **មុន** ការបដិសេធរបស់ worker ទី 1 ហើយ order ក្លាយជា `supplier_failed` ខុស | 🔍 PR #31 (`1a8bb17`): ការផ្ញើម្តងទៀតកំណត់ `delivery_unclear` រហូតដល់ផ្ញើជោគជ័យ។ គ្មាន migration |
| **D-3** | Admin បញ្ចប់ order ដោយដៃ ពេលសំណើទី 1 នៅបើក រួច supplier ទទួល៖ គ្មាន alert | ❌ Low |
| **D-4** | ចម្លើយ `408`, `409`, `425` របស់ The Nexus និង FazerCards លើសំណើទី 1 រាប់ជាការបដិសេធ ទោះ supplier អាចមាន order | ❌ និង ❓ Low។ ត្រូវការចម្លើយជាលាយលក្ខណ៍អក្សរពី supplier |
| **D-5** | Alert បាត់ បើ worker ស្លាប់ក្រោយរក្សាទុក `manual_review` តែមុនផ្ញើសារ | ❌ ធ្វើរួមជាមួយ M2 |

### 14.4 Development ក្លាយជា mock តាមលំនាំដើម (PR #35)

✅ អនុវត្ត និងតេស្ត (`7a5545e`, `bad9bab`, `09a3446`)។ PR #35 ផ្អែកលើ branch របស់ PR #30។

- **បញ្ហា:** `docker compose up -d` បើក site ដែលទទួលប្រាក់ពិត និងទិញពី supplier ពិត។
- **ក្រោយ PR #35:** command ដដែលបើកតែ mode mock៖ គ្មាន key, គ្មាន internet, មិនលក់ gift card ហើយ Telegram សរសេរតែក្នុង log។ Mode live ត្រូវការឯកសារ `docker-compose.live.yml` **និង** `SERVICE_MODE=live`។
- **ដែនកំណត់:** Mode live នៅប្រើប្រាក់ពិត, MySQL root និង Redis គ្មាន password ហើយត្រូវបានពិនិត្យតែ config។ `nginx` អាចសួរ DNS ខាងក្រៅ តែភ្ជាប់មិនបាន។
- **មុន merge:** compose ចាស់ក្នុង `main` នៅបើក site ពិត បើ `backend/.env` មាន driver ពិត។

### 14.5 ភស្តុតាង និងអ្វីដែលមិនទាន់ផ្ទៀង

| PR | Commit ចុងក្រោយ | Backend test | ផ្សេងទៀត |
|---|---|---|---|
| #30 | `e921486` | 1005 pass | Pint, CI pass |
| #31 | `1a8bb17` | 1074 pass | MySQL 8: 345 pass (10 ឯកសារ test); Pint, frontend 203, CI pass |
| #35 | `09a3446` | 1015 pass | Pint, frontend 203, CI pass |
| #30 + #35 រួមគ្នា | — | 1032 pass | Pint pass |
| #30 + #35 + #31 រួមគ្នា | Tree `40e39139` (គ្មាន commit) | 1129 pass | **Local ប៉ុណ្ណោះ** មើលខាងក្រោម។ GitHub CI **មិនទាន់ run** |

**តេស្តរួម R2 (28 ធ្នូ 2026) — ចប់ក្នុង local, មិនមែន GitHub CI**

- Commit: PR #30 `e921486fc6414bf046264c2283624b780255930d`, PR #35 `09a3446aebc44275e972526032abb8ca8c27139a`, PR #31 `1a8bb176274c0004efac1c26e311a8210825305d`។ គ្មាន conflict។ PR #35 មិនទាន់មាន commit ចុងក្រោយរបស់ PR #30 ដូច្នេះត្រូវបញ្ចូលវាដាច់ដោយឡែក។
- Tree រួម: `40e39139b04787a8b130c8c80412b1023e8c35a8`។ វាជា tree ក្នុង local គ្មាន commit ហើយមិនបាន push។

| Test លើ tree រួម | Pass | Fail |
|---|---|---|
| Backend | 1129 | 0 |
| Backend ម្តងទៀត ក្នុង container mock | 1129 | 0 |
| MySQL 8.0.46 (10 ឯកសារ test) | 345 | 0 |
| Frontend | 203 | 0 |
| Pint, lint, build, script របស់ guard | pass | 0 |

- **D-2:** race ដោយ process ពិត pass (ទិសបញ្ច្រាស 4 ករណី × 25 ជុំ និងចៃដន្យ 185 ជុំ)។
- **D-1:** automated test pass តែ **គ្មាន** race test ដោយ process ពិតដាច់ដោយឡែក។
- លទ្ធផលនេះមិនជំនួស review ឯករាជ្យនៃ PR #31 ឬ GitHub CI លើ code រួមទេ។

Race test ដោយ process ពិតលើ MySQL 8 បោះចោល (`1a8bb17`): ទិសបញ្ច្រាស 4 ករណី × 25 ជុំ និង 3 workers ចៃដន្យ 185 ជុំ → 0 កំហុស។ Script ទាំងនោះមិននៅក្នុង repository ហើយ CI មិន run វាទេ។

**រង់ចាំមនុស្ស ឬ provider**
- ❓ Topix `409`: សំណើដូចគ្នា 2 ក្នុងពេលតែមួយ, រយៈពេលដែល Topix ចាំ reference និងទីតាំង `order_id` ក្នុងចម្លើយ (Q13)។
- ❓ AnajakPay: QR ដដែលអាចបង់ 2 ដងឬទេ (L5)។
- ❓ The Nexus និង FazerCards: ន័យនៃ `408`, `409`, `425` (D-4)។
- Review ឯករាជ្យនៃ `claim()`, `releaseClaim()` និង `saveOutcome()` ក្នុង PR #31។
- GitHub CI លើ code រួមនៃ PR #30, #35 និង #31។
- គ្មានតេស្តណាប្រើ payment ឬ supplier ពិតទេ។
