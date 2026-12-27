# CLAUDE.md — PiphopTopup

This file orients the AI agent for autonomous work on the PiphopTopup project.
Read this file completely before starting any task. Follow it strictly.

---

## 1. Project Overview

- **Name:** PiphopTopup
- **Type:** Cambodia Game Top-Up MVP (MLBB, Free Fire, Roblox PIN)
- **Repo:** https://github.com/Devith-wanglin/piphoptopup.git
- **Working branch base:** `main` (PR #8 merged, main is fixed and green)
- **Stack:**
  - Backend: Laravel (PHP 8.4), MySQL 8, Redis
  - Frontend: React js + Vite (Node 20)
  - Infra: Docker Compose (dev + prod), Nginx
  - Payments: Bakong KHQR (currently mock driver)
  - Suppliers: FazerCards (Roblox PIN), Smile.one / The Nexus (MLBB)

---

## 2. Language Rules

- **Agent → User reports:** SIMPLE KHMER (ខ្មែរសាមញ្ញ), short bullets/table.
- **Code, comments, commit messages, PR bodies, docs, this file:** English.
- **Admin UI labels:** Khmer (technical field names stay English).

---

## 3. Current Status (Confirmed)

| Phase | Status |
|---|---|
| Phase 1 — MLBB | DONE (merged) |
| Phase 2 — Free Fire | DONE (PR #4 merged) |
| Cleanup (.gitignore, root package files) | DONE |
| Task 2 — Real Telegram Driver | DONE (test message OK) |
| Task 3 — Launch Blockers (public_token, KH timezone, overpayment detection) | DONE |
| Task 4 — Production Infra Prep (docker, nginx, rate limits, /healthz, mock guards) | DONE (not deployed) |
| Task 5 — Phase 3 Roblox PIN Stock | DONE |
| Merge conflict incident | Resolved via PR #8 |
| Dev DB | Migrated & seeded; queue + scheduler running |
| Tests | ~409 backend / ~73 frontend green; Pint/lint/build clean |

---

## 4. Autonomous Workflow Rules

### 4.1 Branch & PR Rules (HARD CONSTRAINTS)

- **NEVER** push directly to `main`.
- **NEVER** force-push any branch.
- **NEVER** merge PRs — the user reviews and merges.
- **NEVER** delete feature branches.
- **NEVER** modify this file (`CLAUDE.md`) without explicit user approval.
- **ALWAYS** create feature branches from up-to-date `main`.
- **ALWAYS** open a PR for each task. Start as **draft** until tests are green; then mark ready.
- Branch naming:
  - `chore/<slug>` — CI/CD, ops, tooling
  - `feat/<slug>` — features and adapters
  - `fix/<slug>` — bug fixes
  - `docs/<slug>` — documentation only

### 4.2 Testing Gate (MANDATORY BEFORE EVERY PUSH)

Run all of these and confirm green before `git push`:

```bash
php artisan test              # backend
npm run test -- --run         # frontend (or project's equivalent)
npm run lint                  # frontend lint
npm run build                 # frontend build
./vendor/bin/pint --test      # PHP style (run `./vendor/bin/pint` to fix)
```

- **NEVER** skip failing tests.
- **NEVER** push with red tests.
- If tests fail, fix the code and re-run until green.
- If a test is genuinely broken by pre-existing conditions, report it and stop — do not "fix" it by deleting or skipping.

### 4.3 Git Commit Rules

- Conventional commits: `feat:`, `fix:`, `chore:`, `docs:`, `test:`, `refactor:`.
- One logical change per commit.
- Commit frequently — each commit is a rollback checkpoint.
- **NEVER** commit:
  - `.env`, `.env.production`, `.env.local`
  - Any file matching `*secret*`, `*key*`, `*.pem`, `*.p12`
  - `node_modules/`, `vendor/`, `dist/`, `build/` (should be gitignored)
  - Database dumps or backups
- If a file contains a secret, stop and report — do not commit.

### 4.4 Verification Loop

After implementing any change:

1. Run the relevant test suite.
2. Run Pint / lint / build.
3. Re-read the diff (`git diff`) before staging.
4. If anything looks wrong, fix it before committing.
5. Only push when all checks pass.

### 4.5 Blocked-Time Rule

- If blocked on a task for **>10 minutes**, report the blocker to the user and move to the next independent task.
- **NEVER** guess about external APIs, credentials, or production state.
- **NEVER** mock external services to make tests pass when the task requires a real integration — use `Http::fake()` in tests only.

---

## 5. External Blockers — DO NOT ATTEMPT TO FIX

These are outside the agent's control. Do not "solve" them with mock guesses.

1. **Bakong token** — current token returns 401 / errorCode 6.
   - `RealBakongDriver` code is ready (KHQR via SDK, md5 = md5(full KHQR string)).
   - User must renew via portal or `POST /v1/renew_token`, then update `BAKONG_TOKEN`.
   - Keep `BAKONG_DRIVER=mock` until renewed.

2. **Smile.one API** — applied via Google Form, waiting approval. No key yet.
   - Alternatives considered: Topix, The Nexus (reseller APIs).

3. **Free Fire** — no public Garena API. Stays mock.

4. **Roblox real PIN** — no public Roblox top-up API. PIN Stock method is used.
   - Needs FazerCards API key, real prices, `ROBLOX_PIN_DRIVER=stock` later.

5. **APP_KEY backup** — critical: PIN codes are encrypted with it.

**Rule:** When implementing adapters for these suppliers, write the HTTP client behind an env flag, test ONLY with `Http::fake()`, and return `503` in production when the key is missing. Never make real network calls in tests.

---

## 6. Coding Conventions

### Backend (Laravel)
- Follow PSR-12; enforce with Pint.
- Services live in `App\Services\<Domain>\`.
- Drivers implement an interface; mock + real drivers are selectable via env.
- Use `DB::transaction()` and `lockForUpdate()` for stock/concurrency.
- Validate with Form Requests; never trust input.
- Use `Asia/Phnom_Penh` timezone for business logic (already configured).
- Encrypt sensitive data at rest (PIN codes, tokens).
- Return typed responses; use API Resources for JSON.

### Frontend (Vue 3 + Vite)
- Composition API preferred.
- Khmer UI text in `resources/js/locales/` or equivalent i18n file.
- Accessible labels on all inputs; keyboard nav works.
- Mobile-first: verify at 375px and 768px.
- Prevent double-submit on all forms.
- Use loading/disabled states on buttons.

### Database
- Never edit a migration that has run in production; add a new one.
- Seeders must be idempotent.
- Use `php artisan migrate:fresh --seed` only in dev.
- **NEVER** run `php artisan db:wipe` — destructive, no explicit use case.

### Environment
- Update `.env.example` and `.env.production.example` whenever a new env key is introduced.
- Document new keys in `Docs/API-CONTRACT.md` and the PR body.
- **NEVER** print secret values to logs or commit them.

---

## 7. Allowed & Forbidden Operations

### ALLOWED
- `docker compose` (dev), `php artisan *`, `npm *`, `composer *`
- `git` — branch, commit, push feature branches, open PR
- `gh pr create`, `gh pr view`, `gh pr list`, `gh pr status`, `gh pr edit`, `gh pr ready`
- `curl`, `newman`, `jq` for testing
- Read `.env` (but **never** print or commit secrets)
- Create scripts, workflows, tests, docs
- Use `Http::fake()` in tests

### FORBIDDEN
- `git push origin main` / `git push --force` / `git push -f`
- `git reset --hard` on shared branches
- Merging PRs (`gh pr merge *`)
- Closing PRs without user approval (`gh pr close *`)
- Deploying to a real VPS (`ssh`, `scp`, `rsync` to non-local hosts)
- Committing secrets or `.env`
- Deleting feature branches
- Skipping failing tests
- `rm -rf` on project paths without explicit user approval
- Modifying `CLAUDE.md` itself

---

## 8. Task Queue — Launch-Readiness Phase (4 PRs)

Create 4 branches from `main` and open 4 PRs. **Do not merge.**

| PR | Branch | Scope |
|---|---|---|
| **A** | `chore/ci-cd-pipeline` | `.github/workflows/backend.yml`, `frontend.yml`, `guard.yml` (conflict markers, tracked `.env`, secret scan), `.github/pull_request_template.md`, `Docs/CONTRIBUTING.md`, `.github/dependabot.yml`. Verify guard catches a sample conflict marker. |
| **B** | `feat/supplier-http-adapters` | `FazerCardsPinSupplier`, `SmileOneMlbbLookupDriver`, `SmileOneSupplierDriver`, `TheNexusLookupDriver`, `TheNexusSupplierDriver`, driver selection guards, `Http::fake()` tests, env docs |
| **C** | `feat/khmer-checkout-ux` | Khmer checkout UI, 15-min KHQR countdown, copy buttons, mobile checks, age gate, `VITE_SUPPORT_URL`, frontend tests, `Docs/UI-TEXT.md` |
| **D** | `chore/ops-runbook-scripts` | `scripts/deploy.sh`, `scripts/backup-db.sh`, `scripts/restore-db.sh`, `scripts/healthcheck.sh`, `docker/logrotate.conf`, `Docs/RUNBOOK.md` (simple Khmer + English) |

**Execution order:** A → B → C → D (or parallel via Agent Teams — PRs are independent).

**Per-PR checklist:**
1. `git checkout main && git pull`
2. Verify `git log main -1` matches `git log origin/main -1`
3. `git checkout -b <branch>`
4. Implement scope
5. Run tests / Pint / lint / build — all green
6. Commit (conventional commits, small logical chunks)
7. Push branch
8. Open **draft** PR (`gh pr create --draft ...`) with description + test evidence + new env keys list
9. Mark ready once tests are green on CI
10. Report to user in simple Khmer

---

## 9. New Env Keys Introduced by PR B (names only)

```
FAZERCARDS_BASE_URL
FAZERCARDS_API_KEY
ROBLOX_PIN_SUPPLIER         # stock | fazercards
SMILE_ONE_BASE_URL
SMILE_ONE_API_KEY
NEXUS_BASE_URL
NEXUS_API_KEY
MLBB_LOOKUP_DRIVER          # mock | smileone | nexus
SUPPLIER_DRIVER             # mock | smileone | nexus
```

---

## 10. Final Report Format (Simple Khmer)

After completing the phase, report to the user exactly like this:

```
=== PiphopTopup — Launch-Readiness Report ===
PR A (CI/CD):        ✅/❌ <1 line> <PR URL>
PR B (Suppliers):    ✅/❌ <1 line> <PR URL>
PR C (Khmer UX):     ✅/❌ <1 line> <PR URL>
PR D (Ops Scripts):  ✅/❌ <1 line> <PR URL>
Tests:               ___ backend / ___ frontend / Pint ___
New env keys (names only): <list>
Blockers for me:     <list>
NEXT:                <1 short Khmer suggestion>
```

---

## 11. When in Doubt

- Re-read this file.
- Prefer **small, reversible commits** over large ones.
- Prefer **asking** over guessing on anything security- or production-related.
- Prefer **tests first** for new adapters and drivers.
- **Stop and report** if you hit a blocker you cannot resolve in 10 minutes.

---

## 12. Quick Reference

```bash
# Start clean
git checkout main && git pull
git log main -1

# Backend checks
php artisan test
./vendor/bin/pint --test

# Frontend checks
npm ci
npm run lint
npm run test -- --run
npm run build

# Dev env
cd docker && docker compose up -d
# Dev URL: http://localhost:5173

# Health
curl -s http://localhost:8000/healthz | jq
```

**END OF CLAUDE.md**