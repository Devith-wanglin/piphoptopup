<!-- Title in the style of Conventional Commits, for example "fix: reject expired QR codes". -->

## What changed

<!-- What this pull request does, and why. -->

Related: <!-- PRD section, task or issue -->

## How to test

<!-- Commands or steps, with the expected result. -->

## Checks

<!-- Run them before the push (Docs/CONTRIBUTING.md) and write the result behind each one. -->

- [ ] `php artisan test`:
- [ ] `./vendor/bin/pint --test`:
- [ ] `npm run lint`:
- [ ] `npm run test -- --run`:
- [ ] `npm run build`:

## New env keys

<!-- Names only, never values. Add them to .env.example, .env.production.example and Docs/API-CONTRACT.md. -->

None

## Before the merge

- [ ] The diff has no secret, no `.env` file and no database dump
- [ ] Migrations that are already merged are unchanged
- [ ] The docs and `postman/collection.json` match the change
- [ ] Extra steps for the deploy (migration, env key, seeder) are described above, or there are none
