# SMART_INVENTORY_SYSTEM_SPEC.md

**Project:** TopUpKH / PiphopTopup\
**Status:** Draft --- requirements selected; repository and supplier
audit required before implementation\
**Suppliers:** Topix and LimbLox\
**Routing:** Manual-first\
**Alerts:** Admin Dashboard + Telegram Bot

## 1. Purpose

Specify a production-safe Smart Inventory System for TopUpKH.
Administrators must be able to monitor supplier availability, identify
stock problems, protect customers from purchasing unavailable packages,
and resolve issues from one admin interface.

This document is a specification for Gemini to review and turn into a
Claude Code implementation prompt.

**Audit disclaimer:** The repository and current supplier API
documentation have not been inspected while preparing this document.
Gemini/Claude Code must perform the audit in Phase 0. Do not assume
endpoint names, stock capabilities, database tables, or existing
architecture.

## 2. Confirmed decisions

  -----------------------------------------------------------------------
  Area                                Decision
  ----------------------------------- -----------------------------------
  Supplier monitoring                 Monitor both Topix and LimbLox

  Supplier routing                    Manual-first; admin approval
                                      required

  Alerts                              Admin Dashboard and Telegram Bot

  Customer protection                 Backend enforces package
                                      availability

  Credentials                         Supplier secrets remain
                                      backend-only

  Implementation                      Audit first; wait for explicit
                                      approval before coding
  -----------------------------------------------------------------------

Manual-first means the system may identify alternative suppliers, but an
authorized admin must select and approve the alternative before any
supplier order is submitted. Automatic failover is out of scope for the
initial release.

Dashboard alerts are the source of truth. Telegram is an additional
notification channel. A Telegram failure must not cause an alert to be
lost.

## 3. Business goals

The dashboard should let an administrator quickly understand:

1.  Which suppliers are operational?
2.  Which packages are available, low, out of stock, stale, or unknown?
3.  Which supplier API checks are failing?
4.  Which orders require attention?
5.  What action should the administrator take?
6.  Whether a suitable alternative supplier exists?
7.  Whether the customer website is correctly preventing unavailable
    purchases?

Prioritize correctness, operational clarity, security, and reliability
over decorative complexity.

## 4. Mandatory Phase 0 --- audit before implementation

Claude Code must inspect the actual repository and current documentation
before proposing code changes.

### 4.1 Frontend audit

Inspect: - React version, build tooling, Tailwind version and
configuration. - Existing routes, admin layout, navigation, pages, and
reusable components. - Existing Orders, Games, Packages, Roblox PIN, and
related admin features. - API client, authentication, authorization,
data fetching, and state management. - Existing UI libraries, tables,
forms, dialogs, notifications, and charts. - Loading, empty, error,
stale-data, and permission-denied states. - Tests, lint, type-check, and
build commands.

### 4.2 Backend and infrastructure audit

Inspect: - Laravel and PHP versions. - API routes, middleware,
authentication, roles, permissions, and policies. - Existing Topix and
LimbLox integration code, services, jobs, models, and configuration. -
Product/SKU mapping and order delivery lifecycle. - Payment
verification, webhooks, retries, and idempotency. - Existing Telegram
bot and alert implementation. - Scheduler, queue workers, Redis,
failed-job handling, and retry policies. - Database schema, indexes,
relationships, migrations, and audit logs. - Docker services, deployment
process, environment configuration, and secret management.

Identify reusable functionality. Do not build duplicate supplier,
notification, inventory, or audit systems when suitable existing
functionality exists.

### 4.3 Supplier API capability audit

Audit Topix and LimbLox independently using current authorized supplier
documentation and existing code. Verify:

  -----------------------------------------------------------------------
  Capability                          Required evidence
  ----------------------------------- -----------------------------------
  Authentication                      Auth method and safe credential
                                      handling

  Account balance                     Endpoint, fields, currency,
                                      freshness

  Product catalogue                   Product IDs, SKUs, supported games

  Exact stock quantity                Whether a numeric quantity is truly
                                      provided

  Product availability                Whether the supplier confirms
                                      orderability

  Cost/pricing                        Amount, currency, fees, update
                                      rules

  Order submission                    Request fields and idempotency
                                      support

  Order status                        Status endpoint and status meanings

  Webhooks                            Events, signature verification,
                                      retry semantics

  Rate limits                         Quotas, throttling and retry-after
                                      behaviour

  Errors                              Timeout, auth, validation,
                                      insufficient balance, unavailable
                                      product

  Sandbox                             Safe testing support
  -----------------------------------------------------------------------

Classify each capability as: - **Verified** --- supported by current
documentation and/or safe observed response. - **Not supported** ---
explicitly unavailable. - **Unknown** --- evidence is insufficient. -
**Not tested** --- cannot safely be verified yet.

Do not invent endpoints or assume either supplier provides real-time
stock quantity. Supplier balance is not product stock. If a supplier
provides availability only, do not fabricate a quantity.

### 4.4 Phase 0 deliverables

Produce: 1. `SMART_INVENTORY_AUDIT_REPORT.md` 2. Existing architecture
and reusable feature inventory. 3. Topix and LimbLox capability matrix.
4. Current product/SKU mapping report. 5. Existing Telegram flow report.
6. Database impact proposal. 7. Security and regression risk assessment.
8. Proposed architecture, phases, tests, and rollback considerations. 9.
Unresolved questions requiring owner decisions.

**STOP:** After presenting Phase 0 findings and the proposed plan, wait
for explicit project-owner approval. Do not implement, run migrations,
change secrets, submit supplier orders, or deploy before approval.

## 5. Inventory domain and status model

Keep supplier observations separate from TopUpKH's own customer
sellability decision.

Core concepts: - **Supplier:** Topix or LimbLox, with protected
credentials and health information. - **Supplier Product:**
supplier-specific product ID/SKU, cost, and supported availability
capabilities. - **TopUpKH Package:** customer-facing game package. -
**Supplier Mapping:** verified link between a TopUpKH package and a
supplier product. - **Stock Observation:** timestamped supplier response
or availability check. - **Sellability State:** TopUpKH decision whether
the package can be purchased. - **Alert:** durable issue/state
transition requiring attention.

Canonical stock statuses:

  -----------------------------------------------------------------------
  Status                              Meaning
  ----------------------------------- -----------------------------------
  `IN_STOCK`                          Availability positively verified

  `LOW_STOCK`                         Verified numeric quantity is
                                      at/below configured threshold

  `OUT_OF_STOCK`                      Supplier positively confirms
                                      unavailable or quantity zero

  `UNKNOWN`                           No sufficiently reliable current
                                      availability evidence

  `API_ERROR`                         Check failed or response was
                                      unusable
  -----------------------------------------------------------------------

Do not convert `UNKNOWN` or `API_ERROR` into `OUT_OF_STOCK`.

Keep supplier API health separate: - `HEALTHY` - `DEGRADED` -
`UNAVAILABLE` - `UNKNOWN`

A supplier may be healthy while one product is unavailable. A supplier
API outage does not prove its products are out of stock.

Each observation should record supplier, product mapping, observed time,
last successful check, last attempted check, normalized result, and safe
error category. Apply configurable freshness windows and visibly
identify stale observations.

## 6. Product mapping requirements

A mapping should include: - TopUpKH package ID. - Supplier ID and
supplier product ID. - Supplier SKU, if supplied. - Verified game,
denomination, region, and delivery method. - Currency and supplier cost,
if supported. - Active/inactive and verification state. - Last verified
timestamp and notes.

Do not match products by display name alone. Do not route to an
unverified mapping. Detect conflicting mappings. Require authorized
approval for mapping changes and audit them.

## 7. Synchronization

Support scheduled synchronization, authorized manual refresh, and safe
on-demand revalidation where supplier APIs support it.

Use existing Laravel scheduler, queue, and Redis infrastructure where
appropriate.

Requirements: - Per-supplier configurable schedules based on verified
rate limits. - Bounded retries with backoff and jitter for transient
failures. - Respect `Retry-After` and provider-specific throttling. -
Avoid duplicate concurrent checks. - Keep one supplier outage from
blocking the other supplier. - Do not endlessly retry permanent
authentication or validation errors. - Record run start/end, counts,
outcomes, and sanitized error summaries.

Do not log credentials, authorization headers, or sensitive customer
data.

## 8. Customer out-of-stock protection

Backend validation is authoritative. Disabling a React button is not
sufficient.

When a package is confirmed out of stock: 1. Update its sellability
state. 2. Block new purchases in backend validation. 3. Show a clear
unavailable state on the customer website. 4. Create an admin alert. 5.
Preserve existing orders and payment history. 6. Allow admins to
investigate and restore availability.

At checkout and before supplier submission: - Verify package is
active. - Verify sellability state and observation freshness. -
Revalidate availability where supported. - Verify an active, verified
supplier mapping. - Reject or safely pause purchases when unavailable or
not safely verifiable under the configured policy. - Return a stable,
customer-friendly error code.

Suggested customer messages: - `OUT_OF_STOCK`: "This package is
currently out of stock. Please choose another package." -
`TEMPORARILY_UNAVAILABLE`: "This package is temporarily unavailable.
Please try again later." - `SUPPLIER_CHECK_UNAVAILABLE`: "We cannot
verify availability right now. Please try again shortly."

Never expose supplier errors, credentials, internal IDs, or stack traces
to customers.

Stock may change between page load, checkout, payment, and delivery.
Audit the existing order/payment lifecycle and define safe handling for
each point. Do not change payment semantics without an approved
migration plan.

If payment is confirmed but delivery cannot proceed: - Preserve payment
and order records. - Use existing appropriate review/failure states. -
Create an actionable admin issue. - Follow existing refund/recovery
policy. - Do not create a second supplier order automatically.

Do not hold database transactions open during external API calls. Use
appropriate locking, uniqueness, and idempotency protections.

## 9. Alerts --- Dashboard and Telegram

Required alert types: - Low stock. - Out of stock. - Stock restored. -
Supplier API degraded/unavailable and recovered. - Stock synchronization
failure. - Supplier balance low, only if supported. - Spending-limit
warning, only if supported. - Supplier delivery failure or unresolved
timeout. - Telegram notification delivery failure.

Alert lifecycle: - `OPEN` - `ACKNOWLEDGED` - `RESOLVED` - `SUPPRESSED`
only under a documented policy.

Store alert type, severity, related supplier/package/order,
detection/update times, state, admin acknowledgement/resolution,
resolution note, and notification delivery attempts.

Deduplicate repeated unchanged observations. Use a stable alert identity
and configurable cooldown/reminders. Send transition alerts when stock
moves to low, out of stock, or restored, and when supplier health
changes.

Use a durable queue/outbox-style pattern consistent with the existing
application. The database alert is the source of truth. If Telegram
fails, keep the alert visible and retry safely. Record `PENDING`,
`DELIVERED`, `FAILED`, or equivalent delivery states.

Preserve existing webhook response contracts. A webhook must not receive
a success acknowledgement before required processing or durable handoff
is safely recorded.

Admin UI should provide: - Open/unread counts. - Severity, supplier,
package, and date filters. - Alert detail view. - Acknowledge and
resolve actions. - Related package/order/supplier/log links. - Telegram
delivery state and timestamps.

## 10. Admin Action Center

Consolidate operational work in one place.

Each issue includes: - Title and human-readable description. - Severity:
`CRITICAL`, `HIGH`, `MEDIUM`, `LOW`. - Supplier/package/order
references. - Detection time and issue age. - Current status. -
Suggested safe next step. - Assigned admin, if supported. - Internal
notes and resolution history.

Example issues: - Roblox package confirmed out of stock at LimbLox. -
Free Fire package below threshold at Topix. - LimbLox API repeated
timeout. - Supplier balance below threshold. - Delivery status
unresolved after supplier timeout. - Telegram alert delivery repeatedly
failed.

Resolving an alert must not silently change an order, payment, or
supplier delivery record.

## 11. Manual-first supplier routing

Initial workflow: 1. Identify the customer's TopUpKH package and
preferred supplier. 2. Check supplier availability using verified
capabilities. 3. If preferred supplier cannot fulfil, identify eligible
alternatives. 4. Show alternatives and the evidence/reason for
eligibility. 5. An authorized admin selects and approves one
alternative. 6. Revalidate mapping and availability. 7. Submit only one
supplier order using the existing safe order flow. 8. Audit the decision
and result.

Compare alternatives using only available, verified data: - Supplier and
mapping verification. - Availability and freshness. - Cost and
currency. - Expected margin. - API health. - Balance/spending
eligibility. - Delivery constraints.

Require permission checks and confirmation. Prevent conflicting
concurrent approvals. Never submit to both suppliers as an experiment. A
timeout after submission is ambiguous; reconcile supplier order status
before any retry.

Future automatic routing may have an extension point but must remain
disabled until separately approved and fully tested.

## 12. Admin UI/UX

Proposed UI foundation: - Existing React and Tailwind versions, after
compatibility checks. - shadcn/ui. - Recharts. - Lucide React. -
TanStack Table where compatible and useful.

Do not upgrade dependencies without a compatibility report and approval.

Proposed navigation:

**Overview** - Dashboard - Action Center

**Commerce** - Orders - Games - Packages - Customers

**Inventory & Suppliers** - Stock Monitoring - Supplier Management -
Supplier Routing - Stock History

**Finance** - Payments - Revenue & Profit - Reports

**System** - Notifications - Telegram Settings - System Health -
Security & Audit Logs - Settings

Map this proposal to existing routes first. Preserve working routes and
features.

### Stock Monitoring page

Include: - Supplier summary cards. - Counts for in-stock, low-stock,
out-of-stock, unknown, and API-error products. - Supplier health and
last successful check. - Search by game, package, or SKU. - Filters by
supplier, status, and freshness. - Server-paginated table. - Quantity
only when actually supported. - Cost only when actually supported. -
Manual refresh with truthful progress/result feedback. - Stock history
and related alerts.

### Package detail

Include customer-facing package details, supplier mappings, each
supplier's observations, freshness, supported cost comparison, current
sellability decision/reason, history, and related alerts.

### Design principles

-   Professional, uncluttered SaaS admin.
-   Clear data hierarchy and readable tables.
-   Responsive desktop, tablet, and mobile layouts.
-   Accessible contrast and keyboard navigation.
-   Consistent status labels and colours.
-   Loading, empty, error, stale, and permission-denied states.
-   Avoid decorative charts that obscure operational information.

## 13. Backend architecture

Reuse existing project conventions. Possible responsibilities (not
mandatory class names): - Supplier adapter/client per provider. -
Supplier capability registry. - Product mapping service. - Inventory
synchronization orchestrator. - Stock observation repository. - Stock
evaluator. - Sellability/checkout guard. - Alert/event service. -
Telegram notification channel. - Admin issue service. - Manual routing
approval service. - Audit logging.

Keep supplier-specific behaviour behind adapters. External API calls
must not run inside long database transactions. Define timeouts, bounded
retries, backoff, and reconciliation.

## 14. Database and API proposal

Do not create tables blindly. First map requirements to existing schema.

Potential entities, only if not already represented: - `suppliers` -
`supplier_products` - `package_supplier_mappings` -
`stock_observations` - `inventory_alerts` - `notification_deliveries` -
`supplier_sync_runs` - `supplier_routing_decisions` -
`admin_issue_notes` - `inventory_settings`

Use foreign keys, indexes, and uniqueness constraints based on actual
access patterns. Migrations should be additive by default, reversible
where practical, reviewed, and tested on a safe database.

Potential API capabilities: - Inventory summary. - Paginated stock
observations. - Package inventory details. - Authorized manual
refresh. - Alert list/detail/acknowledge/resolve. - Supplier health and
capability details. - Alternative supplier candidates. - Manual routing
approval.

Endpoint names are illustrative only. Follow existing API conventions.

All endpoints require authentication, authorization, validation, rate
limiting where appropriate, stable error codes, and secret redaction.

## 15. Security and reliability

-   Keep supplier API keys and Telegram tokens backend-only.
-   Redact secrets from logs and errors.
-   Enforce least-privilege admin permissions.
-   Audit mapping, threshold, routing, and alert-resolution changes.
-   Verify webhook signatures where supported.
-   Prevent replay/duplicate event processing where applicable.
-   Use idempotency and reconciliation when supported.
-   Never blindly retry an order that may have been accepted.
-   Protect manual refresh endpoints from abuse.
-   Keep alert delivery durable across worker restarts.
-   Do not expose internal supplier details to customers.

## 16. Required tests and acceptance criteria

### Supplier capability

-   Topix and LimbLox success responses handled correctly.
-   Unsupported stock quantity represented as null/unknown.
-   Supplier balance never treated as product stock.
-   Malformed responses, auth failures, timeouts, and rate limits
    classified safely.

### Inventory

-   Available, low, zero, unknown, API error, and stale observations
    behave correctly.
-   Low-stock threshold applies only when numeric quantity is supported.
-   API failure never becomes out of stock.
-   Restoration is recorded.

### Customer protection

-   Backend rejects confirmed out-of-stock purchases.
-   Bypassing frontend controls does not bypass backend checks.
-   Stock change during checkout is handled safely.
-   Unknown/stale data follows configured policy.
-   No internal supplier data leaks to customer responses.

### Alerts

-   Each state transition creates the correct durable alert.
-   Repeated unchanged polls do not create duplicates.
-   Telegram success/failure is recorded.
-   Worker interruption does not lose alerts.
-   Acknowledge and resolve actions are audited.

### Routing

-   Only verified equivalent mappings are eligible.
-   Admin approval is mandatory in initial release.
-   Unauthorized approval is rejected.
-   Chosen supplier is revalidated.
-   Only one supplier submission occurs.
-   Ambiguous timeout triggers reconciliation, not blind retry.
-   Decision is audited.

### Regression

Run relevant existing tests and verify checkout, payment verification,
webhooks, supplier order creation, delivery updates, admin
auth/permissions, package management, and existing Telegram alerts
remain functional.

### UI

-   Admin can quickly identify supplier health and inventory exceptions.
-   Search/filter/pagination use backend data.
-   Loading, empty, stale, and error states are clear.
-   Manual refresh reports actual results.
-   UI is responsive and permission-aware.

## 17. Implementation phases

After Phase 0 is approved:

1.  **UI foundation:** compatible shadcn/ui setup, layout, navigation,
    reusable states.
2.  **Supplier capability and mapping:** verified adapters, capability
    registry, mapping.
3.  **Inventory:** scheduled/manual sync, observations, thresholds,
    freshness, history.
4.  **Customer protection:** backend sellability checks and checkout
    revalidation.
5.  **Alerts:** durable dashboard alerts, Telegram, deduplication,
    cooldown, retry.
6.  **Action Center:** issues, notes, acknowledgement, resolution,
    related links.
7.  **Manual routing:** candidate comparison, admin approval, safe
    submission/reconciliation.
8.  **QA and release readiness:** security, regression, performance,
    documentation, rollback plan.

Each phase must report changed files, behaviour, tests, risks, and
remaining issues. No production deployment without explicit
authorization.

## 18. Required documentation

Create or update existing equivalents; do not duplicate documents
unnecessarily: - `SMART_INVENTORY_AUDIT_REPORT.md` -
`SMART_INVENTORY_SYSTEM_SPEC.md` -
`SUPPLIER_INTEGRATION_CAPABILITY_MATRIX.md` - `STOCK_ALERT_SYSTEM.md` -
`SUPPLIER_ROUTING_SPEC.md` - `ADMIN_UI_DESIGN_SYSTEM.md` -
`IMPLEMENTATION_PROGRESS.md` - `TESTING_REPORT.md`

## 19. Instructions for Gemini

Gemini must: 1. Review this specification for completeness and
contradictions. 2. Generate a Claude Code Master Prompt that enforces
the Phase 0 audit and approval gate. 3. Require Claude Code to inspect
real repository files, tests, and current supplier documentation. 4.
Require separate Topix and LimbLox capability matrices. 5. Prohibit
invented endpoints, stock quantities, schema, or architecture. 6.
Preserve the confirmed choices: both suppliers, manual-first routing,
Dashboard + Telegram alerts. 7. Require security, migration, rollback,
and regression analysis. 8. Tell Claude Code to stop after Phase 0 and
wait for explicit owner approval. 9. Never claim an audit has happened
unless the relevant sources were actually inspected.

## 20. Claude Code Phase 0 stop condition

Claude Code must present: - Repository architecture report. - Existing
feature inventory. - Topix capability report. - LimbLox capability
report. - Existing Telegram flow report. - Product/SKU mapping report. -
Database impact and migration proposal. - API and UI architecture
proposal. - Security and regression assessment. - Test plan and rollback
considerations. - Implementation phases and unresolved questions.

Then STOP and wait for explicit project-owner approval.

## 21. Definition of success

The system is successful when: 1. Both suppliers are monitored using
verified capabilities. 2. Supplier health and product availability are
distinct. 3. Quantities are displayed only when actually supplied. 4.
Unknown, stale, and API-error states are visible. 5. Confirmed
unavailable packages cannot be purchased through backend checkout. 6.
Admins receive durable dashboard alerts and Telegram notifications. 7.
Duplicate alerts are controlled. 8. Admins can resolve issues in the
Action Center. 9. Alternative routing requires admin approval. 10.
Unsafe duplicate supplier orders are prevented. 11. Existing payment,
order, and delivery behaviour is protected. 12. Completion claims are
supported by tests and audit evidence.

**Final objective:** Make TopUpKH inventory and supplier operations easy
for administrators to understand, safe for customers, and reliable for a
production game top-up business.
