# Accounts

Accounts is a self-hosted personal finance workspace built with PHP 8.5, PostgreSQL and a responsive HTML/JavaScript frontend. It imports bank activity from OFX/QFX statements, organises transactions through reusable tags and classifications, and turns the ledger into practical dashboards for balances, spending, budgets, forecasts and longer-term decisions.

The interface is organised around six tasks: **Overview**, **Transactions**, **Insights**, **Planning**, **Organise** and **System**. See the [documentation index](wiki/Home.md) or the published [GitHub Wiki](https://github.com/smeird/Accounts/wiki) for development documentation and the [visual style guide](wiki/StyleGuide.md) for UI conventions.

## Product map

### Overview

- **Financial Overview** — the quickest cross-feature view of balances, cash flow, budgets, recent activity and items needing attention.
- **Accounts & Balances** — active account balances, balance dates, recent movement and closed-account management.
- **Monthly Activity** — a statement-style transaction view with clear segment, category, tag and group classifications.

### Transactions

- Atomic multi-file OFX/QFX import with per-file progress and useful completion summaries.
- Duplicate protection based on bank FITIDs and a storage-safe fallback transaction identity.
- OFX ledger-balance handling with statement-date ordering and protection against unreliable zero placeholders.
- Transaction search, saved reports, portable exports, a polished multi-sheet Excel financial workbook, and printable/PDF reporting.
- Assisted transfer matching. Confirmed transfers remain in the ledger but are excluded from income, expenditure, budgets, projects and forecasts.

### Insights

- **Trends & Comparisons** — one period explorer for monthly, yearly, all-time and custom comparisons across categories, segments, groups and tags.
- **Daily Burn** — observed expenditure converted into a daily rate and broken down by segment. Each month is divided by its actual calendar days, while a separate chart preserves real transaction-day spikes.
- **12-Month Forecast** — expected, conservative and optimistic balance paths based on observed transaction history.
- **Group Analysis** — tag-level outgoings, receipts and net cost for a selected transaction group, with dated transaction evidence.
- **Year in Review**, **Financial Picture**, **Regular Income & Bills**, **Analysis Matrix** and **AI Financial Review**.

### Planning and organisation

- **Planning overview** brings budgets, projects, Pensions & Retirement and Mortgage Planner together. Pension and mortgage plans are saved independently of the bank ledger; illustrative results appear on Financial Overview.

- Monthly category budgets with visual runway/progress bars and optional AI suggestions.
- Project portfolio, comparison board and archive, with fixed-weight priority tiers based on consequence of delay, urgency, asset preservation, financial impact and daily-life impact. Project spending remains linked to transaction groups.
- Reusable tags and aliases so one learned merchant rule can classify similar future transactions without creating a tag per transaction.
- One-screen category and segment assignment workspaces with search and immediate one-click updates.
- In Tagging → AI & automation, use **Auto-assign clear categories** to check all unassigned tags in batches. AI uses tag details and recent transaction examples, links only confident matches to existing categories, and leaves unknowns unassigned. Existing links are preserved; you can stop after the current batch.
- **Tagging workspace** combines the unmatched-transaction inbox, canonical catalogue, deterministic rules, constrained AI assistance and completed rebuild history. Canonical tags can be merged or retired without silently clearing historical classifications, rule usage is measured, and overlapping rule wording requires explicit confirmation.
- **Smart tagging** applies only clear approved-tag matches to frozen transaction batches. Uncertain classifications and proposed merchant rules have separate review controls; AI never creates tags or activates rules automatically. Catalogue definitions and reuse/merge suggestions help keep tags broad. See [Smart tagging](wiki/SmartTagging.md) for review expiry, rule previews and batching.
- **Taxonomy rebuild history** preserves the immutable snapshot, reviewed pattern and cutover audit from the completed catalogue rebuild. The one-off phase tools remain available by direct administrative URL for recovery but are intentionally absent from everyday navigation.
- **AI Data Fix** turns a plain-English tagging problem into a reviewable correction plan, updates only confirmed transaction tags, moves relevant alias rules and retains an emptied source tag as merged audit history.

### Administration

- Passkey-first sign-in with conditional browser discovery, plus passwords and TOTP as fallbacks. Passkeys support Face ID, Touch ID, device PINs and compatible security keys without sending a private key to the server.
- Backup and restore for accounts, public passkey credentials, transactions, classifications, taxonomy staging, projects, budgets and settings.
- Database Health compares the installation with the canonical schema and offers review-first, schema-only repairs.
- The three-phase taxonomy rebuild creates an immutable classification snapshot, stages and reviews a compact AI-assisted vocabulary, then applies it through an atomic, financially reconciled cutover with an audited rollback path.
- Automation Centre, logs, duplicate checks and configurable branding, expanded accent palettes, grouped typography choices, surfaces, spacing, corners, backdrop strength, header scale, animated accent-bar thickness and motion.
- Distinct Glass and Paper workspaces: Glass keeps the expressive layered interface, while Paper presents a flatter, denser document canvas with ruled sections and ledger-style tables.
- Dashboard heroes use a compact financial-brief layout, keeping headline context and supporting metrics while using horizontal space before page height.
- Explicit no-store/revalidation rules prevent stale HTML, CSS and JavaScript after deployments.

## Use on iPhone

Open your installation’s HTTPS address in Safari, then choose **Share → Add to Home Screen** (under **More** if needed). Keep **Open as Web App** enabled if offered. Launch the Accounts icon and sign in using a passkey or your password. The navigation menu also includes an installation guide.

The dedicated phone interface has **Overview**, **This month** and **Search** tabs, neutral light/dark styling and an explicit single-transaction classification editor. Choose **Options → Full website** for imports, planning, taxonomy and administration; that choice lasts for the browser session. Home Screen installation is optional: the same site works in Safari. Phone sign-in and session recovery use a matching full-screen light/dark surface with the same passkey, password and verification-code mechanisms. See [Phone Interface](wiki/PhoneInterface.md). The server must remain reachable. An offline screen and connection status explain when information cannot be refreshed; financial records and unfinished edits are never cached for offline use. An expired session keeps the open form while you sign in again inside the app. Keep that original window open until you have saved.

Returning after more than 30 seconds in the background checks the session quietly. Data refreshes only when an import has changed transactions or balances; unfinished edits defer that refresh. Software updates remain a separate explicit action.

See [iPhone setup and verification](wiki/Setup.md#iphone-web-app) for device checks and troubleshooting.

## Financial rules

- Positive amounts are income; negative amounts are expenditure.
- Confirmed account transfers are excluded from financial totals.
- Transactions using the `IGNORE` tag are excluded from analytical totals.
- Closed accounts retain history but contribute a zero live balance and ignore imported balance updates until reopened.
- Segment reporting prefers the transaction’s segment and falls back to the segment linked through its category.
- Daily Burn divides each calendar month’s observed expenditure by that month’s number of days. It expresses a monthly mortgage as a comparable daily cost without pretending it was transacted every day.

## Architecture

```mermaid
flowchart LR
    Browser[Responsive frontend] -->|Authenticated JSON requests| API[PHP public endpoints]
    API --> Models[Domain and dashboard models]
    Models --> DB[(PostgreSQL)]
    Import[OFX/QFX importer] --> Models
    AI[OpenAI Responses API] --> Models
    Models --> API
    API --> Browser
```

Frontend pages live in `frontend/`. Authenticated JSON endpoints live in `php_backend/public/`, reusable domain logic in `php_backend/models/`, and import/health workflows in `php_backend/services/`. `php_backend/SchemaCatalog.php` is the canonical schema description used by Database Health. See [Architecture](wiki/Architecture.md) for more detail.

## Technology

- PHP 8.5+, PDO and PostgreSQL
- SQLite in-memory for automated tests
- HTML, CSS and vanilla JavaScript
- Highcharts for interactive charts
- Self-hosted Tabulator 6.5.0 for large or interactive grids
- Native semantic responsive tables for statement and account views
- Locally compiled Tailwind utilities, shared application CSS and self-hosted Font Awesome
- OpenAI Responses API for optional AI workflows

## Installation

### Existing production installation

Accounts runs on Ubuntu 26.04 LTS with Nginx, PHP 8.5-FPM and PostgreSQL. The hosted checkout is `/var/www/newaccounts` on `newaccounts.smeird.com`. Use **System → Application Updates** or the host’s `update-newaccounts` command for routine releases. See [Setup](wiki/Setup.md#existing-production-installation) for the service layout and upgrade checks.

### Fresh Ubuntu installation

On a fresh **Ubuntu 26.04 LTS** host, point the public DNS name at the host, allow inbound TCP ports **80** and **443**, keep SSH access available, and ensure at least 2 GiB is free under `/var`. Run from an interactive terminal:

```bash
curl -fsSL https://raw.githubusercontent.com/smeird/Accounts/main/deploy.sh | sudo bash
```

Enter the public hostname, certificate contact email, first username and a password of at least 12 characters. The installer provisions Nginx, PHP-FPM, PostgreSQL and HTTPS. After it finishes, sign in, check **System → Database Health**, and create an off-device backup under **System → Backup & Restore**. To move an existing Accounts workspace, restore its application backup there.

See [Setup](wiki/Setup.md#fresh-ubuntu-installation) for diagnostics and recovery. The installer is for a new instance.

### Manual setup

1. Install PHP 8.5, PDO PostgreSQL and PostgreSQL. Production installs also require PHP cURL, mbstring, ZIP, XML, OpenSSL, JSON and session support.
2. Provide `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASS` and optionally `DB_SSLMODE` to PHP. For production, configure these through the dedicated PHP-FPM pool outside the checkout.
3. **For a new empty database only**, create the schema. This command drops existing application tables; use Database Health for upgrades:

   ```bash
   php php_backend/create_tables.php
   ```

4. Create the first user from the command line using the [complete manual setup guide](wiki/Setup.md#manual-installation-and-local-development). The sign-in page does not register the first user.
5. Serve the repository and sign in through `index.php`:

   ```bash
   php -S localhost:8000
   ```

   Open `http://localhost:8000/`.

After upgrades, open **System → Database Health**. It identifies missing tables, columns, indexes and relationships without modifying transaction records. See [Setup](wiki/Setup.md#database-configuration) for PHP-FPM and database configuration.

For a move between servers, use a complete [application backup and restore](wiki/Setup.md#restoring-an-application-backup).

Existing private-repository deployments can enable **System → Application Updates** without exposing a deployment SSH key to PHP-FPM. Install the root-owned, allowlisted helper once, naming the checkout and the Linux user that already has read access to GitHub:

```bash
sudo bash scripts/install-application-update-helper.sh /var/www/newaccounts deployment-user newaccounts
```

Replace `deployment-user` with the authorised deployment account for your checkout. The helper grants the `newaccounts` PHP-FPM user only the fixed Git status, fetch and clean fast-forward operations used by the application. It refuses arbitrary commands, other repositories, other remotes, branch changes, dirty worktrees and non-fast-forward updates. Re-run the installer after a release changes either helper script, because the installed root-owned copy is deliberately not self-modifying.

The original AI-assisted taxonomy rebuild used **Tag Rebuild Safety**, **Taxonomy Studio** and **Taxonomy Cutover** to create an immutable baseline, stage and review a compact vocabulary, apply classifications atomically, and retire the legacy catalogue without changing financial data. That rebuild is now complete. Its pages and stored evidence remain available for recovery and audit, while normal work happens in **Organise → Tagging → Rebuild history**. See [Tag Taxonomy Rebuild](wiki/TagTaxonomyRebuild.md).

## OFX/QFX import

On a phone, choose **Options → Full website**, then **Transactions → Import Transactions**. Select up to 20 OFX/QFX statements. Lowercase and uppercase extensions are accepted. The picker deliberately has no file-type filter so iPhone Files does not disable valid OFX files; supported extensions are checked after selection and again on the server. This picker fix was confirmed on the user’s iPhone on 24 October 2026.

The authenticated upload endpoint also accepts multipart requests with an existing signed-in session (the following example uses a local cookie jar):

```bash
curl --cookie /secure/path/accounts-session.cookies -F "ofx_files[]=@first.ofx" -F "ofx_files[]=@second.ofx" \
  https://accounts.example.com/php_backend/public/upload_ofx.php
```

The importer normalises encoding, preserves full memos, resolves masked account identifiers where possible, processes every file atomically and reports inserted, duplicate, tagged, categorised and balance-refresh outcomes separately. Institution profiles in `php_backend/profiles/` control bank-specific field normalisation.

## AI configuration

Configure the API token, model, temperature and debug mode under **System → Settings**. Tokens remain server-side and are never returned to the browser. AI features use the OpenAI Responses API with structured JSON output and degrade to manual or deterministic workflows when no token is configured.

## Frontend conventions

New pages must follow the shared system rather than introducing a standalone visual language:

- Render the modern page header with `frontend/js/page_header.js`.
- Use shared glass/solid card surfaces and the readable type scale.
- Honour configured heading, body, table and chart fonts; use the curated grouped catalogue and load only selected web fonts.
- Use native tables for straightforward read-only views and the shared Tabulator adapter for large interactive datasets.
- Use consistent classification colours and a visible key rather than repeating type names inside every pill.
- Provide useful loading, empty and error states, contextual help and accessible labels.
- Verify desktop and mobile layouts and avoid document-level horizontal overflow.

The complete rules and examples are in the [Style Guide](wiki/StyleGuide.md).

### Build frontend assets

Compiled CSS, icons and file-export helpers are committed, so production needs no Node.js build step. After changing Tailwind classes or upgrading frontend dependencies, use:

```bash
npm ci
npm run build:assets
```

The pinned Tailwind 3 build preserves the existing interface. Its safelist derives runtime palette variants from the classes actually used. Keep generated assets and their vendored licences together. Highcharts and optional selected Google Fonts still need their external providers; chart failures must leave numerical evidence usable. Build dependencies are development-only and process trusted repository sources, not uploaded statements.

## Testing

The primary suite uses an in-memory SQLite database and requires no production-data access:

```bash
php tests/run_tests.php
```

Run the web-app policy and safe-login-return checks with `npm run test:web-app`. Run frontend regressions with:

```bash
for test_file in frontend/js/*.test.js; do node "$test_file"; done
```

Validate the Ubuntu installer with:

```bash
bash tests/deploy_installer_test.sh
shellcheck deploy.sh
```

Run `node tests/web_app_refresh_browser.cjs` with Playwright available for isolated import-refresh and session checks (no local server needed).

With Playwright available and a local server running, run `tests/web_app_browser.cjs` and `tests/web_app_files_browser.cjs`; set `ACCOUNTS_TEST_URL` to the server URL and `ACCOUNTS_TEST_BROWSER=webkit` for Safari engine checks. These tests mock APIs and do not change ledger data.

Before merging UI work, also run PHP lint, JavaScript syntax checks, `git diff --check`, and browser verification at desktop and mobile widths.

Documentation maintenance and the current verification limits are recorded in [Documentation and release readiness](wiki/Documentation.md).

## Backups and deployment safety

Use **System → Backup & Restore** for gzipped JSON backups and **System → Export Data** for OFX, CSV and JSON extracts or a complete Excel financial workbook. The Excel export includes a period summary, pivot-style analysis and a filterable transaction ledger; internal transfers and ignored rows remain visible but are excluded from analytical totals. Current full backups use format version 8 and include passkey public credentials, tag-rebuild runs and immutable classification snapshots, pension plans and mortgage plans. Gzip compresses these files; it does not encrypt them. Store them securely off-device and verify a restore into a disposable installation before relying on them. Treat them as sensitive financial data.

Keep credentials and API tokens outside the repository, serve production over HTTPS (required by browsers for passkeys outside localhost), apply the [Nginx cache policy](wiki/Setup.md#cache-behaviour), and deploy from `main`. `PASSKEY_ORIGIN` and `PASSKEY_RP_ID` may be set when a reverse proxy means PHP cannot infer the public HTTPS origin and hostname. Do not use `--allow-unrelated-histories` on a production checkout; preserve configuration/uploads and use a clean clone if the server directory does not share this repository’s history.

### Pension planning

Use **Planning → Pensions & Retirement** to enter pension pots and contributions, explore retirement ages, and compare monthly/daily before-tax income in today’s money and future pounds. Save a plan to show its headline figures on Financial Overview. Existing installations should create the new `pension_plans` table through **System → Database Health**. See [Pensions & Retirement](wiki/Pensions.md) for assumptions and backup guidance.

### Mortgage planning

Use **Planning → Mortgage Planner** to enter one repayment mortgage’s current balance, rate, monthly payment and remaining term. Compare overpayments, model a future rate change, and inspect payoff dates, interest saved and the repayment schedule. Record your current fixed-deal dates for a renewal countdown, projected balance/LTV and saved next-deal payment comparisons. Free public NatWest, HSBC and Barclays collectors show independent last-success/failure status; manual entry remains available and no paid feed is required. Existing installations should create `mortgage_plans` through **System → Database Health**. See [Mortgage Planner](wiki/Mortgages.md) for assumptions and backup guidance.

## Total Assets & Retirement

Use **Planning → Total Assets & Retirement** to combine saved pensions, mortgage and account balances with downsizing and future-income scenarios. Explore annual asset bars from your current age to an editable end age, switch to monthly money in/out, and tap a year for details. Test retirement ages against monthly/daily income, spending targets, pension-access bridges and mortgage repayment age. Enable estimated retirement tax, compare retirement at 60/65/67/70, and test pension-loss, weak-return and inflation scenarios. Save the scenario separately and include Settings, Pensions and Mortgages in backups. See [Total Assets & Retirement](wiki/Total-Assets.md).
