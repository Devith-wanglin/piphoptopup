Setup done. Repo: https://github.com/Devith-wanglin/piphoptopup
Current branch: feature/phase1-mlbb

Now read:
1. docs/PRD.md
2. docs/PRD-Phase1-MLBB.md
3. docs/ARCHITECTURE.md
4. docs/CONVENTIONS.md
5. docs/API-CONTRACT.md

TASK — SETUP ONLY:
1. Create Laravel skeleton in ./backend
2. Create React + Vite skeleton in ./frontend
3. Copy .env.example → .env, run php artisan key:generate
4. Create base 5 migrations (users, games, packages, orders, transactions)
5. Seed: admin user + mlbb game row
6. Run `cd docker && docker compose up -d`
7. Verify GET /api/games returns mlbb (stub OK)

STOP and report:
- docker compose ps output
- php artisan migrate status
- GET /api/games response