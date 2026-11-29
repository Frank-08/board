# Together in Council — Architecture

Onboarding reference for this repository. Every non-obvious claim cites a file
in the checkout. `[INFERRED]` = reasoned from code but not stated anywhere;
`[UNVERIFIED]` = repeated from a doc or not checkable from disk.

| | |
|---|---|
| Remote | `https://github.com/Frank-08/board.git` |
| Branch | `main` |
| Snapshot | `033a3ec` (2026-11-29, "Merge pull request #39") — 228 commits since 2025-11-22 |
| App version constant | `1.0.0` (`config/config.php#L6`); README changelog goes to 1.3.0 (`README.md#L684`) — the constant is stale |
| License | Not stated in a LICENSE file; `tests/composer.json` says `proprietary`. `libs/` (phpqrcode) has its own `libs/LICENSE` |

---

## Part 1 — Whole-repo technical deep-dive

### What it is

A governance / board-meeting management system for a Uniting Church presbytery
(`ORGANIZATION_NAME = 'Presbytery of Yarra Yarra'`, `config/config.php#L12`):
meeting types (committees), members, meetings, agendas, attendance and quorum,
minutes, resolutions, procedural proposals (UCA *Manual for Meetings*), action
items, SharePoint document links, and HTML/PDF/Word exports (`README.md#L1-L30`).
Two non-browser clients talk to the same API with API keys: Word VBA macros
(`word macro/`) and a native Android app (`android/`).

### Tech-stack detection

| Layer | Technology | Evidence |
|---|---|---|
| Language | PHP ≥ 8.0 in practice; CI and Docker run 8.3 | `str_contains()` in `includes/resolution_helpers.php#L71`; `.github/workflows/pipeline.yml` (`php-version: "8.3"`); `docker/Dockerfile#L2` |
| Web server | Apache 2.4 + `mod_rewrite` (+ `mod_headers` in dev) | `.htaccess#L4`, `docker/Dockerfile#L7` |
| Database | MySQL 8.0 (dev/CI); README claims MySQL 5.7+/MariaDB 10.2+ | `docker-compose.yml` (`mysql:8.0`), `README.md#L35` |
| DB access | PDO, exceptions on, `FETCH_ASSOC`, real prepares | `config/database.php#L19-L46` |
| Frontend | Server-rendered PHP + inline vanilla JS, `fetch` | `assets/js/app.js#L45`, `meetings.php` (3,292 lines) |
| 2FA | TOTP, QR via bundled phpqrcode 1.1.4 (2010) | `config/twofactor.php#L238`, `libs/VERSION` |
| PDF | TCPDF (optional, Composer, not committed) | `export/notice_pdf.php#L48` |
| LLM | Anthropic PHP SDK (optional, Composer, not committed) | `includes/claude_helpers.php#L16,L58` |
| Email | SMTP (Zoho) via own client | `config/email.php`, `config/config.php#L85-L93` |
| Tests | PHPUnit ^11.5 (tests-only Composer project) | `tests/composer.json` |
| Android | Kotlin, Jetpack Compose, Retrofit/Moshi, OkHttp, Coil; compileSdk 35, minSdk 26; Gradle 9.3.0 | `android/app/build.gradle.kts#L27-L116`, `android/gradle/wrapper/gradle-wrapper.properties` |
| Word client | VBA modules | `word macro/*.bas` |
| Report template | Node script generating a `.dotx` | `scripts/build_report_template.js`, `.sh` |

**PHP minimum.** The code calls `str_contains()` (PHP 8.0+) in a shared helper and the Claude
helper uses named arguments (8.0+). Tests require `>=8.2`
(`tests/composer.json`). Treat **8.0 as the hard floor, 8.3 as the only tested
version** (`README.md#L36` now says the same; it used to claim 7.4+).

There is **no Composer manifest for the app**. `vendor/` is installed by hand
on the live server (`scripts/deploy.sh#L213-L216`, `config/config.php#L22-L23`).

### Entry points

| Kind | Files | Notes |
|---|---|---|
| Pages | 17 top-level `*.php` (`index.php`, `meetings.php`, `members.php`, `resolutions.php`, `action_items.php`, `documents.php`, `submit_agenda.php`, `users.php`, auth pages…) | Each `require_once 'includes/header.php'` → `requireLogin()` (`includes/header.php#L9-L12`) except the public auth pages |
| JSON API | 26 files in `api/` | Each self-contained; boilerplate shown in `api/meeting_types.php#L1-L25` |
| Exports | 7 files in `export/` | `requireExportAccess()` (`config/auth.php#L640`) |
| CLI | `database/generate_api_key.php`, `database/fix_role_enum.php` | CLI-only; deploy warns if a web-runnable copy is live (`scripts/deploy.sh#L129`) |

### Commands & verification inventory

| Command | Purpose | Evidence |
|---|---|---|
| `docker compose up -d` | Dev app on `http://localhost:8080` + MySQL; checkout mounted live; login `admin` / `changeme123` | `docker-compose.yml#L1-L6` |
| `docker compose down -v` | Stop + wipe dev and test DBs | `docker-compose.yml#L5` |
| `scripts/test.sh` | Lint + unit + integration (what CI runs) | `scripts/test.sh`, `pipeline.yml` "Lint + unit + integration tests" |
| `scripts/test.sh lint` | `php -l` on every PHP file (skips `vendor/`, `tests/vendor/`, `android/`) — **verified passing at this snapshot** | `scripts/test.sh#L30-L39` |
| `scripts/test.sh unit` | Lint + unit tests, no DB | `scripts/test.sh#L50` |
| `docker compose exec app scripts/test.sh` | Full suite inside Docker | `docker-compose.yml#L4` |
| `php tests/vendor/bin/phpunit -c tests/phpunit.xml --filter <name>` | Single test `[INFERRED]` (standard PHPUnit) | `scripts/test.sh#L47` |
| `php -l <file>` | Single-file syntax check | `CLAUDE.md` |
| `scripts/deploy.sh <live> [--apply\|--done]` | Dry-run / sync / confirm migrations | `scripts/deploy.sh#L8-L12` |
| `scripts/logs.sh` | Read app error log, look up error refs | `scripts/logs.sh`, `config/auth.php#L21-L30` |
| `php database/generate_api_key.php <user> <label>` | Mint an API key (printed once) | `CLAUDE.md`, `android/README.md` |
| `scripts/build_report_template.sh` | Regenerate the agenda report `.dotx` | `CLAUDE.md` |
| Android | `./gradlew assembleDebug` `[UNVERIFIED]` — wrapper isn't committed | `android/README.md` |

No formatter, linter beyond `php -l`, or static analyser (PHPStan/Psalm) is configured.

**CI.** One workflow, `.github/workflows/pipeline.yml`:

- `test` job on every `pull_request`, every push to `main`, and `workflow_dispatch`: MySQL 8.0 service, PHP 8.3 with the **production** `php.ini` (output buffering on), runs `scripts/test.sh`.
- `deploy-staging` after `test`, on push to `main` or a manual dispatch.
- `deploy-production` after staging, **push to `main` only**, gated by the `production` environment's required reviewers.
- Both deploys use the composite action `.github/actions/deploy/action.yml`: optional Tailscale join → SSH → `git checkout --detach $SHA` under `flock` → `DEPLOY_STRICT=1 scripts/deploy.sh <live> --apply` → on-server smoke check (`login.php` must be 200, `api/whoami.php` must be 401) that bypasses Cloudflare via `curl --resolve`.

**Enforcement: `[UNVERIFIED]`.** Whether `Tests` is a *required status check*
on `main` (branch protection) and whether the `production` environment really
has required reviewers are GitHub settings, not visible on disk. The workflow
comments assume both (`pipeline.yml#L1-L6`).

### Directory layout

| Path | Purpose |
|---|---|
| `/*.php` | Pages: server-rendered shell + large inline `<script>` |
| `api/` | JSON endpoints (26) |
| `export/` | Agenda / minutes / notice / resolutions register as HTML, PDF (TCPDF) or Word (HTML-as-.doc) |
| `includes/` | Shared domain logic: `agenda_helpers`, `quorum_helpers`, `resolution_helpers`, `action_item_helpers`, `document_helpers`, `export_helpers`, `minutes_lock`, `claude_helpers`, `header` |
| `config/` | `auth.php` (1,222 lines: auth, permissions, security plumbing), `config.php`, `database.php`, `email.php`, `twofactor.php` |
| `database/` | `schema.sql` (20 tables) + 31 `migration_*.sql` + CLI helpers |
| `assets/` | `js/app.js` (API client, escaping, helpers), `js/action_items.js`, `css/`, `templates/*.dotx` |
| `libs/` | Vendored phpqrcode 1.1.4 |
| `scripts/` | `test.sh`, `deploy.sh`, `logs.sh`, logrotate config, report-template builder |
| `tests/` | PHPUnit: `Unit/` (4 files, 15 tests), `Integration/` (3 test files, 22 test methods, some data-provider driven) |
| `docker/` | Dev-only `Dockerfile` (php:8.3-apache) + DB init script |
| `android/` | Kotlin app (separately built, never deployed by `deploy.sh`) |
| `word macro/` | VBA minutes workflow |
| `backups/`, `apikey` | Local-only, git-ignored (`.gitignore`) — never commit |

### Deployment & runtime surface

| Where | Pins | Evidence |
|---|---|---|
| Dev container | `php:8.3-apache`, ext `pdo_mysql zip gd`, `composer:2` | `docker/Dockerfile#L2-L15` |
| Dev DB | `mysql:8.0` | `docker-compose.yml` |
| CI PHP | `shivammathur/setup-php@v2`, PHP 8.3, `ini-file: production` | `pipeline.yml` |
| CI DB | `mysql:8.0` service | `pipeline.yml` |
| CI actions | `actions/checkout@v4`, `actions/cache@v4`, `tailscale/github-action@v3` | `pipeline.yml`, `action.yml#L20` |
| Production | **Not on disk.** Apache + distro PHP behind Cloudflare, reached over Tailscale SSH `[INFERRED]` from `action.yml` and `config/config.php#L96-L107` | — |
| Tests | PHP `>=8.2`, PHPUnit `^11.5` | `tests/composer.json` |
| Android | compileSdk/targetSdk 35, minSdk 26, JDK 17+, Gradle 9.3.0 | `android/app/build.gradle.kts`, `android/README.md` |

**Drift to know about:** the production PHP and MySQL versions are not
recorded anywhere in the repo, so "tested on 8.3 / MySQL 8.0" is the only
guarantee. The live `.htaccess`, `config/config.php`, `config/database.php`,
`libs/`, and `vendor/` are all hand-managed and never synced
(`scripts/deploy.sh#L193-L228`).

### EOL / dead-dependency scan

| Item | Status |
|---|---|
| phpqrcode 1.1.4 (`libs/VERSION`, build 2010-10-07) | Unmaintained upstream for over a decade `[INFERRED]`. Only used to render a QR for 2FA enrolment. |
| MySQL 5.7 claim in README | EOL `[UNVERIFIED]` against current Oracle policy; untested — CI uses 8.0. |
| TCPDF | Maintained, but its author has moved new work to a successor project `[UNVERIFIED]`. Optional here. |
| Everything else (PHP 8.3, MySQL 8.0, PHPUnit 11, Compose BOM / AGP) | Current as of this snapshot `[UNVERIFIED]`. |

### Data layer

`database/schema.sql` creates and `USE`s `governance_board`, InnoDB / utf8mb4
throughout. 20 tables (`schema.sql#L7-L394`):

- **Organisation**: `meeting_types`, `board_members`, `meeting_type_members` (many-to-many with role/status).
- **Auth**: `users`, `auth_attempts` (throttling log), `api_keys` (SHA-256 hash only).
- **Meeting record**: `meetings`, `meeting_attendees`, `agenda_items` (+ `agenda_item_presenters`, `agenda_item_departures`), `agenda_templates`, `minutes` (one per meeting, `UNIQUE (meeting_id)`; status `Draft → Review → Approved → Published`), `minutes_agenda_comments`, `resolutions`, `resolution_amendments`, `procedural_proposals`.
- **Other**: `documents` (SharePoint URL `NOT NULL`), `action_items`, `agenda_submissions`.

Schema changes ship as **both** an edit to `schema.sql` and a new
`database/migration_*.sql` (31 today). Migrations are applied **by hand** on
each server; there is no migration runner or applied-migrations table — the
deploy script only tracks "last commit you confirmed with `--done`" inside
`.git/` (`scripts/deploy.sh#L30-L40`).

### APIs

All under `api/`. Same-origin JSON; no CORS headers are sent anywhere
(`grep Access-Control` finds nothing). `README.md#L367-L449` lists endpoints.
Highlights:

- `agenda.php` — CRUD + `{"action":"reorder"}` bulk reorder.
- `minutes.php`, `minutes_comments.php` — Draft-only editing for the Assistant role.
- `resolutions.php` — CRUD, `?register=1`, `?categories=1`, `set_category` bulk action.
- `claude.php` — actions `status`, `suggest_categories`, `suggest_action_items` (`api/claude.php#L53-L64`).
- `whoami.php` — current user + permission map (used by Android onboarding and the deploy smoke check).
- `download.php` / `view_pdf.php` — re-validate SharePoint URL then redirect.

### Background jobs

None. No cron, queue, or worker in the repo. Email is sent inline during the
request (`config/email.php`). Log rotation config lives in `scripts/logrotate`.

---

## Part 2 — Context & ecosystem

### Contributor / agent docs present

| File | What it encodes |
|---|---|
| `CLAUDE.md` | The canonical rulebook: two-layer feature pattern, permissions model, security plumbing, schema+migration rule, escaping rules, timezone, cookie settings. |
| `DEPLOYMENT.md` | Pipeline setup (secrets, environments), staging/production flow. |
| `README.md` | Install, Apache vhost, API list, troubleshooting, changelog. |
| `.github/copilot-instructions.md` | Older, shorter agent guide covering the same patterns. Where it and `CLAUDE.md` differ, trust `CLAUDE.md`. |
| `2FA_README.md`, `MIGRATION_GUIDE.md`, `VERIFICATION_REPORT.md`, `userguide.md` | Feature notes, the organisations→committees migration, an earlier README/schema audit, the end-user guide. |
| `android/README.md`, `word macro/README.md` | Client setup. |

### Developer gotchas

1. **Never rely on `output_buffering`.** Do redirects/`header()`/session work before any HTML. The test server runs with buffering off to catch it; CI runs with it on (`CLAUDE.md`, `pipeline.yml` `ini-file: production`).
2. **Integration tests wipe a database.** The name must contain `test` or the suite refuses (`scripts/test.sh#L12-L13`). Inside Docker the test runner deliberately ignores `BOARD_DB_*` so it can't hit the dev DB (`scripts/test.sh#L21-L26`).
3. **`schema.sql` is not regenerated from migrations.** Keep both in step by hand.
4. **Config changes don't deploy.** New `define()`s need a safe default (`defined('X') ? X : …`) and a note in the PR; `deploy.sh` warns, and in CI strict mode **refuses to deploy** until someone applies the change and runs `--done` (`scripts/deploy.sh#L14-L18`).
5. **`.htaccess` doesn't deploy either** — that's why security headers are sent from PHP (`config/auth.php#L66-L95`).
6. **New endpoints/pages are auto-tested.** `SmokeTest` globs `api/*.php` and `*.php` and asserts 401-for-strangers / no crash for admin (`tests/Integration/SmokeTest.php#L24-L36`). A new endpoint that fatals on a plain GET will fail CI.
7. **Untracked Android build output** (`android/app/build/`, Gradle wrapper) is sitting in the working tree at this snapshot — don't commit `build/`.
8. **Browser JS is untested.** Exercise UI changes by hand (`CLAUDE.md`).

### Ecosystem as visible from disk

```
             ┌── Browser (pages + inline JS, session cookie)
 api/*.php ──┼── Word VBA macros (X-API-Key)      word macro/
             └── Android app (X-API-Key)          android/
```

The Android app and Word macros are separate deliverables that depend on the
API contract (field names, `whoami.php`, permission names). Renaming an API
field or permission can break them without any test failing in this repo.

---

## Part 3 — Architectural blueprint

### Level 1 — system context

```mermaid
flowchart LR
  clerk([Clerk / Admin / Member / Viewer]) -->|HTTPS| cf[Cloudflare]
  word([Word VBA macros]) -->|X-API-Key| cf
  droid([Android app]) -->|X-API-Key| cf
  cf --> app[Together in Council<br/>Apache + PHP]
  app --> db[(MySQL)]
  app -->|links only| sp[SharePoint]
  app -->|SMTP| zoho[Zoho mail]
  app -->|SDK| claude[Anthropic API]
  app -->|k-anonymity| hibp[Have I Been Pwned]
  gh[GitHub Actions] -->|Tailscale + SSH| app
```

### Level 2 — containers inside the app

```mermaid
flowchart TB
  subgraph Docroot
    pages[Pages *.php<br/>+ inline JS] -->|apiCall| api[api/*.php]
    exports[export/*.php]
    api --> inc[includes/*_helpers.php]
    exports --> inc
    pages --> hdr[includes/header.php]
    hdr --> auth
    api --> auth[config/auth.php]
    exports --> auth
    auth --> cfg[config.php<br/>session_start]
    auth --> dbc[database.php<br/>getDBConnection]
    auth --> tfa[twofactor.php] --> qr[libs/phpqrcode]
    exports --> tcpdf[vendor/ TCPDF]
    inc --> sdk[vendor/ Anthropic SDK]
  end
  dbc --> mysql[(MySQL)]
```

### Level 3 — a write request's lifecycle

```mermaid
sequenceDiagram
  participant JS as meetings.php JS
  participant API as api/agenda.php
  participant A as config/auth.php
  participant DB as MySQL
  JS->>API: apiCall('agenda.php','POST',{action:'reorder',...})
  API->>A: require auth.php (headers, TZ, session)
  API->>A: requireAuth()
  A->>DB: revalidateSession(): SELECT users row
  A-->>API: 401 / 403 CSRF / 403 PASSWORD_CHANGE_REQUIRED, or continue
  API->>A: requirePermission('manage_agenda')
  API->>DB: rejectIfMinutesApproved() → 409 MINUTES_APPROVED
  API->>DB: verify ids belong to meeting, BEGIN, UPDATE positions + item_number, COMMIT
  API-->>JS: {"success":true,...}
  Note over JS: 401 → login.php, PASSWORD_CHANGE_REQUIRED → change_password.php (app.js#L59-L72)
```

### Layering rules

| Rule | Enforced by |
|---|---|
| Pages call the API; they don't write to the DB directly | Convention (`CLAUDE.md`) |
| Every API write passes `requirePermission()` | Convention + `PermissionsTest` for selected actions |
| Shared logic lives in `includes/`, not per-endpoint | Convention — partly violated (see pitfalls) |
| All SQL through prepared statements | Convention; `ATTR_EMULATE_PREPARES=false` |
| `config/`, `includes/`, `database/`, `scripts/`, `libs/`, `vendor/` never served | `.htaccess#L22` rewrite `[F]` — only if the live `.htaccess` matches |

Nothing automated (no static analysis, no architecture tests) enforces layering.

### Cross-cutting concerns

| Concern | Where | Evidence |
|---|---|---|
| Authentication | Session cookie or `X-API-Key` | `config/auth.php#L399-L487` |
| Authorisation | `PERMISSIONS` map; `ROLE_HIERARCHY` | `config/auth.php#L326-L387` |
| CSRF | Origin / `Sec-Fetch-Site` check on cookie writes | `config/auth.php#L290-L313` |
| Session revalidation | Per-request user reload + `session_version` | `config/auth.php#L232-L282` |
| Throttling | `auth_attempts` table | `config/auth.php#L112-L171` |
| Password policy | ≥12 chars + HIBP check | `config/auth.php#L171-L230` |
| Security headers | CSP / HSTS / XFO from PHP | `config/auth.php#L74-L95` |
| Config | PHP constants, env overrides for DB/URL/breach check | `config/config.php`, `config/database.php` |
| Secrets | Hand-edited live config; `ANTHROPIC_API_KEY` env; 2FA secrets optionally encrypted (`TWOFACTOR_ENCRYPTION_KEY`) | `config/config.php#L24-L53` |
| Logging | `error_log`, optional `APP_ERROR_LOG`; `scripts/logs.sh` | `config/auth.php#L14-L19` |
| Error handling | `publicErrorMessage()` ref ids; `sendApiFatalError()` JSON safety net | `config/auth.php#L28, L319` |
| Output escaping | `htmlspecialchars` server-side; `escapeHtml`/`safeUrl` client-side | `assets/js/app.js#L16-L43` |
| Timezone | `Australia/Sydney`, set once | `config/auth.php#L3` |
| Metrics / tracing / feature flags | **None** | — |

### Inferred architectural decisions

| Decision | Why `[INFERRED]` |
|---|---|
| No framework, no build step | Small team, cheap shared hosting, deploy-by-rsync. |
| Documents are SharePoint links, not uploads | Removes file-storage risk; `migration_remove_local_document_storage.sql`. |
| API keys auth centrally in `auth.php` | One change made every endpoint usable by Word and Android. |
| `Assistant` role ranked with Viewer, granted explicitly | An LLM client must never inherit privileges via `hasRole()` (`config/auth.php#L331-L334`). |
| Live config never synced | Production secrets must not be overwritten from a dev checkout. |
| Approved minutes freeze the meeting record | Legal/governance integrity; 409 `MINUTES_APPROVED`. |
| Claude returns suggestions only | Human stays the writer; the browser saves through normal permissioned endpoints. |

### Governance & enforcement

- CI test gate on PRs and `main` (enforcement `[UNVERIFIED]`, see Part 1).
- Production environment approval (configured in GitHub, `[UNVERIFIED]`).
- `DEPLOY_STRICT=1` blocks deploys with pending migrations/config.
- Deploy `flock` so staging and production don't race on the shared checkout (`action.yml#L46-L49`).
- No CODEOWNERS file.

### How to add a feature

1. **Schema:** edit `database/schema.sql` **and** add `database/migration_add_<feature>.sql`.
2. **Permission:** add `'do_thing' => [roles]` to `PERMISSIONS` (`config/auth.php#L338`). Keep `Assistant` out unless deliberate.
3. **API:** copy the boilerplate from an existing endpoint; `requireAuth()`, then `requirePermission('do_thing')` before writes; prepared statements; `publicErrorMessage()` on catch; call `rejectIfMinutesApproved()` if it touches the meeting record.
4. **Shared logic:** put it in `includes/<area>_helpers.php` if exports or another endpoint need it.
5. **UI:** expose the permission in `getAuthJsVars()` (`includes/header.php#L129`), gate with `hasPermission()` in JS, render with `escapeHtml()`.
6. **Tests:** add a role test in `tests/Integration/PermissionsTest.php`; `SmokeTest` covers the new file automatically.
7. **Config:** new constant → safe default + PR note.
8. Run `scripts/test.sh`, then click through in the browser.

### Common pitfalls

- **Duplicated approved-minutes checks.** `includes/minutes_lock.php` is the shared helper, but `api/resolutions.php#L50`, `api/procedural_proposals.php#L55` and `api/agenda_item_departures.php#L27` each define their own copy. Change the rule in all four.
- **Duplicated item-number formatting.** `formatAgendaItemNumber()` and `renumberAgenda()` exist (`includes/agenda_helpers.php#L33,L52`), yet the same `sprintf` format is repeated 12 times in `api/agenda.php` (reorder/create) and twice in `api/agenda_submissions.php`. Change all of them together, or refactor to the helper.
- **Item number format.** The code produces `SHORTCODE.YY.MM.NN` when the meeting type has a shortcode, else `YY.MM.NN` — two-digit month and zero-padded sequence (`includes/agenda_helpers.php#L33-L38`, unit test `tests/Unit/AgendaHelpersTest.php#L21-L22`: `'SC.26.11.12'`).
- **Interpolating text into `onclick`.** Pass ids only (`CLAUDE.md`).
- **Echoing `$e->getMessage()`.** Use `publicErrorMessage()`.

---

## Subsystem deep-dives

### 1. Authentication, session and permission pipeline (`config/auth.php`)

The single most important file. Including it has side effects: sets the
timezone, loads config (which starts the session unless an `X-API-Key` header is
present — `config/config.php#L99-L116`), redirects the error log, and sends
security headers (`config/auth.php#L95`).

**Identity resolution** (per request, memoised with `static`):

```mermaid
flowchart TD
  r[Request] --> s{session user_id?}
  s -- yes --> v[revalidateSession:<br/>reload users row]
  v -- active and session_version matches --> U[user from session]
  v -- else --> wipe[clear session, regenerate id] --> k
  s -- no --> k{X-API-Key header?}
  k -- yes --> h[sha256 → api_keys JOIN users<br/>not revoked, user active]
  h -- found --> K[user from key; touch last_used_at]
  h -- no --> anon[anonymous]
  k -- no --> anon
```

- `revalidateSession()` (`#L254-L282`) makes role changes, deactivation and password changes take effect on the next request. `bumpSessionVersion()` (`#L232`) is the "sign out everywhere" lever.
- `currentApiKeyUser()` (`#L399-L440`) — keys are stateless; no session cookie is created for them.
- `requireAuth()` (`#L663-L680`): 401 `AUTH_REQUIRED` → CSRF check → 403 `PASSWORD_CHANGE_REQUIRED`.
- `requirePermission()` (`#L702`) → `hasPermission()` (`#L508`) is a pure lookup of the role in `PERMISSIONS[$action]`. `hasRole()` (`#L489`) compares ranks; `Assistant = 1` so it never passes a rank check.

**Login state machine** (`login()` `#L720`, `completeTwoFactorLogin()` `#L825`):

```mermaid
stateDiagram-v2
  [*] --> Anonymous
  Anonymous --> Throttled: ≥10 fails/account or ≥50/IP in 15 min
  Anonymous --> PendingTwoFactor: password ok, 2FA enabled
  Anonymous --> SignedIn: password ok, no 2FA
  PendingTwoFactor --> SignedIn: TOTP ok
  PendingTwoFactor --> Anonymous: ≥5 bad codes in 15 min (verify_2fa.php#L50) / cancel
  SignedIn --> MustChangePassword: must_change_password set
  MustChangePassword --> SignedIn: change_password.php
  SignedIn --> Anonymous: logout / deactivated / session_version bumped
```

Password reset (`#L1082-L1210`) is throttled per email (3/h) and per IP, uses
expiring tokens (`PASSWORD_RESET_TOKEN_EXPIRY`, 1 h) and a stateless HMAC CSRF
token from `CSRF_SECRET` so it works behind Cloudflare.

**Tests covering this:** `tests/Integration/SecurityTest.php` (11 tests: headers,
cross-site write blocked, same-origin write allowed, default admin forced to
change password, invalid key rejected, deactivated user's key stops working
immediately, contact redaction, 2FA/redirect/reset edge cases) and
`tests/Unit/AuthPolicyTest.php` (8).

### 2. Meeting record: agenda, attendance, quorum, and the approved-minutes lock

**Agenda structure.** `agenda_items` has `position`, `parent_id`,
`sub_position`, `item_number`. One level of nesting. Sub-items take their
parent's number plus a letter suffix from `numberToLetterSuffix()`
(`a…z, aa…`, `includes/agenda_helpers.php#L13-L23`).

**Reorder** (`api/agenda.php#L71-L265`): one POST with the full ordered id
list. It checks the meeting exists, rejects if minutes are approved, verifies
every id belongs to that meeting, then in a single transaction walks the list,
processing a child's parent first if needed, and rewrites `position`,
`sub_position`, `parent_id` and `item_number` for every row. Deletes and
meeting-date changes call `renumberAgenda()` instead (`api/agenda.php#L527,L572`,
`api/meetings.php#L249`), which rebuilds numbers from stored order.

**Quorum** (`includes/quorum_helpers.php`): present = attendees with status
`Present` or `Late`; required = `meetings.quorum_required` if set, else
`ceil(active members of the meeting type × 0.5)`; zero required counts as met.
`recalculateQuorum()` persists `meetings.quorum_met` and is called from
`api/attendees.php` only — anything else that changes attendance must call it too.

**Lock.** Once `minutes.status = 'Approved'`, writes to agenda, attendance,
resolutions, procedural proposals and departures return **409**
`MINUTES_APPROVED`. Exceptions by design: resolution `set_category` (an index,
`api/resolutions.php#L39`) and action items (not part of the record).
Re-opening Approved minutes is allowed for `manage_minutes` and is logged as an
`AUDIT:` line (`api/minutes.php#L179-L190`).

```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> Review
  Review --> Draft
  Review --> Approved: manage_minutes
  Approved --> Published
  Approved --> Review: re-open (AUDIT log)
  note right of Approved
    agenda / attendance / resolutions /
    proposals / departures → 409
  end note
```

The Assistant role (`draft_minutes`) may create minutes and edit content only
while `Draft`; any status change needs `manage_minutes`.

### 3. Agenda submissions → agenda items (`api/agenda_submissions.php`, 430 lines)

Members with `submit_agenda_item` propose an item for an upcoming `Scheduled`
meeting from `submit_agenda.php`, attaching a SharePoint link to a report
written in `assets/templates/Agenda_Item_Report_Template.dotx` (generated by
`scripts/build_report_template.js`). The URL goes through
`normaliseSharePointUrl()` (`includes/document_helpers.php#L26`), which rejects
backslash/`@`/whitespace tricks and enforces `SHAREPOINT_TENANTS`.

```mermaid
flowchart LR
  m[Member: submit_agenda.php] -->|POST| s[(agenda_submissions<br/>Pending)]
  s -->|Clerk declines| d[Declined]
  s -->|Clerk accepts<br/>manage_agenda| a[Append top-level agenda_item<br/>numbered as in agenda.php]
  a --> p[Submitter → presenter]
  a --> doc[Report → documents row, type Report]
```

Watch for: `SHAREPOINT_TENANTS` is empty by default, which allows **any**
`*.sharepoint.com` host (`config/config.php#L15-L18`) — production should set it.

### 4. In-app Claude (brief)

`api/claude.php` → `includes/claude_helpers.php#L50` `claudeJson()`: structured
output via the Anthropic SDK, model `CLAUDE_MODEL` (`config/config.php#L28`),
key from `ANTHROPIC_API_KEY` env or constant. Gated by `canUseClaude()` — a
username allow-list (`CLAUDE_ALLOWED_USERS`), **not** a role — plus the normal
permission. Meeting data is wrapped in tags and treated as data; returned ids
are validated against the meeting; the SDK's auth/rate-limit/connection errors
map to user-facing messages (`#L71-L83`). If `vendor/autoload.php` is missing,
`claudeSetupProblem()` reports it instead of fataling.

---

## Confidence assessment

| Area | Rating | Note |
|---|---|---|
| Auth / permissions / security plumbing | High | Read directly in `config/auth.php` |
| Commands inventory | High | Read from `scripts/`, CI; lint run locally and passed |
| Test suite contents | High | Counted test methods |
| Unit/integration suites pass at this snapshot | Unverified | Not run (needs `tests/vendor` + DB) |
| CI enforcement / production approvals | Unverified | GitHub settings, not on disk |
| Production PHP/MySQL versions | Unverified | Not recorded in repo |
| Agenda numbering, quorum, lock | High | Read code + unit tests |
| Agenda submissions flow | Inferred | From `CLAUDE.md` + headers; acceptance internals skimmed, not traced line-by-line |
| Android / Word clients | Inferred | From their READMEs and Gradle files only |
| EOL statuses | Inferred / Unverified | No remote lookups made |

## Footnotes — key files

- `CLAUDE.md` — project rulebook; most conventions here come from it.
- `config/auth.php` — identity, permissions, CSRF, throttling, headers, errors.
- `config/config.php` — constants; session cookie setup and `session_start()`.
- `config/database.php` — `getDBConnection()` and env overrides.
- `database/schema.sql` — current schema (20 tables).
- `api/agenda.php` — numbering and the reorder contract.
- `includes/agenda_helpers.php` — `formatAgendaItemNumber`, `renumberAgenda`, letter suffixes.
- `includes/quorum_helpers.php` — quorum rules.
- `includes/minutes_lock.php` — approved-minutes 409.
- `api/minutes.php` — status transitions, re-open audit.
- `includes/claude_helpers.php` — SDK wrapper.
- `assets/js/app.js` — `apiCall`, `escapeHtml`, `safeUrl`, client `hasPermission`.
- `scripts/test.sh`, `tests/phpunit.xml` — test entry points.
- `scripts/deploy.sh` — what is and isn't synced; strict mode.
- `.github/workflows/pipeline.yml`, `.github/actions/deploy/action.yml` — CI/CD.
- `docker-compose.yml`, `docker/Dockerfile` — dev environment.
- `.htaccess` — served/blocked paths (not auto-deployed).
- `android/README.md`, `word macro/README.md` — API-key clients.
