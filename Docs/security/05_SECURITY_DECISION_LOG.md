# 05 — Security Decision Log

ការសម្រេចចិត្តទាំងអស់ជា **សំណើ (Proposed)** រហូតដល់ម្ចាស់ project យល់ព្រមជាលាយលក្ខណ៍អក្សរ។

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

## D-08 — Refund

**សំណើ:** កត់ត្រា និងសម្រេចដោយដៃ។ មិន refund ស្វ័យប្រវត្តិ ដើម្បីកុំឱ្យ bug ឬ admin ដែលត្រូវបានលួច ផ្ញើប្រាក់ចេញ។

## D-09 — Live key ក្នុង local

**សំណើ:** ក្រោយតេស្តពិតចប់ ប្តូរ local ទៅ mock driver។ ប្រើ live key តែពេលតេស្តដែលបានគ្រោង។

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
