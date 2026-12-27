# 07 Security and compliance review

Status: draft, analysis only. Nothing in this document is implemented.

Date: 27 December 2026. Repository: `main` at `c402004`. Limblox documentation read on 27 December 2026.

This document answers sections 8 and 12 of the owner's specification (`Docs/LIMBLOX_INTEGRATION_SPEC.md`). It collects facts and open questions. It is not legal advice, and it gives no permission for anything.

## Summary

- **Six points block the start** (section 1). The most important one: the Community Standards of Roblox name third-party services for buying and selling Robux as a reason for action against an account (B-1).
- That text does not name Limblox. The same question exists for Robux Send through Topix today. A change of the supplier does not create this question, and it does not solve it.
- The website of Limblox invites shops to resell. Its terms say nothing about resale, about the API or about Cambodia. So we need a written answer (B-2).
- Instant Transfer works because sellers give Limblox access to their Roblox accounts: a session cookie and a 2-step key. Our shop never sees or asks for such data. The owner must decide whether a supplier may work this way (B-6).
- The technical side has no blocker. The key stays on the server, it gets only two scopes and a spending cap, and every webhook is checked before it is read.
- Double payment and double delivery are already protected today. The design keeps every one of these protections and adds a fixed key for each order.
- The money at Limblox is prepaid, and the operator publishes no legal name. So the balance should stay small.

## 1. Blockers

Nothing goes live before each of these points has an answer and the owner has decided. The full list of questions is in [10](10-unresolved-questions-and-risks.md).

| Number | What is unclear | What would clear it | Who |
|---|---|---|---|
| B-1 | Roblox names third-party services for buying and selling Robux as a reason for moderation (section 2). | An answer from Roblox, or from a lawyer who has read the Terms of Use of Roblox (R-1, R-2). If there is no clear answer, the owner decides about the remaining risk in writing (O-10). | Owner, lawyer |
| B-2 | There is no written permission for a shop in Cambodia, and no published legal name, address or registration number (section 4). | A written answer from Limblox to L-3 and L-17. | Owner asks Limblox |
| B-3 | On the reading day, the stock for Instant Transfer was 2,450 Robux. Our largest package has 5000. | An answer to L-2, and a decision about the package sizes (O-3). | Owner |
| B-4 | There is no Limblox account, no key and no balance. The balance can only be filled with crypto or a Limblox gift card. | A decision about the top-up (O-5), and an answer about the law in Cambodia (R-3). | Owner, lawyer |
| B-5 | Instant Transfer costs the same as Topix today. | A decision whether the move is still wanted (O-4). | Owner |
| B-6 | Instant Transfer depends on session cookies and 2-step keys of sellers (section 3). | An answer to L-24, and a decision of the owner (O-10). | Owner |

## 2. The rules of Roblox

### 2.1 What the pages of Roblox say

The Community Standards (Roblox page, https://about.roblox.com/community-standards) have a list about fraud:

> Roblox takes fraud on the platform and in the virtual economy seriously, and the misuse of payment systems or Robux may result in moderation, including:

> Using third-party services to buy, sell, trade, or give away Robux. This does not apply to Roblox gift cards.

> Using the group payout system in a fraudulent or misleading manner, including:

> To distribute funds for anything other than compensation for collaborative content development

The guide for young people (Roblox page, https://about.roblox.com/youth-guide-to-community-standards) says:

> It’s also not okay to buy, sell, or trade Robux or Roblox items outside of Roblox.

An announcement about Robux transfers (Roblox page, https://devforum.roblox.com/t/update-on-roblox-plus-transfers-and-community-gifting/4637912) says:

> Transfers are designed for personal gifting of Robux. As such, they are not DevEx-eligible.

An announcement about the Terms of Use from January 2024 (Roblox page, https://devforum.roblox.com/t/updates-to-the-roblox-terms-of-use-january-2024/2795905) says:

> Transfers of Accounts are permitted in certain circumstances, however these circumstances do not permit the sale of Robux or Virtual Content outside the Services.

### 2.2 What this means for the plan

- Limblox says that its deliveries "move through Roblox's own group payouts, transfers and gamepass sales" (https://limblox.com/help/is-limblox-safe). Label: `Verified from official Limblox documentation`.
- Instant Transfer uses the transfer, which Roblox describes for personal gifts. A group payout uses the payout of a group, which Roblox describes for people who build content together. So **neither of the two methods is free of questions**.
- Is it permitted to buy Robux this way and to sell them? What can happen to the account of a customer who receives them? Label: `Unresolved / requires provider confirmation` (R-1, R-2).
- The Terms of Use of Roblox could not be read for this review, because that website refuses automated reading. A person must open them in a browser before the decision: https://en.help.roblox.com/hc/en-us/articles/115004647846-Roblox-Terms-of-Use

### 2.3 The same question exists for Topix today

The text of Roblox speaks about third-party services in general. Our Robux Send through Topix raises the same question. The project already has this point on its list of launch blockers: "Check that we may resell Roblox gift cards and Robux in Cambodia" (`Docs/PRD-Phase3-Roblox.md:122`). It is still open. Label: `Verified from repository`.

### 2.4 Gift cards and the partner of Roblox

The text of Roblox makes an exception for Roblox gift cards. It does not say who may resell them.

A sponsored article of 15 December 2026 says that Robux can be bought through Codashop in Cambodia and seven other countries (https://www.pocketgamer.biz/coda-partners-with-roblox-to-expand-localised-robux-purchases-across-southeast-asia/). Whether a small shop can take part in this or a similar programme is unknown (R-4). Label: `Unresolved / requires provider confirmation`.

## 3. How Limblox gets its Robux

All quotes in this section have the label `Verified from official Limblox documentation`.

| Method | What a seller gives to Limblox | Place |
|---|---|---|
| Instant Transfer and Gamepass | "Setup connects your Roblox account once in Chrome on a computer, with its session cookie and Auto 2FA." | https://limblox.com/sell/selling-lifecycle |
| Group payout | "Setup has you invite our payout account to it with a role: no cookie, no password, no Auto 2FA." | https://limblox.com/sell/selling-lifecycle |

The privacy policy (https://limblox.com/policy) explains what happens with this access:

> Sellers who connect an account give us a Roblox session cookie and, if they enable Auto 2FA, its secret. We use these credentials to check seller access, sync stock, and perform the delivery or payout steps that need Roblox access.

The same policy names a storage service "for screenshots our system takes when a Roblox step fails". This can mean that a program works on pages of Roblox with the account of a seller. Limblox does not say so directly. Label: `Unresolved / requires provider confirmation` (L-24).

**What our shop does.** We never ask a customer for a password, a cookie or a 2-step code. The order form takes only the game, the package, the username and the confirmation of the age (`backend/app/Http/Requests/CreateOrderRequest.php:18-33`). Limblox gets only the public number of the account and the amount. Label: `Verified from repository`.

**What the owner's specification says.** Section 5 puts this out of scope: "Using browser automation, Roblox cookies, account passwords, or other unauthorized access methods." Section 12 adds: "Do not bypass Roblox security or platform restrictions." Label: `Owner-provided context`.

**The decision.** These two rules were written for our own integration. We follow them. Whether they also count for the methods of a supplier is a decision of the owner (O-10). A group payout would avoid the cookies, but it has other problems: the customer must be a member of a group for days, and Roblox describes group payouts for other purposes (section 2.1).

## 4. The terms of Limblox

All quotes in this table have the label `Verified from official Limblox documentation`. The last column is our reading and no legal advice.

| Topic | What the page says | What it means for us |
|---|---|---|
| Resale | "Your server orders their Robux from Limblox in one call, paid from your balance at live wholesale rates." (https://limblox.com/resellers) | The website invites shops. The terms do not have the words resale, reseller or API. Which of the two counts is open (L-3). |
| Approval of a shop | "Anyone can create a key, top up and order." (https://limblox.com/llms.txt) | No check of the shop is described. But the API can be closed for an account, and the reason is not explained (L-23). |
| Age | "You must be at least 18 years old to use Limblox." (https://limblox.com/terms) | The owner of the account must be 18. Whether this counts for our customers too is open (L-18). |
| End of an account | "We may terminate or suspend your account immediately, without notice or liability, for any reason, including if you violate these Terms." (https://limblox.com/terms) | Our prepaid balance could be blocked at any time (L-10). |
| Refund | "A marketplace order qualifies for a refund on one condition: you paid and fulfillment cannot complete." (https://limblox.com/terms) | A wrong recipient is no reason for a refund. The money goes to the Limblox balance and not back to us. |
| Time for a refund | "A refund can be claimed for 30 days after it becomes available." (https://limblox.com/terms) | Somebody must look at failed orders in time. |
| Liability | "In no event will Limblox, or its directors, employees, partners, agents, suppliers, or affiliates, be liable for any indirect, incidental, special, consequential, or punitive damages" (https://limblox.com/terms) | We carry the loss when a customer has a problem later (L-19). |
| Law | "These Terms are governed by and construed in accordance with the laws of Sweden, without regard to its conflict of law rules." (https://limblox.com/terms) | A dispute would follow the law of Sweden. |
| Changes | "If a revision is significant, we will try to provide at least 30 days' notice before new terms take effect." (https://limblox.com/terms) | The terms were last changed on 23 December 2026. We must read them again before the start. |

Three things are missing on the pages that we read:

- the legal name, the address and the registration number of the operator (L-17),
- a list of countries that are allowed or excluded. No page names Cambodia (L-3),
- a statement about the rule of Roblox from section 2.1 (L-19).

Label for these three points: `Unresolved / requires provider confirmation`.

## 5. The ten rules for secrets (section 8 of the specification)

The column `Today` has the label `Verified from repository`. The column `Plan for Limblox` is a proposal.

| # | Rule | Today | Plan for Limblox |
|---|---|---|---|
| 1 | No key in the frontend | The pages read two settings only: the address of our API (`frontend/src/api/client.js:26`) and the support link (`frontend/src/pages/Checkout/SupportNote.jsx:10`) | No name that starts with `VITE_` ever gets a key |
| 2 | No key in an answer of our API | Only `SupplierClient` reads the keys of suppliers, right before a request (`backend/app/Services/Supplier/SupplierClient.php:268-276`) | The same, with a test |
| 3 | No key in Git | `.env` files are ignored (`.gitignore:1-4`). GitHub fails on tracked `.env` files and on filled keys in the example files (`.github/workflows/guard.yml:34-57`) | The example files get empty lines, such as `LIMBLOX_API_KEY=` |
| 4 | No key in prompts, documents, pictures or logs | The documents use placeholders | The owner types the key into the settings file and nowhere else |
| 5 | Keys only in the settings of the server | All supplier keys come from `backend/config/services.php:58-85` | The same place |
| 6 | Separate keys for test and production | Topix has no test mode | Limblox has sandbox keys and live keys. Section 6.4 has the rules |
| 7 | Only the rights that are needed | Depends on the supplier | Two scopes: `orders.read` and `orders.write` |
| 8 | A spending limit | Topix has none in our code | Every Limblox key has a cap for 24 hours. Section 6.3 |
| 9 | No secret in the log | The client never logs headers and hides the key in error texts (`backend/app/Services/Supplier/SupplierClient.php:244-252`) | The same. Section 9.4 names one trap |
| 10 | Never ask for a Roblox password or cookie | We ask for the username only | The same. Limblox does not need more either |

## 6. The key

### 6.1 Facts

All quotes come from the guide (https://limblox.com/api). Label: `Verified from official Limblox documentation`.

- "Live keys start with `sk_` and Sandbox keys with `lmbx_test_`."
- "The secret appears only once. Keep it on your server in an environment variable or a secrets manager."
- "Only `orders.write` and `gift_cards.write` spend your balance, and no key can withdraw it."
- "Keys can expire after 30 days, 90 days or a year, or never."
- "Requests with wrong keys are also limited per IP address."

So a thief with our key could not take the balance out, but could order Robux with it, up to the spending cap.

### 6.2 Scopes

The key gets `orders.read` and `orders.write`, and nothing else. The first one is for quotes, the balance and the order status. The second one is for buying. The guide says: "Smart orders need only `orders.write`. Add `orders.read` to get quotes and track orders." Label: `Verified from official Limblox documentation`.

The webhook endpoint is created by hand on the Developer page of Limblox. So the key does not need `webhooks.write`.

### 6.3 The spending cap

> Each key can spend up to 100 USD in any 24 hours, and `GET /balance` shows how much of that is left. Set your own cap, from 1 to 10,000 USD, when you create or edit the key.

Place: guide, section "Get an API key". Label: `Verified from official Limblox documentation`.

- At 7.50 USD for 1,000 Robux, 100 USD are about 13,300 Robux in 24 hours. Label: `Assumption` (own calculation).
- Proposal: a cap of 5 USD for the first test order, and then the normal 100 USD. Raise it only when real sales need it.
- Our server checks the rest of the cap before the customer pays. So a cap that is too low stops the sale, but it never leaves a paid order without a delivery because of a known limit.

### 6.4 Test and production

A sandbox key answers with invented successful orders. If somebody used it by mistake, customers would pay and get nothing. So the design has four guards:

| Situation | What the server does |
|---|---|
| Sandbox key in production, or together with real payments | Refuses before the payment |
| Live key, and the order was paid through the mock payment | Refuses, as Topix does today (`backend/app/Services/Suppliers/TopixSupplierDriver.php:120-126`) |
| Live key, and `ROBLOX_LOOKUP_DRIVER=mock` | Refuses, because the mock invents the user ID (`backend/app/Services/Games/Lookup/MockRobloxDriver.php:29`) and real Robux would go to a stranger |
| No key | Answers 503 before the payment, and the admin gets an alert (`backend/app/Services/Supplier/SupplierClient.php:86-103`) |

The facts about our code have the label `Verified from repository`. The guards themselves are a proposal.

### 6.5 The Limblox account

The person who can sign in to the Limblox account can do more than the key: that person can pay out the balance. The page about fees says: "Your balance leaves Limblox as crypto, sent to an address you give, with a 0% Limblox withdrawal fee." (https://limblox.com/fees). So the account needs a strong password and the two-step sign-in that the privacy policy mentions. Label: `Verified from official Limblox documentation`.

### 6.6 What to do when a key leaks

1. Revoke the key on the Developer page of Limblox. "Revoke a key on the same page; its next request is refused."
2. Pause the sale of Robux on `/admin/packages?game=roblox`.
3. Compare the orders at Limblox with our orders. Every order that we have not sent belongs to the thief.
4. Create a new key with the same two scopes and the same cap. Put it into the settings of the server and restart what uses them, as described in [09](09-topix-to-limblox-migration-plan.md).
5. Change the webhook secret too, if it was in the same place.
6. Open the sale again.

While the old key is revoked and the new one is not active, open orders cannot be checked. They wait and go to manual review after about 20 minutes. Nothing is sent twice.

## 7. Requests only from the server

- "Any request with browser headers (`Origin` or `Sec-Fetch-Site`) gets `403 Forbidden`, so a web page can't call it." (guide, section "Authentication"). So the browser of a customer cannot reach the API of Limblox, even with a key. Label: `Verified from official Limblox documentation`.
- Topix needs the opposite: it demands an `Origin` header. Our shared client adds it only for Topix (`backend/app/Services/Supplier/SupplierClient.php:273-276`). This must stay so, and a test must check it. Label: `Verified from repository`.
- The client never follows a redirect, because the key would travel to another server (`backend/app/Services/Supplier/SupplierClient.php:283-284`). Label: `Verified from repository`.
- Whether Limblox accepts requests from a server in Cambodia, and whether a key can be limited to one address, is not documented (L-11). Label: `Unresolved / requires provider confirmation`.

## 8. The webhook

### 8.1 Who sent it, and is it new?

The proposal for `POST /api/webhooks/limblox` checks every request in this order:

1. The limit of 300 requests per minute, as for the other two webhooks (`backend/routes/api.php:39-41`).
2. The three headers `webhook-id`, `webhook-timestamp` and `webhook-signature` are there.
3. The time is not older than 5 minutes. The guide says: "Reject timestamps more than 5 minutes old."
4. The signature is right. It is calculated over the raw body with the whole secret, and compared in constant time. An empty secret refuses everything.
5. Only now the body is read.
6. A test event (`"test": true`) gets a success answer, and nothing else happens.
7. The server asks Limblox for the real status with `GET /orders/{id}`.

The first four steps are the same as for Topix today (`backend/app/Services/Suppliers/TopixWebhookSignature.php:18-38`, `backend/app/Http/Requests/TopixWebhookRequest.php:14-27`). Label: `Verified from repository`.

**A trap.** Many libraries for this kind of webhook decode the part after `whsec_` first. Limblox does not: "Sign `{webhook-id}.{webhook-timestamp}.{raw body}` with your endpoint's whole signing secret, `whsec_` included". So no library is used, but a small class of our own. [08](08-testing-and-regression-plan.md) has an example with numbers. Label: `Verified from official Limblox documentation`.

### 8.2 What can a stranger do?

| Attack | Result |
|---|---|
| Send an invented event | The signature is wrong. The answer is 401, and nothing is read |
| Send a copied event again within 5 minutes | Our server asks Limblox for the status once more. No money and no Robux move |
| Send a copied event later | The time is too old. The answer is 401 |
| Send a real event with changed content | The signature is wrong |

An event alone never completes an order. This is the same rule as for payments: a webhook is only a reason to ask.

### 8.3 What is still open

- Does every retry of Limblox have a new timestamp? If not, a retry after 5 minutes would always be refused. The order is still finished, because the job asks by itself. Label: `Unresolved / requires provider confirmation` (L-5).
- "After rotation, verify new requests with the new secret and keep the previous one for in-flight requests during the 24-hour grace period." Our proposal keeps only one secret. During a change of the secret, some events can be refused, and the job finds the results. Label: `Verified from official Limblox documentation`.

## 9. Data

### 9.1 What Limblox gets from us

| Data | Sent? |
|---|---|
| Numeric Roblox user ID | Yes. It names the account that receives the Robux |
| Number of Robux and the highest price | Yes |
| Our order number, as `externalId` | Yes, so that a person can find the order later |
| Username, name, phone, e-mail, address of the customer | No |
| Payment data | No |
| `public_token` | Never. It opens the order like a password (`Docs/API-CONTRACT.md:123-128`) |

This table is a proposal. The user ID is public at Roblox, but it can belong to a young person. So we handle it as personal data and send it to nobody else.

### 9.2 What Limblox does with the data

All quotes come from https://limblox.com/policy. Label: `Verified from official Limblox documentation`.

- It keeps "Roblox user IDs, usernames, account and group details, balances, and the recipient of a purchase".
- It keeps orders "until the end of the seventh year after the calendar year in which the financial year ended".
- "Some of our providers, and Roblox, process data outside the EEA, including in the United States."
- "When an order completes, we may invite the buyer to review us on an independent review platform. For that invitation, we send the platform the Roblox username on the order, the buyer's email, the order reference, type, amount, and order link."

Whether the last point also happens for orders of a shop is open. The privacy text of our shop depends on the answer. Label: `Unresolved / requires provider confirmation` (L-20).

### 9.3 What everybody can see

Our order numbers can be guessed, so the public order page must not show anything secret (`Docs/API-CONTRACT.md:123-131`). Label: `Verified from repository`.

- The field `supplier_ref` is public after the delivery (`backend/app/Services/Orders/OrderService.php:169-172`). Label: `Verified from repository`.
- Limblox has order pages with the long order ID in the address. We do not know who can open them. Label: `Unresolved / requires provider confirmation` (L-9).
- So the proposal shows only the short reference to customers. The long ID stays in `fulfillment_ref`, which only admins see.
- The name of the supplier is never shown to customers. This rule exists already (`Docs/API-CONTRACT.md:130-131`).

### 9.4 Logs

- The log already contains the username and the public profile of every player check (`backend/app/Services/Games/PlayerLookupService.php:54` and `backend/app/Services/Games/PlayerLookupService.php:78`). This does not change with Limblox. Label: `Verified from repository`.
- The log of the web server has no headers and no body, and it hides the token of an order (`docker/nginx/production.conf:5-11`). Label: `Verified from repository`.
- Every log line about a Limblox order has our order number together with the Limblox reference. So both can be found from each other. This is a proposal.

**A trap.** The shared client removes our key from the error text of a supplier. The Limblox driver reads some errors itself, because it needs the exact reason. This path does not pass the existing filter. So the driver may only use known fields, such as `_tag` and `reason`, and never the whole answer. A test must check this.

## 10. No double payment and no double delivery

The rows without a remark exist today and stay as they are. Label for them: `Verified from repository`.

| # | Protection | Where |
|---|---|---|
| 1 | An order is only paid after a proof: an answer of the payment gateway or a valid signature. A webhook of AnajakPay is only a reason to ask the gateway | `backend/app/Services/Payment/PaymentConfirmationService.php:34`, `backend/app/Services/Payment/PaymentPollingService.php:118-130` |
| 2 | Two reports about one payment wait for each other, and the second one changes nothing | `backend/app/Services/Payment/PaymentConfirmationService.php:93-98` |
| 3 | The database accepts only one payment with the number of an order | `backend/database/migrations/2026_12_22_170400_create_transactions_table.php:18` |
| 4 | A customer who pays twice gets one delivery. The admin gets an alert about the second payment | `backend/app/Services/Payment/PaymentConfirmationService.php:204-214` |
| 5 | The delivery starts only for an order that is paid | `backend/app/Services/Orders/FulfillmentService.php:226-239` |
| 6 | The supplier and the request number are saved before the first request | `backend/app/Services/Supplier/SupplierClient.php:144-158` |
| 7 | An order that one supplier has got is never sent to another one | `backend/app/Services/Supplier/SmileOneService.php:67-70` |
| 8 | An unclear result goes to a person and not to a new try | `backend/app/Services/Orders/FulfillmentService.php:217-224` |
| 9 | **New for Limblox:** every order has one fixed `Idempotency-Key`. A repeat sends the same key and the same content | Proposal, see [05](05-payment-to-fulfillment-workflow.md) |
| 10 | **New for Limblox:** after the order is accepted, the job only asks and never orders | Proposal, see [05](05-payment-to-fulfillment-workflow.md) |

Limblox promises for number 9: "Nothing is charged again." (guide, section "Retries and idempotency"). Label: `Verified from official Limblox documentation`. How long Limblox remembers a key is not documented (L-1). Our repeats end after about 20 minutes, and then a person decides.

**One gap remains, and it exists today too:** an admin can deliver an unclear order in another way while the supplier is still sending it. Only the rule for admins helps here: ask the supplier first. The Telegram message and the admin page already say this for an unclear delivery. The steps are in [05](05-payment-to-fulfillment-workflow.md).

## 11. Refunds, disputes and failed deliveries

| Case | Money at Limblox | Money of the customer |
|---|---|---|
| Limblox cannot deliver | "Instant Transfer and Gamepass orders that can't be delivered are refunded to your balance automatically." (guide, section "Order statuses") | Our order goes to manual review. The admin delivers in another way or pays the customer back by hand |
| The automatic refund does not arrive | The refund can be claimed "within 30 days from the order's page" | As above. The admin writes down the open refund |
| The result is unclear (`payout_uncertain`) | Staff of Limblox checks it: "Don't place a replacement order." | The customer waits. Nobody pays back before the result is clear |
| Wrong recipient | No refund is described | The customer has seen the picture and the names of the account and has confirmed them before the payment. The page says that there is no refund for a wrong name (`frontend/src/locales/km.js:114`) |
| Roblox takes Robux back later | Not described (L-19) | Open. The owner needs a rule for this case |
| The shop ordered by mistake | Not described (L-21) | Our loss |

The quotes have the label `Verified from official Limblox documentation`. How fast a refund arrives and when it does not arrive is open: `Unresolved / requires provider confirmation` (L-8).

Our application cannot pay money back to a customer by itself. An admin does it by hand, today and with Limblox. Label: `Verified from repository`.

## 12. Risks for customers

- **Action against the account.** Roblox speaks of moderation (section 2.1). What this means for somebody who only receives Robux is open (R-2). When the answer is known, the owner decides whether the page must tell customers about it.
- **Young players.** Roblox writes: "we have lowered the minimum age for transfers without parental approval from 18 to 16 in most regions" (Roblox page, https://devforum.roblox.com/t/update-on-roblox-plus-transfers-and-community-gifting/4637912). Another page still says 18 (Roblox page, https://about.roblox.com/parental-controls). Our page asks for 18 years today (`frontend/src/locales/km.js:111`). The proposal keeps 18 until Limblox has answered L-4 and L-18.
- **Limits.** The page about parental controls names "A daily limit of 500 Robux max" and "A monthly limit of 1000 Robux max" (Roblox page, https://about.roblox.com/parental-controls). Limblox checks the recipient in its quote, so most customers would read about a limit before they pay. Which limit counts for whom is open. Label: `Unresolved / requires provider confirmation` (L-4).
- **Robux that wait.** For a transfer inside a game, Roblox writes: "The transfer is held while they complete age/parent checks; if not completed within 7 days, the transfer is canceled and reversed and Robux is returned to the sender." (Roblox page, https://devforum.roblox.com/t/disabling-cross-game-sales-of-passes-and-dev-products-and-introducing-the-transfers-api/4618396). Whether this can happen with Instant Transfer, and what status our order would then have, is open. Label: `Unresolved / requires provider confirmation` (L-4, L-7).

## 13. Market and region

- No page of Limblox names Cambodia. Label: `Unresolved / requires provider confirmation` (L-3).
- Roblox has different rules in different places: "Please note that certain regions continue to require parental approval for users under 18 due to local regulations." (Roblox page, same address as for young players above). Whether Cambodia is such a region is unknown (R-1).
- The balance is filled with crypto. "Limblox doesn't charge a card or PayPal itself." (https://limblox.com/help). Label: `Verified from official Limblox documentation`. Whether a business in Cambodia may pay this way must be answered by a local expert (R-3).

## 14. The nine points of section 12 of the specification

| Point | Answer in | State |
|---|---|---|
| Reseller terms and account requirements | Section 4 | Open, B-2 |
| Is the resale permitted by Limblox? | Section 4 | Open, B-2. The website invites shops, and the terms are silent |
| Does the method fit the rules of Roblox? | Sections 2 and 3 | Open, B-1 and B-6 |
| Market and region | Section 13 | Open, B-2 and R-3 |
| Customer data | Section 9 | Clear for our side. L-20 is open |
| Scopes and spending limits | Section 6 | Clear |
| Webhook: sender and repeated events | Section 8 | Clear. Details in L-5 |
| Payment check and double payments | Section 10 | Exists today and does not change |
| Refunds, disputes, failed deliveries | Section 11 | Partly open: L-8, L-10, L-19, L-21 |

## 15. Recommendations

1. Do not start the implementation for real customers before B-1, B-2 and B-6 have an answer and a decision.
2. Ask Limblox first. The questions are ready to copy in [10](10-unresolved-questions-and-risks.md).
3. A person opens the Terms of Use of Roblox and the terms of Limblox and reads them completely.
4. Keep the balance at Limblox small, for example enough for two or three days.
5. Turn on the two-step sign-in for the Limblox account, and write down who has access.
6. Optional: teach the check on GitHub the shape of Limblox keys. Today it only finds a filled key in the example files (`.github/workflows/guard.yml:56-57`). A key in any other file would pass. Label: `Verified from repository`.
