# 04 — Security Architecture

ផ្នែក "បច្ចុប្បន្ន" មកពី code នៅ commit `af7be89`។ ផ្នែក "គោលដៅ" ជាសំណើ។ នៅ 28 ធ្នូ 2026 ផ្នែកខ្លះមានក្នុង PR #30, #31 និង #35 ដែល **មិនទាន់ merge** ([01 ផ្នែក 14](01_SECURITY_AUDIT.md#14-ស្ថានភាពជួសជុល-28-ធ្នូ-2026))។

## 1. Architecture បច្ចុប្បន្ន និង trust boundaries

```mermaid
flowchart LR
  subgraph U["Untrusted: Internet"]
    C["អតិថិជន (guest)"]
    A["Admin browser"]
  end
  subgraph E["Edge"]
    N["Nginx"]
  end
  subgraph T["Trusted: Docker network"]
    P["Laravel API"]
    Q["Queue worker"]
    S["Scheduler"]
    R[("Redis")]
    D[("MySQL")]
  end
  subgraph X["Semi-trusted: ភាគីទីបី"]
    G["AnajakPay"]
    TP["Topix"]
    L["Limblox"]
    RB["Roblox API"]
    TG["Telegram"]
  end
  C --> N
  A -->|"Bearer token"| N
  N --> P
  P --> D
  P --> R
  R --> Q
  Q --> D
  S --> D
  P <-->|"API + webhook"| G
  S --> G
  S --> TP
  Q --> TP
  Q --> L
  TP -->|"webhook HMAC"| N
  L -->|"webhook HMAC"| N
  P --> RB
  Q --> TG
```

| Boundary | ការការពារបច្ចុប្បន្ន | ចន្លោះ |
|---|---|---|
| Internet → Nginx | TLS, HSTS, CSP, body 1 MB (production config) | គ្មាន rate limit នៅ edge (M-07) |
| Nginx → Laravel | Form Request, throttle, role middleware | Worker អាចជាប់អស់ (M-07) |
| Laravel → MySQL/Redis | Production: internal network និង password | Local: បើក port (H-02)។ PR #30 បិទ port MySQL និង Redis; PR #35 បំបែក mode mock (ផ្នែក 10)។ Mode live: Redis password និង MySQL user ដាច់ **មិនទាន់ធ្វើ** |
| ភាគីទីបី → Webhook | Signature, limit 300/នាទី | Bakong webhook (M-01; លុបក្នុង PR #31) |
| Laravel → Supplier | Key ខាង server, timeout, គ្មាន redirect | Key race (M-03; កែក្នុង PR #31)។ AnajakPay client នៅតាម redirect (I-03 **មិនទាន់ធ្វើ**) |

**API request flow:** Nginx → throttle → (admin: `auth:sanctum` → `role:admin`) → Form Request → Controller → Service → Model។ Error ប្រែជា JSON ថេរក្នុង `bootstrap/app.php`។

## 2. Security layers

| Layer | បច្ចុប្បន្ន | គោលដៅ |
|---|---|---|
| Edge | Nginx TLS និង headers | + WAF/CDN, `limit_req` |
| Authentication | Bearer 12 ម៉ោង | Session cookie + TOTP |
| Authorization | Role `admin` | Gates: owner / manager / support |
| Validation | Form Requests | រក្សា |
| Business | Row lock, state checks | + job lock, SKU snapshot, refund |
| Data | PIN encrypted, HMAC hash | + DB user least privilege |
| Audit | File log | + audit table |
| Detection | Telegram alert (payment/supplier) | + login និងតម្លៃ |

## 3. Architecture គោលដៅ

```mermaid
flowchart LR
  I["Internet"] --> W["WAF / CDN"]
  W --> N["Nginx: TLS, limit_req"]
  subgraph edge["edge network"]
    N --> P["Laravel: public pool"]
    N --> H["Laravel: webhook + admin pool"]
  end
  subgraph data["data network (internal)"]
    D[("MySQL: app user")]
    R[("Redis: password")]
    Q["Queue"]
    S["Scheduler"]
  end
  P --> D
  P --> R
  H --> D
  H --> R
  R --> Q
  Q --> D
  S --> D
  D --> B["Encrypted off-site backup"]
```

## 4. Authentication flow

**បច្ចុប្បន្ន**

```mermaid
sequenceDiagram
  participant B as Admin browser
  participant A as Laravel
  B->>A: POST /api/admin/login (email, password)
  A->>A: ពិនិត្យ password និង role=admin
  A-->>B: Sanctum token (12 ម៉ោង)
  B->>B: រក្សាទុកក្នុង localStorage
  B->>A: Authorization: Bearer ...
```

**គោលដៅ**

```mermaid
sequenceDiagram
  participant B as Admin browser
  participant A as Laravel
  B->>A: GET /sanctum/csrf-cookie
  B->>A: POST login (email, password, XSRF)
  A->>A: Limiter email+IP, ពិនិត្យ password
  A-->>B: ត្រូវការ 2FA
  B->>A: TOTP code
  A->>A: Regenerate session, សរសេរ audit
  A-->>B: Cookie HttpOnly, Secure, SameSite
```

nginx production បច្ចុប្បន្នបញ្ជូនតែ `/api`, `/webhook`, `/healthz`, `/up` ទៅ Laravel។ Phase 3 ត្រូវបន្ថែម `/sanctum/csrf-cookie` ឬកំណត់ `sanctum.prefix` ក្រោម `/api`។

## 5. Authorization flow

- **អតិថិជន:** គ្មានគណនី។ `public_token` ជាភស្តុតាងភាពជាម្ចាស់។ លេខ order មិនមែនជាភស្តុតាងទេ (ត្រូវបិទ M-02)។
- **Admin គោលដៅ:**

| សិទ្ធិ | support | manager | owner |
|---|---|---|---|
| មើល order | ✅ | ✅ | ✅ |
| សម្រេច `manual_review` | ❌ | ✅ | ✅ |
| Pause Robux | ❌ | ✅ | ✅ |
| កែតម្លៃ / SKU | ❌ | ❌ | ✅ |
| បន្ថែម PIN | ❌ | ✅ | ✅ |
| កត់ refund ថាបានសង | ❌ | ❌ | ✅ |
| របាយការណ៍ចំណេញ | ❌ | ✅ | ✅ |
| គ្រប់គ្រង admin, មើល audit | ❌ | ❌ | ✅ |

តារាងនេះត្រូវការការយល់ព្រមពីម្ចាស់។

## 6. Payment security flow (បច្ចុប្បន្ន AnajakPay)

```mermaid
sequenceDiagram
  participant C as អតិថិជន
  participant A as Laravel
  participant G as AnajakPay
  participant Q as Queue
  C->>A: POST /api/orders (package_id, player)
  A->>A: តម្លៃពី database, ផ្ទៀងផ្ទាត់ player
  A->>G: បង្កើត QR
  A->>A: ពិនិត្យគណនី, ចំនួន, currency ក្នុង QR
  A-->>C: QR + public_token
  C->>G: បង់ប្រាក់
  G->>A: Webhook (គ្រាន់តែជាសញ្ញា)
  A->>G: check-trans (ភស្តុតាងពិត)
  A->>A: Lock order, ប្រៀបធៀបចំនួន
  A->>Q: FulfillOrderJob
```

បើ webhook មិនមក scheduler សួររៀងរាល់ 10 វិ ហើយទំព័រអតិថិជនក៏ trigger ការពិនិត្យដែរ។

**Invariant:** `paid` ត្រូវមានចម្លើយផ្ទាល់ពី gateway។ M-01 ជាករណីលើកលែងតែមួយដែលត្រូវបិទ។

## 7. Order lifecycle

```mermaid
stateDiagram-v2
  [*] --> pending_payment
  pending_payment --> paid: ចំនួនត្រូវ
  pending_payment --> failed: ផុតកំណត់
  pending_payment --> manual_review: ចំនួនខុស
  failed --> paid: បង់មុនផុតកំណត់
  failed --> manual_review: បង់យឺត
  paid --> processing
  processing --> completed: supplier បានផ្ញើ
  processing --> manual_review: មិនច្បាស់ ឬ supplier បដិសេធ
  processing --> failed: Topix error ឬ cancelled
  manual_review --> completed: admin ឬ report យឺត
  manual_review --> failed: admin
```

**គោលដៅ:** order ដែលបានបង់ ហើយទៅ `failed` ត្រូវបង្កើត refund `due` ជានិច្ច (M-04)។

## 8. Webhook verification flow

| Webhook | Signature | Replay window | ក្រោយផ្ទៀងផ្ទាត់ |
|---|---|---|---|
| `/api/webhooks/anajakpay` | SHA-256 (រូបមន្ត gateway) | គ្មាន | សួរ gateway |
| `/api/webhooks/topix` | HMAC-SHA256 | 5 នាទី | ប្រើ status ដែលបាន sign, row lock |
| `/api/webhooks/limblox` | HMAC-SHA256 | 5 នាទី | អាន order ពី Limblox |
| `/webhook/bakong` | MD5 | គ្មាន | **ជឿភ្លាម** → លុបក្នុង PR #31 |

គោលការណ៍: secret ទទេ = បដិសេធ; ពិនិត្យ signature មុន validation; webhook ជាសញ្ញា មិនមែនភស្តុតាងចុងក្រោយ។

## 9. Supplier fulfillment security flow (គោលដៅ)

```mermaid
sequenceDiagram
  participant Q as FulfillOrderJob
  participant D as MySQL
  participant S as Supplier
  Q->>Q: Lock តាម order (WithoutOverlapping)
  Q->>D: Row lock, paid ទៅ processing
  Q->>D: Claim supplier + រក្សាទុក key
  Q->>D: អាន key ដែលបានរក្សាទុកឡើងវិញ
  Q->>S: បញ្ជាទិញជាមួយ key នោះ
  S-->>Q: Supplier order ID
  Q->>S: សួរ status
  Q->>D: Row lock, completed ឬ manual_review
```

ជំហានទី 1 និងទី 4 ខ្វះនៅ `af7be89` សម្រាប់ Limblox ហើយមានក្នុង PR #31។

Commit `1a8bb17` ក្នុង PR #31 បន្ថែម (🔍 តេស្តរួច **មិនទាន់ review ឯករាជ្យ**)៖
- `claim()` ពិនិត្យ status ឡើងវិញក្រោម row lock សម្រាប់គ្រប់ supplier ហើយដោះ lock មុន HTTP request (M1)។
- ការផ្ញើម្តងទៀតកំណត់ `failure_reason = delivery_unclear` រហូតដល់ផ្ញើជោគជ័យ។ `releaseClaim()` លុប claim តែពេល supplier ត្រូវគ្នា, `fulfillment_ref` ទទេ និង `failure_reason` ទទេ (D-2)។
- `saveOutcome()` មិនដែលជំនួស delivery ផ្សេង ហើយ alert admin ពេល order អាចត្រូវបានផ្ញើ 2 ដង។
- Gift card ដែល Topix បដិសេធរួចរាយការណ៍ថាបានផ្ញើ៖ ផ្ញើ reference ដដែលដើម្បីយក code (D-1)។ ការមិនទិញកាតទី 2 អាស្រ័យលើ `409` របស់ Topix ដែល **មិនទាន់ផ្ទៀង** (Q13)។
- Limblox `delivery_unclear`: រក្សាទុក `manual_review` → `GET /orders/{id}` ម្តង → ជូនដំណឹង admin (L1)។
- Topix webhook លើ order របស់ supplier ផ្សេង → 404 (WH-08)។

**ចន្លោះនៅសល់:** order ជាប់ ឬ alert បាត់ (M2, D-5), ការទទួលក្រោយ admin បញ្ចប់ដោយដៃ (D-3), `408`/`409`/`425` (D-4), ការបង់ QR 2 ដង (L5)។

## 10. Environment សម្រាប់ development (PR #35 មិនទាន់ merge)

```mermaid
flowchart LR
  H["127.0.0.1: 80, 5173"] --> N["nginx (គ្មាន default route)"]
  subgraph app["app network (internal, គ្មាន internet)"]
    P["php"]
    Q["queue"]
    S["scheduler"]
    V["node (Vite)"]
    D[("MySQL: topupkh_mock")]
    R[("Redis")]
  end
  N --> P
  N --> V
  P --> D
  P --> R
  Q --> D
  Q --> R
  S --> D
```

| | Mode mock (លំនាំដើម) | Mode live |
|---|---|---|
| ចាប់ផ្តើម | `docker compose up -d` | ឯកសារ `docker-compose.live.yml` និង `SERVICE_MODE=live` |
| Setting | `.env.example` និង driver mock; គ្មាន key | `backend/.env` |
| ប្រាក់ពិត | មិនអាច | **បាទ** |
| Internet | បិទ | បើក |
| Database | ដាច់ | Volume ចាស់, MySQL root, Redis គ្មាន password |

App ខ្លួនឯងក៏បដិសេធមិនចាប់ផ្តើម បើ mode mock មាន driver ពិត។ ក្រៅ production, `SERVICE_MODE` ទទេ = mock។ Production មិនត្រូវការ setting នេះទេ។

**តេស្តរួម (28 ធ្នូ 2026, local):** លំហូរក្នុងផ្នែក 9 (ដោយ supplier ក្លែង) និង mode mock ដំណើរការជាមួយគ្នាលើ tree `40e39139b04787a8b130c8c80412b1023e8c35a8` (PR #30, #35, #31)។ គ្មាន container ណាចេញទៅ internet បាន។ GitHub CI លើ tree នេះមិនទាន់ run, mode live មិនទាន់សាក និង PR #31 មិនទាន់ review ឯករាជ្យ។
