# LIMBLOX_INTEGRATION_SPEC.md

**Project:** PiphopTop  
**Document type:** Provider integration / replacement specification  
**Version:** 1.1.0  
**Status:** Draft — analysis and planning only  
**Target AI:** Gemini  
**Product scope:** Roblox Robux only for this integration

---

## 1. Purpose

This document instructs Gemini to analyze and plan the integration of the **Limblox Developer API** into the existing PiphopTop project for Roblox Robux orders.

PiphopTop already has a working game-top-up flow. The existing application can process successful payments, and customers can receive their purchased game diamonds. Do not rebuild or damage this working functionality.

For Roblox, the project currently uses a provider/API referred to by the project owner as **Topix**. The project owner wants to use a **Limblox API key** for Roblox Robux fulfillment instead.

The intended change is limited to the Roblox provider integration:

- Keep the existing customer-facing website and established purchase experience where practical.
- Keep the existing payment system and successful payment-verification flow.
- Keep existing game top-up and diamond fulfillment behavior unchanged.
- Analyze the current Roblox/Topix integration.
- Plan how Roblox Robux orders can use Limblox instead of Topix.
- Do not assume that Topix and Limblox have compatible APIs.
- Do not change other games or their providers.

**Important:** The project owner has not supplied a repository snapshot, current Topix API specification, or Limblox credentials in this document. Inspect the actual repository and official provider documentation before making technical decisions.

---

## 2. Current Project Context

The project owner reports the following current state:

| Area | Current reported state |
|---|---|
| Project | PiphopTop |
| Existing game top-up | Working |
| Existing payment flow | Working |
| Existing diamond delivery | Working |
| Roblox provider | Currently uses Topix |
| Desired Roblox provider | Limblox |
| Payment method | Existing payment flow; KHQR/Bakong if already configured |
| Roblox product scope | Robux only |
| Desired Roblox fulfillment | Automatic, only if supported and permitted |
| Requested work now | Analyze and document; do not code yet |

Treat these as owner-provided context, not proof of how the repository is implemented. Verify the actual implementation before proposing changes.

### Critical preservation requirement

Do not refactor, replace, rename, or otherwise modify the working diamond top-up workflow unless the project owner separately approves that work.

The integration must be isolated so that changing the Roblox provider does not affect other games.

---

## 3. Main Objective

Replace or migrate the **Roblox-specific Topix fulfillment integration** to a **Limblox fulfillment integration**, while preserving the existing PiphopTop order and payment lifecycle.

Desired high-level flow:

1. Customer selects a Roblox Robux product/package.
2. Customer provides the required Roblox account identifier.
3. PiphopTop creates an order using its existing order system where suitable.
4. Customer pays through the existing payment flow.
5. The backend verifies payment using the existing trusted server-side verification process.
6. Only after verified payment, the backend submits a Robux fulfillment request to Limblox using the documented API.
7. PiphopTop tracks the Limblox order and fulfillment result.
8. PiphopTop updates the customer order status and displays the result.
9. PiphopTop sends existing or configured notifications, if applicable.

Do not submit a Robux delivery request before payment is verified.

Do not claim delivery succeeded until Limblox provides a verifiable successful result according to its official documentation.

---

## 4. Required Documentation Sources

Read the complete, current official Limblox documentation before designing the integration:

- Reseller guide: https://limblox.com/resellers
- API reference: https://limblox.com/api

Inspect the current PiphopTop repository to discover:

- Existing Roblox product and package implementation.
- Existing Topix service/client/controller/job/webhook implementation.
- Existing order and payment lifecycle.
- Existing database tables, columns, constraints, and relationships.
- Existing game provider abstraction, if any.
- Existing diamond fulfillment implementation.
- Existing environment/configuration conventions.
- Existing tests and deployment configuration.

Use official documentation and repository code as the sources of truth.

Do not infer API paths, payloads, response fields, event names, signature algorithms, or supported delivery methods from search snippets or examples alone. Verify each against the current official documentation.

If documentation is inaccessible or ambiguous, record the gap as an unresolved question. Do not invent an answer.

---

## 5. Provider Migration Scope

### In scope

- Roblox Robux fulfillment only.
- Limblox API authentication and configuration.
- Limblox balance/quote/order/status capabilities, if documented.
- Limblox webhook integration, if documented.
- Roblox-specific provider service and configuration.
- Roblox-specific order mapping and fulfillment tracking.
- Error handling, retry safety, and logging.
- Tests using mocks or an official sandbox, if available.
- Migration plan from the current Topix Roblox integration.

### Out of scope

- Rebuilding the PiphopTop website.
- Rebuilding login, registration, or customer accounts.
- Rebuilding KHQR/Bakong payment integration.
- Rebuilding the existing order system unless a necessary, approved change is identified.
- Changing other games' providers.
- Changing existing diamond delivery.
- Adding unrelated games or digital products.
- Building a Discord bot.
- Exposing provider API credentials to the frontend.
- Using browser automation, Roblox cookies, account passwords, or other unauthorized access methods.
- Assuming a third-party API is officially endorsed by Roblox.

---

## 6. Limblox Capabilities to Investigate

Study and report whether the official Limblox API currently supports each capability below.

| Capability | Investigation required |
|---|---|
| API authentication | Header format, key format, key scopes |
| Account balance | Endpoint, response, currency/units |
| Price quote | Supported quantities, price, expiry |
| Instant Transfer | Eligibility, inputs, limitations, status |
| Group Payout | Eligibility, requirements, delivery time |
| Gamepass | Whether offered, customer requirements, workflow |
| Order creation | Exact endpoint, request and response |
| Order lookup | Exact endpoint and status model |
| Webhooks | Event types, delivery behavior, signature verification |
| Idempotency | Supported header/key behavior and retention |
| Rate limits | Limits and rate-limit response |
| Errors | Error codes and retry guidance |
| Refund/cancellation | Whether supported and applicable conditions |
| Testing | Sandbox/test key availability and safe test behavior |

Do not assume all listed methods are available. Mark each as:

- **Verified supported**
- **Verified unsupported**
- **Not documented / unresolved**
- **Requires provider confirmation**

### Delivery-method decision

Recommend a delivery method only after checking:

1. Limblox's current documentation and reseller terms.
2. The exact customer requirements.
3. Availability for the project owner's market and account.
4. Applicable Roblox terms and platform restrictions.
5. Whether the method can be safely integrated through the documented API.

Limblox is a third-party provider. Do not describe it as an official Roblox API or imply that Roblox endorses it. API availability alone does not establish that a resale or fulfillment method is permitted by Roblox.

---

## 7. Required Architecture

First inspect whether PiphopTop already has a provider abstraction. Reuse the existing architecture if it is suitable.

If the codebase has no suitable abstraction, propose a minimal Roblox-specific provider boundary. Do not introduce unnecessary architectural complexity.

A possible conceptual design is:

```text
Customer / React Frontend
        |
        v
Existing PiphopTop API
        |
        v
Existing Order Management
        |
        v
Existing Payment Verification
        |
        | payment verified
        v
Roblox Fulfillment Orchestrator
        |
        v
Limblox Provider Client
        |
        v
Limblox API
        |
        v
Provider order status / verified webhook
        |
        v
Existing Order Status + Customer Notification
```

The existing game diamond fulfillment path must remain separate and unchanged.

### Suggested separation

- Existing payment service: remains the source of truth for payment verification.
- Roblox fulfillment service: coordinates Roblox delivery only.
- Limblox API client: handles HTTP authentication, requests, and response parsing.
- Roblox provider mapping: maps internal orders to provider requests and provider statuses to internal statuses.
- Webhook handler: verifies and processes documented Limblox events.
- Queue jobs: perform provider requests and safe status checks where appropriate.

These are conceptual responsibilities, not instructions to create duplicate classes. Reuse existing project services when possible.

---

## 8. Configuration and Secret Management

Plan backend-only configuration using the repository's existing Laravel conventions.

Possible environment variable names (confirm naming conventions before implementation):

```env
LIMBLOX_BASE_URL=
LIMBLOX_API_KEY=
LIMBLOX_WEBHOOK_SECRET=
```

Requirements:

1. Never place the Limblox API key in React/Vite environment variables.
2. Never return the API key in an API response.
3. Never commit credentials to Git.
4. Never paste real credentials into Gemini prompts, Markdown files, screenshots, or logs.
5. Keep secrets in server-side environment configuration or the project's approved secret manager.
6. Use separate test and production credentials if Limblox provides them.
7. Apply least-privilege API scopes where supported.
8. Configure provider spending limits where supported.
9. Redact authorization headers and secrets from logs.
10. Do not request or require the user's Roblox password or session cookie.

The documentation must not contain real API keys or webhook secrets.

---

## 9. Payment and Fulfillment Rules

Preserve the existing PiphopTop payment implementation.

The backend must verify payment using the existing trusted payment-provider process. Never trust a frontend flag, screenshot, or customer-submitted claim as proof of payment.

Recommended logical sequence:

```text
ORDER_CREATED
    |
    v
WAITING_FOR_PAYMENT
    |
    | verified payment
    v
PAYMENT_CONFIRMED
    |
    v
FULFILLMENT_QUEUED
    |
    v
SUBMIT_TO_LIMBLOX
    |
    v
WAITING_FOR_PROVIDER
    |
    +------> FULFILLED
    |
    +------> FAILED / NEEDS_REVIEW
```

This is a conceptual workflow. Map it to the existing project's actual statuses instead of introducing duplicate or conflicting status systems.

Important rules:

- A failed or expired payment must not trigger fulfillment.
- A duplicate payment callback must not create duplicate Robux delivery.
- A timeout after submitting an order must be treated as an uncertain result until checked with Limblox.
- Do not blindly retry an order-creation request if the first request may have succeeded.
- Use documented idempotency support where available.
- Persist the Limblox order ID and relevant non-secret provider references.
- Reconcile uncertain provider states using documented order lookup/status endpoints.
- Mark fulfillment complete only after verifiable provider confirmation.
- If delivery fails or the result is uncertain, preserve the payment record and route the order to safe retry or manual review according to documented rules.
- Never automatically issue a second delivery merely because a webhook was delayed.

---

## 10. Data and Database Review

Do not create or modify database tables until the existing schema has been inspected.

Identify how the current application stores:

- Game and product identifiers.
- Roblox packages and quantities.
- Customer Roblox username/user ID.
- Internal order IDs.
- Payment references and status.
- Existing Topix provider references.
- Provider order status.
- Fulfillment attempts and errors.
- Webhook event IDs and processing status.

Then propose the smallest safe schema change.

Potential requirements, only if not already supported:

- Store the provider name for each Roblox fulfillment.
- Store the external provider order ID.
- Store the requested Robux quantity.
- Store the quote/price snapshot needed to reconcile the order.
- Store fulfillment status and timestamps.
- Store retry/attempt information.
- Store webhook event identifiers for duplicate-event protection.

Do not store API keys, webhook secrets, Roblox passwords, or session cookies in ordinary database columns.

If existing Topix fields are provider-specific, propose a safe migration strategy. Do not delete historical Topix order records or break the ability to view old orders.

---

## 11. Failure Handling and Observability

Analyze and document behavior for:

- Invalid API key.
- Insufficient Limblox balance.
- Invalid or unsupported quantity.
- Invalid Roblox account identifier.
- Quote expired or price changed.
- Provider timeout.
- Provider rate limit.
- Provider server error.
- Rejected order.
- Pending delivery.
- Failed delivery.
- Invalid webhook signature.
- Duplicate webhook event.
- Out-of-order webhook event.
- Payment verified but provider request outcome unknown.

Requirements:

- Use structured, redacted logs.
- Keep internal order ID and external provider order ID correlated.
- Avoid logging credentials or sensitive customer data.
- Provide an admin-visible failure/review state if the existing admin system supports it.
- Retry only when safe and consistent with provider documentation.
- Alert administrators for unresolved paid orders.

---

## 12. Security and Compliance Review

Before implementation, document:

- Limblox reseller terms and account requirements.
- Whether the intended use and resale model is permitted by Limblox.
- Whether the chosen fulfillment method is compatible with applicable Roblox rules.
- Market/region availability and restrictions.
- Customer data requirements.
- API key scopes and spending limits.
- Webhook authentication and replay protection.
- Payment verification and duplicate-payment protection.
- Refund, dispute, and failed-delivery handling.

Do not bypass Roblox security or platform restrictions. Do not automate Roblox website login or use customer credentials unless a documented, authorized method explicitly requires and permits it; the default requirement is not to collect such credentials.

If legal, policy, or provider permission is unclear, mark it as a blocker and request confirmation. Do not present uncertainty as approval.

---

## 13. Testing Plan

Inspect the current test framework and conventions before proposing tests.

At minimum, plan tests for:

### Regression protection

- Existing game product listing still works.
- Existing game order creation still works.
- Existing KHQR payment flow still works.
- Existing diamond delivery still works.
- Other game providers are unaffected.
- Existing historical Topix Roblox orders remain readable.

### Roblox/Limblox integration

- API authentication success/failure.
- Balance and quote behavior, if supported.
- Valid and invalid order requests.
- Provider timeout and uncertain outcome.
- Provider insufficient balance.
- Provider pending/success/failure status.
- Webhook signature success/failure.
- Duplicate webhook event.
- Duplicate fulfillment job.
- Duplicate payment callback.
- Safe retry and reconciliation.
- API credentials are not exposed to frontend or logs.

Use mocked provider responses or an official sandbox/test environment if available. Do not spend real Limblox balance during automated tests.

---

## 14. Migration Plan from Topix to Limblox

Create a staged migration plan:

1. Map the existing Roblox/Topix code path.
2. Identify shared code used by other games.
3. Identify provider-specific database fields and historical records.
4. Document differences between Topix and Limblox APIs.
5. Confirm Limblox account, permissions, balance, and test facilities.
6. Implement and test Limblox integration in isolation only after approval.
7. Add a controlled configuration/provider switch for Roblox only, if compatible with the existing architecture.
8. Test Roblox orders end-to-end in a safe test environment.
9. Run regression tests for existing games, payments, and diamond delivery.
10. Deploy behind a controlled rollout or feature flag if the project supports it.
11. Monitor paid orders and provider outcomes.
12. Retain historical Topix records and a rollback plan.

Do not remove Topix code or credentials until the owner approves the migration and historical-order requirements have been addressed.

Do not route live orders to Limblox until test results and compliance/provider checks have been approved.

---

## 15. Required Deliverables from Gemini

Create or update these project documents after inspecting the repository:

1. `docs/integrations/limblox/01-current-roblox-topix-analysis.md`
2. `docs/integrations/limblox/02-limblox-api-capability-matrix.md`
3. `docs/integrations/limblox/03-limblox-api-specification.md`
4. `docs/integrations/limblox/04-roblox-fulfillment-architecture.md`
5. `docs/integrations/limblox/05-payment-to-fulfillment-workflow.md`
6. `docs/integrations/limblox/06-database-impact-analysis.md`
7. `docs/integrations/limblox/07-security-and-compliance-review.md`
8. `docs/integrations/limblox/08-testing-and-regression-plan.md`
9. `docs/integrations/limblox/09-topix-to-limblox-migration-plan.md`
10. `docs/integrations/limblox/10-unresolved-questions-and-risks.md`

For every significant finding, label it:

- **Verified from repository**
- **Verified from official Limblox documentation**
- **Owner-provided context**
- **Assumption**
- **Unresolved / requires provider confirmation**

Include exact official documentation references for API claims. Do not copy secrets into the documents.

---

## 16. Gemini Working Instructions and Approval Gate

Act as a senior software architect and integration engineer.

Work in this order:

### Stage A — Inspect

- Inspect the repository structure.
- Read the existing project instructions and documentation.
- Trace the working game diamond purchase/payment/delivery flow.
- Trace the current Roblox/Topix integration.
- Identify shared modules and regression risks.

### Stage B — Research

- Read the current official Limblox reseller guide and API reference.
- Build a capability matrix from documented facts.
- Identify the exact API calls needed for the intended Roblox flow.
- Record unsupported or unclear capabilities.
- Review provider and platform policy risks.

### Stage C — Design

- Propose the smallest safe Roblox-only provider change.
- Preserve the existing payment flow.
- Preserve all non-Roblox game integrations and diamond delivery.
- Define status mapping, idempotency, webhook handling, retries, and reconciliation.
- Propose only necessary database changes.

### Stage D — Report

- Produce all required documentation.
- List files and code areas that would need changes later.
- List blockers, assumptions, and questions.
- Provide a test and migration plan.

### STOP — DO NOT IMPLEMENT

At the end of Stage D:

- Do not edit application source code.
- Do not change database migrations.
- Do not change `.env` or credentials.
- Do not create or use a live Limblox API key.
- Do not make paid provider requests.
- Do not remove or disable Topix.
- Do not change payment, diamond delivery, or other games.

Present the analysis and wait for explicit approval from the project owner before implementation.

---

## 17. Definition of Success

The planned integration is acceptable only if it can achieve all of the following after a separately approved implementation:

1. Roblox Robux orders use the verified Limblox integration.
2. Existing payment verification remains the source of truth.
3. Robux fulfillment starts only after verified payment.
4. Provider order status is tracked reliably.
5. Duplicate callbacks and retries cannot cause duplicate delivery.
6. Paid but unresolved orders can be reconciled safely.
7. API credentials remain server-side.
8. Existing game diamond delivery continues working unchanged.
9. Other game providers remain unaffected.
10. Historical Topix Roblox orders remain accessible.
11. The selected delivery method has passed the required provider and platform-policy review.

**Final instruction:** Analyze first, document thoroughly, preserve existing working functionality, and wait for approval before coding.
