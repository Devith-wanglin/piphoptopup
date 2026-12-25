# Phase 2 — Garena Free Fire

## Goal
Add Free Fire using the SAME pipeline as Phase 1 (minimal new code).

## In Scope
- Game: Free Fire + Free Fire MAX (auto-detect, single UID)
- Input: single numeric Player ID / UID
- Pre-checkout: auto-fetch In-Game Nickname
- Packages: Diamonds (25,100,210,310,520,1060,1080,2180,5600),
            Weekly Membership, Monthly Membership,
            Booyah Pass Card, Level Up Pass (1x per account note)
- Region notice: KH / SG / MY / PH supported (display only)
- Checkout + Payment + Supplier: REUSE Phase 1 (no change)

## Out of Scope
- Roblox
- New payment methods

## DB Changes
- games: +1 row (slug=freefire, input_type=uid)
- packages: seed Free Fire packages
- No schema change

## New API Endpoints
POST /api/freefire/lookup   → { valid, nickname, uid, server, region }
(reuse /api/orders without zone_id, /webhook/bakong)

## Optional Upgrade (if time allows)
- Add Backup Supplier (MooGold) + auto-failover
- Otherwise keep 1 supplier like Phase 1

## Acceptance Criteria
- [ ] Same FF and FF MAX UID both work
- [ ] Nickname shown before payment
- [ ] Region notice visible (KH/SG/MY/PH)
- [ ] All Phase 1 checks still pass

## Launch Blockers
Free Fire has the same blockers as Phase 1. The complete list is in `PRD-Phase1-MLBB.md`. Two of them are new:
- The mock lookup and the mock delivery must be replaced. Topix can do both (`FREE_FIRE_LOOKUP_DRIVER=topix` and `SUPPLIER_DRIVER=topix`, with its product `freefire_sg` for the SG server). With the mock driver, production lookups and orders for Free Fire return 503.
- Topix does not say from which region an account is. Check with real Cambodian accounts that `freefire_sg` finds and tops them up.
- The packages of `PackageSeeder` have placeholder prices and SKUs that no supplier knows. `php artisan db:seed --class=TopixPackageSeeder` adds the products of Topix (`freefire_sg:100`) and switches the placeholders off.

## Definition of Done
Both games live, shared order flow, admin can filter by game