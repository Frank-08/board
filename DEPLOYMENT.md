# Dev, test and deployment

Every change goes: **branch → pull request (tests run) → merge to `main` → staging (automatic) → production (needs approval)**.
Nothing reaches production without passing the tests and running on staging first.

## 1. Local dev environment (Docker)

```bash
docker compose up -d
```

- App: http://localhost:8080 — sign in as `admin` / `changeme123` (you'll be made to change it).
- Your checkout is mounted into the container, so edits show up on refresh.
- MySQL is on `127.0.0.1:3306`: dev DB `governance_board` (user `board`/`board`), test DB `governance_board_test` (user `board_test`/`board_test`).
- Reset everything: `docker compose down -v`.

The dev DB is built from `database/schema.sql` once, when the volume is created.

## 2. Tests

```bash
docker compose exec app scripts/test.sh
```

Or on your own machine with PHP 8.2+ and the Docker DB running: `scripts/test.sh`.

| Command | What it runs | Needs a DB |
|---|---|---|
| `scripts/test.sh lint` | `php -l` on every PHP file | no |
| `scripts/test.sh unit` | lint + `tests/Unit` (helpers, permission table, password policy) | no |
| `scripts/test.sh` | lint + unit + `tests/Integration` (every page and API endpoint over HTTP, roles, CSRF, API keys) | yes |

The integration suite **wipes** the test database, rebuilds it from `database/schema.sql`, seeds one user + API key per role, and runs the app under `php -S`. It refuses to run unless the DB name contains `test`.

Adding tests: copy a file in `tests/Integration/`. `$this->api('Clerk', 'POST', 'api/x.php', [...])` calls the API as that role; `$this->loginAs(...)` signs in through `login.php` for cookie/CSRF tests.

## 3. Pipeline (`.github/workflows/pipeline.yml`)

| Trigger | Runs |
|---|---|
| Pull request / push to any branch | Tests |
| Push to `main` | Tests → deploy to **staging** → wait for approval → deploy to **production** |

Each deploy SSHes to the server, checks out the exact tested commit in a git checkout there, and runs `scripts/deploy.sh <docroot> --apply` with `DEPLOY_STRICT=1`. Strict mode **stops before copying anything** if a migration or config change is pending, so code never goes live ahead of the migration it needs. Then it checks `login.php` answers 200.

### When a deploy stops on a pending migration

1. SSH to the server.
2. Run the listed `database/migration_*.sql` against that site's database (staging first).
3. Copy any listed config changes into that site's `config/*.php`.
4. Run `scripts/deploy.sh <docroot> --done` from the server checkout.
5. In GitHub → Actions, re-run the failed job.

## 4. One-time setup

### On the server

1. Create a staging site: its own docroot (e.g. `/var/www/board-staging`), its own database (import `schema.sql` + a copy of prod data if wanted), its own `config/config.php` + `config/database.php`, and an Apache vhost (e.g. `staging.example.org`) — ideally behind Cloudflare Access or HTTP auth.
2. Create a deploy user that can write both docroots, with a git checkout of this repo (e.g. `/home/deploy/board`) that can `git fetch` (read-only GitHub deploy key).
3. Add the public half of a new SSH key to that user's `~/.ssh/authorized_keys`.
4. Before the first automated deploy, from the checkout: `DEPLOY_SINCE=<commit live is on> scripts/deploy.sh <docroot>` for each site, apply anything it lists, then `--done`.

### On GitHub (Settings)

1. **Environments → New environment `staging`**. Add:
   - Secrets: `DEPLOY_SSH_KEY` (private key), `DEPLOY_KNOWN_HOSTS` (output of `ssh-keyscan your.server`)
   - Variables: `DEPLOY_SSH_TARGET` (`deploy@your.server`), `DEPLOY_CHECKOUT_DIR`, `DEPLOY_LIVE_DIR` (staging docroot), `SITE_URL` (staging URL)
2. **Environments → New environment `production`**: same names, production values. Tick **Required reviewers** and add yourself. Under *Deployment branches*, allow only `main`.
3. **Rules → Rulesets → New branch ruleset** for `main`: require a pull request, require status check **Tests**, block force pushes.

After that, the only path to production is a PR that passes tests, merged, deployed to staging, then approved.
