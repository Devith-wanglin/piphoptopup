# 05 — Security Decision Log

ការសម្រេចចិត្តទាំងអស់ជា **សំណើ (Proposed)** រហូតដល់ម្ចាស់ project យល់ព្រមជាលាយលក្ខណ៍អក្សរ។ "អនុម័ត" មិនមានន័យថាធ្វើចប់ ឬ merge ទេ។

## D-01 — Authentication: Sanctum vs JWT vs OAuth 2.0

**សំណើ: Sanctum SPA cookie/session សម្រាប់ admin។ រក្សា guest checkout សម្រាប់អតិថិជន។**

| | Sanctum SPA cookie | JWT | OAuth 2.0 / OIDC |
|---|---|---|---|
| សមនឹង React + Laravel origin តែមួយ | ✅ ល្អបំផុត | មិនចាំបាច់ | លើសតម្រូវការ |
| JavaScript អាន credential បាន | ទេ (`HttpOnly`) | ភាគច្រើនបាទ | អាស្រ័យលើ design |
| Revoke ភ្លាម | ✅ លុប session | ពិបាក ត្រូវ blacklist | អាស្រ័យលើ provider |
| CSRF | ត្រូវការពារ (Laravel មានស្រាប់) | មិនត្រូវការ បើប្រើ header | ត្រូវការ `state`/PKCE |
| ការងារបន្ថែម | តិច: Sanctum មានស្រាប់ | Package និង key rotation | Provider និង flow ថ្មី |

**ហេតុផល**
- Vite proxy និង nginx production ដាក់ frontend និង API នៅ origin តែមួយ។
- គ្មាន mobile app ឬ API client ភាគីទីបី ដែលត្រូវការ JWT។
- OAuth មានប្រយោជន៍តែពេលចង់ឱ្យ login តាម Google ឬមានអ្នកប្រើពី system ផ្សេង។

**អ្វីដែលវាមិនដោះស្រាយ:** XSS នៅតែអាចធ្វើសកម្មភាពក្នុង session ដែលកំពុងបើក។ ដូច្នេះ CSP និង 2FA នៅចាំបាច់។

**ពិចារណាឡើងវិញពេល:** មាន mobile app, domain ផ្សេងគ្នា ឬគណនីអតិថិជន។

## D-02 — RBAC

**សំណើ:** role 3 (`owner`, `manager`, `support`) ដោយ Laravel Gates។ មិនប្រើ package permission ទេ ព្រោះសិទ្ធិមានតិច។ តារាងសិទ្ធិនៅ [04_SECURITY_ARCHITECTURE.md](04_SECURITY_ARCHITECTURE.md) ផ្នែក 5។

## D-03 — Session

| ការកំណត់ | សំណើ |
|---|---|
| Store | Redis (production) |
| Cookie | `HttpOnly`, `Secure`, `SameSite=Lax`; domain ផ្ទាល់ប៉ុណ្ណោះ |
| Idle timeout | 60 នាទី |
| អាយុអតិបរមា | 12 ម៉ោង (ដូចឥឡូវ) |
| ក្រោយ login / 2FA | Regenerate session ID |
| ក្រោយប្តូរ password | បិទ session ផ្សេងទាំងអស់ |

ការរុញ Redis ឡើងវិញដោយលុបទិន្នន័យ នឹង logout admin និងបាត់ queue។

## D-04 — 2FA

**សំណើ:** TOTP (Google Authenticator ឬស្មើ) ចាំបាច់សម្រាប់ admin ទាំងអស់។ Secret encrypted; recovery codes hashed។ មិនប្រើ SMS (SIM swap) ឬ Telegram bot (channel តែមួយជាមួយ alert)។ Reset 2FA តាម console ប៉ុណ្ណោះ។

## D-05 — WAF និង rate limiting

**សំណើ:** Nginx `limit_req`/`limit_conn` ជាមូលដ្ឋាន និង CDN/WAF (ឧ. Cloudflare) ពេល launch។

- ត្រូវកំណត់ `set_real_ip_from` ឱ្យត្រូវ បើមិនដូច្នេះអតិថិជនទាំងអស់ share limit តែមួយ។
- Origin ទទួលតែ IP របស់ CDN។
- កុំដាក់ CAPTCHA/challenge លើ `/api/webhooks/*` ព្រោះ gateway និង supplier ឆ្លើយមិនបាន។
- កុំ cache `/api/*`។

## D-06 — Secret management

**សំណើ:** `.env.production` (chmod 600) នៅ server តែមួយ គ្រប់គ្រាន់សម្រាប់ launch ដំបូង បើបំបែក root password (M-06)។ Vault/KMS ពិចារណាពេលមាន server ច្រើន។

- រក្សា `APP_KEY` ក្នុង password manager ដាច់ពី backup។ **កុំ rotate ធម្មតា**៖ PIN encrypted និង `code_hash` អាស្រ័យលើវា (`PinCode.php:61`)។ ប្តូរវាត្រូវមាន migration ដាច់។
- ប្រើ key ដាច់សម្រាប់ local និង production។
- គ្មានភស្តុតាងថា secret លេចក្នុង Git ឬ log ដូច្នេះ audit នេះមិនទាមទារ rotate ភ្លាមទេ។ បើ H-02 ត្រូវបានបញ្ជាក់ថាចូលបានពីក្រៅ គួរ rotate ទាំងអស់។

## D-07 — Bakong webhook

**សំណើ: លុប។** ឯកសារ project ថារកមិនឃើញ webhook ផ្លូវការ ហើយ polling ដំណើរការរួច។ រក្សា driver `real` សម្រាប់ជម្រើសបម្រុង។

**Update 28 ធ្នូ 2026:** ម្ចាស់អនុម័តឱ្យលុប។ អនុវត្តក្នុង PR #31 មិនទាន់ merge។

## D-08 — Refund

**សំណើ:** កត់ត្រា និងសម្រេចដោយដៃ។ មិន refund ស្វ័យប្រវត្តិ ដើម្បីកុំឱ្យ bug ឬ admin ដែលត្រូវបានលួច ផ្ញើប្រាក់ចេញ។

## D-09 — Live key ក្នុង local

**សំណើ:** ក្រោយតេស្តពិតចប់ ប្តូរ local ទៅ mock driver។ ប្រើ live key តែពេលតេស្តដែលបានគ្រោង។

**Update 28 ធ្នូ 2026:** ម្ចាស់អនុម័តឱ្យបញ្ឈប់ container `topup_node`, `topup_queue`, `topup_scheduler`, `topup_php` និងឱ្យ development ប្រើ mock តាមលំនាំដើម។ អនុវត្តក្នុង PR #35 មិនទាន់ merge។ Mode live ត្រូវជ្រើសរើសច្បាស់។

---

## សំណួរដែលត្រូវការការសម្រេចចិត្តពីម្ចាស់

| # | សំណួរ | ការណែនាំ | ប៉ះពាល់ phase |
|---|---|---|---|
| Q1 | អនុញ្ញាតចាប់ផ្តើម Phase 1? | **អនុម័ត** (27 ធ្នូ 2026) | 1 |
| Q2 | ត្រូវការបើក dev site ពីទូរស័ព្ទតាម Wi-Fi ទេ? | **សម្រេច:** រក្សា Vite 5173 សម្រាប់ mobile testing | 1 |
| Q3 | លុប `POST /webhook/bakong`? | បាទ (**មិនទាន់អនុម័ត**) | 2 |
| Q4 | លុប `GET /api/orders/{orderNumber}`? | បាទ (**មិនទាន់អនុម័ត**) | 2 |
| Q5 | អនុញ្ញាត install package សម្រាប់ 2FA? | បាទ | 3 |
| Q6 | មានបុគ្គលិកប៉ុន្មាននាក់? ត្រូវការ role 3 ទេ? | បើមានតែម្ចាស់ អាចពន្យារ RBAC | 4 |
| Q7 | អតិថិជនគួរមើល PIN បានប៉ុន្មានថ្ងៃ? | 30 ថ្ងៃ | 4 |
| Q8 | នរណាសម្រេច refund? | Owner ប៉ុណ្ណោះ | 4 |
| Q9 | ប្រើ Cloudflare ពេល launch? | បាទ | 5 |
| Q10 | ប្តូរ local ទៅ mock ក្រោយតេស្ត? | បាទ | 1 |
| Q11 | កែ M1, M3, L1, L2, WH-08 និង L6 (Phase C)? | **អនុម័តឱ្យអនុវត្ត** (28 ធ្នូ 2026)។ Commit, push និង merge ត្រូវការអនុម័តដាច់ | 1, 2 |
| Q12 | M2 (alert order ជាប់) រួច L4 (SKU snapshot)? | លំដាប់សម្រេចហើយ: PR ដាច់ M2 មុន L4។ **មិនទាន់អនុម័តឱ្យចាប់ផ្តើម** | 2, 4 |
| Q13 | ផ្ញើ reference ដដែលទៅ Topix ម្តងទៀត មានសុវត្ថិភាពទេ? | ឯកសារ Topix (ផ្នែក 3 និង 14) ចែងថា reference ដដែលត្រូវបដិសេធដោយ `409` ព្រមទាំង `order_id` ចាស់។ **មិនទាន់ផ្ទៀងផ្ទាត់ជាក់ស្តែង៖** រយៈពេលដែល Topix ចាំ reference, សំណើពីរក្នុងពេលតែមួយ និង gift card។ ត្រូវសួរ Topix ជាលាយលក្ខណ៍អក្សរ | 2 |
| Q14 | Port 5173 បើកទៅ Wi-Fi ឬតែ `127.0.0.1`? | **សម្រេច** (28 ធ្នូ 2026): `127.0.0.1` តាមលំនាំដើម ទាំង mode mock និង live។ វាជំនួស Q2 ពេល PR #35 merge | 1 |
| Q15 | នរណា review PR #31 មុន merge? | មនុស្សផ្សេងក្រៅពីអ្នកសរសេរ code។ **មិនទាន់សម្រេច** | 2 |
| Q16 | សួរ The Nexus និង FazerCards អំពី `408`, `409`, `425` (D-4)? | បាទ ជាលាយលក្ខណ៍អក្សរ មុនប្រើពួកគេ។ **មិនទាន់ផ្ញើ** | 2 |

## Update ក្រោយការសម្រេច

ជួរខាងលើរក្សាអត្ថបទនៅពេលសម្រេច។ តារាងនេះបន្ថែមអ្វីដែលកើតឡើងក្រោយមក។ Merge និង deploy ត្រូវការអនុម័តដាច់ជានិច្ច។

| កាលបរិច្ឆេទ | សំណួរ | Update |
|---|---|---|
| 28 ធ្នូ 2026 | Q1 | ធ្វើបានមួយផ្នែកក្នុង PR #30 និង #35។ នៅសល់ log `daily` និងសម្រាប់ mode live: Redis password, MySQL user ដាច់ |
| 28 ធ្នូ 2026 | Q2 | PR #30 រក្សា 5173 បើក។ PR #35 bind វាទៅ `127.0.0.1` (Q14) |
| 28 ធ្នូ 2026 | Q3, Q4 | **អនុម័ត**។ អនុវត្តក្នុង PR #31 មិនទាន់ merge |
| 28 ធ្នូ 2026 | Q10 | **អនុម័ត**។ អនុវត្តក្នុង PR #35 មិនទាន់ merge |
| 28 ធ្នូ 2026 | Q11 | ម្ចាស់អនុម័តឱ្យ commit និង push: PR #31 (`1a8bb17`), PR #30 (`e921486`) និង PR #29 |
| 28 ធ្នូ 2026 | — | ម្ចាស់អនុម័តឱ្យកែ D-1 និង D-2 (PR #31, `1a8bb17`)។ D-3, D-4 និង D-5 មិនទាន់អនុម័តឱ្យអនុវត្ត |
| 28 ធ្នូ 2026 | — | L3 ធ្វើក្នុង PR #35 (`09a3446`) |
| 28 ធ្នូ 2026 | — | R2: ម្ចាស់អនុម័តឱ្យតេស្តរួម PR #30, #35 និង #31 ក្នុង worktree ដាច់។ ចប់ក្នុង local លើ tree `40e39139b04787a8b130c8c80412b1023e8c35a8` គ្មាន test fail។ GitHub CI លើ tree នេះមិនទាន់ run។ Merge មិនទាន់អនុម័ត |
| 28 ធ្នូ 2026 | Q15 | នៅបើក៖ តេស្តរួមមិនជំនួស review ឯករាជ្យនៃ PR #31 ទេ |

ID ក្នុងតារាងនេះ៖ D-1 ដល់ D-5 ជា finding ក្នុង [01 ផ្នែក 14.3](01_SECURITY_AUDIT.md#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026) មិនមែនការសម្រេចចិត្ត D-01 ដល់ D-09 ទេ។
