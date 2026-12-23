# Top-Up Game Web App — Master PRD (Cambodia)
## Vision
3-step guest checkout (Enter ID → Select Package → Scan KHQR) 
with instant automated delivery for KH games.

## Phases
- Phase 1: MLBB        → ./PRD-Phase1-MLBB.md
- Phase 2: Free Fire   → ./PRD-Phase2-FreeFire.md
- Phase 3: Roblox      → ./PRD-Phase3-Roblox.md

## Shared Stack (all phases)
Laravel + React/Tailwind + MySQL + Redis Queue + Docker
Payment: Bakong KHQR (dynamic) | Supplier: Smile.one (Phase 1)
Admin: Laravel-admin or custom React panel

## Shared Tables (base)
users (admin only), games, packages, orders, transactions
→ pin_codes and fulfillment_attempts added in Phase 3

## Shared Rules
- Guest checkout (no customer account)
- Idempotency: 1 payment = 1 fulfillment (DB::transaction + lockForUpdate)
- Supplier calls inside Redis Queue jobs
- Any supplier failure → status `manual_review` + Telegram Bot alert
- Regions: KH default; notice per game