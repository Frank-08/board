# Dev, test and deployment

Every change goes: **branch → pull request (tests run) → merge to `main` → staging (automatic) → production (needs approval)**.
Nothing reaches production without passing the tests and running on staging first.

## 1. Local dev environment (Docker)

```bash
docker compose up -d
```

- App: http://localhost:8080 — sign in as `admin` / `changeme123` (you'll be made to change it). It's green, with a "LOCAL DEVELOPMENT" banner.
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
| Pull request | Tests |
| **Run workflow** button, any branch | Tests → deploy that branch to **staging** (never production) |
| Push to `main` (merged PR) | Tests → deploy to **staging** → wait for approval → deploy to **production** |

### Trying a branch on staging before merging

1. GitHub → **Actions** → **Pipeline** → **Run workflow**.
2. Pick the branch, leave "Deploy this branch to staging" ticked, click **Run workflow**.
3. When it's green (about 3 min), open https://dev.togetherincouncil.com.

Staging then shows that branch until the next deploy (another branch, or the next merge to `main`) replaces it.
If the branch adds a migration, the deploy stops until you run it against the **staging** database (see below). If you then abandon that branch, the staging DB keeps the migration's changes, so reload staging from a fresh copy of prod.

Each deploy SSHes to the server, checks out the exact tested commit in a git checkout there, and runs `scripts/deploy.sh <docroot> --apply` with `DEPLOY_STRICT=1`. Strict mode **stops before copying anything** if a migration or config change is pending, so code never goes live ahead of the migration it needs. Then, on the server, it checks `login.php` answers 200 (bypassing Cloudflare).

### When a deploy stops on a pending migration

1. SSH to the server.
2. Run the listed `database/migration_*.sql` against that site's database (staging first).
3. Copy any listed config changes into that site's `config/*.php`.
4. Run `scripts/deploy.sh <docroot> --done` from the server checkout.
5. In GitHub → Actions, re-run the failed job.

## 4. One-time setup

Staging is **https://dev.togetherincouncil.com**, on the same server as production. Both deploy from one git checkout on the server.

Paths below are examples: swap in your real ones. `LIVE` = the production docroot, `DEV` = the new staging docroot, `CHECKOUT` = the git checkout you already `git pull` and run `deploy.sh` from.

### A. Staging site on the server (about 45 min)

1. Docroot:
   ```bash
   sudo mkdir -p /var/www/dev.togetherincouncil.com && sudo chown deploy:www-data /var/www/dev.togetherincouncil.com
   ```
2. Separate database and DB user. Staging must never be able to touch the production DB:
   ```sql
   CREATE DATABASE governance_board_dev CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'board_dev'@'localhost' IDENTIFIED BY '<new password>';
   GRANT ALL ON governance_board_dev.* TO 'board_dev'@'localhost';
   ```
   Fill it with either `database/schema.sql` (empty, `admin`/`changeme123`) or a copy of prod (`mysqldump` prod, import into `governance_board_dev`).
3. Config: copy prod's two config files into `DEV/config/`, then edit the staging copies:
   - `database.php`: `governance_board_dev` / `board_dev` / the new password.
   - `config.php`: `BASE_URL` = `https://dev.togetherincouncil.com`, and a new `CSRF_SECRET` (`php -r "echo bin2hex(random_bytes(32));"`).
   - `config.php`: add `define('APP_ENV', 'staging');`. This gives staging its orange colours, a "STAGING — not the live site" banner and a `[STAGING]` tab title. Production needs nothing: no `APP_ENV` means production.
   - **If you copied prod data:** set `SMTP_HOST` to `''`. Otherwise a password reset on staging emails real members.
   - Give staging its own session store. Both sites run under the same PHP, so they share session files by default. Add these lines just above `session_start()` in the staging `config.php`, then create the folder, owned by the web server user:
     ```php
     ini_set('session.save_path', '/var/lib/php/sessions-dev');
     ini_set('session.gc_probability', '1');
     ```
4. Apache vhost: copy the production vhost, change `ServerName` to `dev.togetherincouncil.com` and `DocumentRoot` to `DEV`, copy `.htaccess` into `DEV`, then `sudo a2ensite … && sudo systemctl reload apache2`.
5. Cloudflare: add a proxied DNS record for `dev`. Put it behind **Cloudflare Access** (Zero Trust → Access → Applications) so only you can open it.
6. First sync, from `CHECKOUT`:
   ```bash
   scripts/deploy.sh /var/www/dev.togetherincouncil.com --apply
   ```
   If you imported prod data, apply any migrations it lists, then run `--done`.

### B. Let GitHub Actions deploy (about 15 min)

1. On your own machine, make a key just for deploys:
   ```bash
   ssh-keygen -t ed25519 -f board_deploy -N "" -C "github-actions-deploy"
   ```
2. Add `board_deploy.pub` to `~/.ssh/authorized_keys` of the server user that owns `CHECKOUT` and can write both docroots.
3. That checkout must be able to `git fetch` without a password. Test it: `cd CHECKOUT && git fetch`.
4. Tell `deploy.sh` which commit production is on, so the first automated deploy only warns about newer changes:
   ```bash
   DEPLOY_SINCE=$(git rev-parse HEAD) scripts/deploy.sh LIVE
   ```

### C. GitHub settings (about 10 min)

Settings → **Secrets and variables → Actions**. These are shared by both environments because it's one server:

| Kind | Name | Value |
|---|---|---|
| Secret | `DEPLOY_SSH_KEY` | contents of `board_deploy` (the private key) |
| Secret | `DEPLOY_KNOWN_HOSTS` | output of `ssh-keyscan <server>` |
| Variable | `DEPLOY_SSH_TARGET` | `user@<server>` (SSH on port 22) |
| Variable | `DEPLOY_CHECKOUT_DIR` | `CHECKOUT` |

Settings → **Environments**:

| Environment | Variable `DEPLOY_LIVE_DIR` | Variable `SITE_URL` | Protection |
|---|---|---|---|
| `staging` | `DEV` docroot | `https://dev.togetherincouncil.com` | none |
| `production` | `LIVE` docroot | `https://togetherincouncil.com` | **Required reviewers**: you. Deployment branches: `main` only |

Settings → **Rules → Rulesets → New branch ruleset** on `main`: require a pull request, require status check **Tests**, block force pushes.

### SSH only on Tailscale

Leave SSH closed to the internet. Each deploy job joins your tailnet as a temporary machine tagged `tag:ci`, and it disappears when the job ends.

1. Tailscale admin → **Access controls**. Add the tag and allow it to reach only the server's SSH port. Use your server's real name or tag, and keep your existing rules:
   ```json
   "tagOwners": { "tag:ci": ["autogroup:admin"] },
   "grants": [ { "src": ["tag:ci"], "dst": ["<server-name>"], "ip": ["tcp:22"] } ]
   ```
   If your policy uses `"acls"` instead of `"grants"`: `{ "action": "accept", "src": ["tag:ci"], "dst": ["<server-name>:22"] }`.
2. Tailscale admin → **Settings → OAuth clients → Generate**: scope **Auth Keys: write**, tag `tag:ci`.
3. GitHub repo secrets: `TS_OAUTH_CLIENT_ID` and `TS_OAUTH_SECRET`.
4. Set `DEPLOY_SSH_TARGET` to `deploy@<server's 100.x Tailscale IP>`. Get the IP with `tailscale ip -4` on the server.
5. Regenerate `DEPLOY_KNOWN_HOSTS` for that IP, from a machine on your tailnet: `ssh-keyscan <100.x IP>`.


### Cloudflare (WAF, Access)

Nothing to configure. The after-deploy check runs **on the server** over the same SSH connection. It asks Apache for `login.php` at `127.0.0.1`, using the site's real hostname so the right vhost and certificate answer. It never goes through Cloudflare, so the WAF and Access need no exception for GitHub.

After that, the only path to production is a PR that passes tests, merged, deployed to staging, then approved.
