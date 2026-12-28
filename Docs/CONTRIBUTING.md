# Contributing

How a change gets into `main`. The rules for the code itself are in [`CONVENTIONS.md`](CONVENTIONS.md).

## Workflow

1. Update `main` and create a branch from it: `chore/<slug>`, `feat/<slug>`, `fix/<slug>` or `docs/<slug>`.
2. Commit in small steps, in the style of Conventional Commits: `fix: reject expired QR codes`.
3. Run the checks below. All of them must pass before you push.
4. Push the branch, open a **draft** pull request and fill in the template.
5. Mark the pull request as ready when the checks on GitHub are green.
6. The owner of the repository reviews and merges it. Nobody pushes to `main`, and nobody force-pushes.

Dependabot opens pull requests with package updates every Monday. They need the same green checks and the same review.

## Checks before a push

Start the development containers in mock mode (`docker compose up -d` in `docker/`, see Section 11 of `Docs/ARCHITECTURE.md` for the first start), then run in `docker/`:

```bash
docker compose exec php php artisan test
docker compose exec php ./vendor/bin/pint --test
docker compose exec node npm run lint
docker compose exec node npm run test -- --run
docker compose exec node npm run build
```

After a merge with conflicts, look for markers that are still in a file. No output means that there are none:

```bash
git grep -nE '^(<{7}|={7}|>{7})([[:space:]]|$)'
```

## Checks on GitHub

They run for every pull request, also for a draft, and for every push to `main`.

| Check | Workflow | What it does |
|---|---|---|
| `backend` | `.github/workflows/backend.yml` | PHP 8.4, MySQL 8 and Redis: `composer install`, migrations, `/healthz`, tests, Pint |
| `frontend` | `.github/workflows/frontend.yml` | Node 20: `npm ci`, lint, tests, build |
| `guard` | `.github/workflows/guard.yml` | Fails on conflict markers, on tracked `.env`, `*.pem` and `*.p12` files, on text that looks like a secret, and on a development setup that could reach a real service (`docker/check-compose.php`) |

- The tests use SQLite in memory (`backend/phpunit.xml`), also on GitHub. Only the migrations and `/healthz` use MySQL. SQLite has no row locks, so test code with `lockForUpdate()` against MySQL by hand.
- The workflows have no path filter on purpose. A required check that a path filter skips stays "pending" and blocks the merge.

### When `guard` fails

- **Conflict markers:** open the file, keep the right lines, remove the markers and run the tests again.
- **An `.env`, `*.pem` or `*.p12` file:** `git rm --cached <file>` takes it out of Git and keeps it on your disk. Then replace every secret in it, as described in the next point.
- **A secret:** removing it in a new commit is not enough, because Git keeps the old version. Create a new one at the provider, cancel the old one, and leave the value empty in the example files. `APP_KEY` is special: PIN codes are encrypted with it, so talk to the owner before you replace the one of production.
- **The development setup:** the message names the rule. `docker/docker-compose.yml` must stay in mock mode. Settings for real services belong only into `docker/docker-compose.live.yml`.

`guard` only looks at the current files, not at older commits, and it only knows some kinds of secrets. Read your own diff as well.

## Protect `main`

**Not active yet.** This repository is private, and GitHub offers these rules for private repositories only from GitHub Pro. On the free plan they need a public repository. Until then nothing technical stops a push to `main` or a merge with red checks, so look at the checks before every merge: `gh pr checks <number>`.

The owner enables the rules in **Settings → Rules → Rulesets → New ruleset → New branch ruleset**:

| Setting | Value | Why |
|---|---|---|
| Enforcement status | Active | |
| Bypass list | Empty | The rules also apply to the owner, and to agents that work with the account of the owner |
| Target branches | Include default branch | `main` |
| Restrict deletions | On | |
| Block force pushes | On | |
| Require a pull request before merging | On | No direct push to `main` |
| Required approvals | 0 | GitHub does not let you approve your own pull request. With 1, a single maintainer cannot merge any more. Set it to 1 when there is a second reviewer |
| Require conversation resolution before merging | On | |
| Require status checks to pass | `backend`, `frontend`, `guard` | GitHub only suggests a check after it has run once |
| Require branches to be up to date before merging | On | Two pull requests can be green alone and broken together |
| Require linear history | Off | This project uses merge commits |

Test the rules once: the merge button of a pull request with a red check must be blocked.
