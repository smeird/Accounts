# Setup

## Requirements

- Ubuntu 26.04 LTS with Nginx and PHP 8.5-FPM for production
- PostgreSQL and PDO PostgreSQL
- cURL, mbstring, ZIP, XML, OpenSSL, JSON, sessions and zlib in PHP; `pdo_sqlite` for the isolated tests
- Node.js/npm only for development asset builds and JavaScript tests; committed assets need no production build

## Existing production installation

The hosted deployment serves [newaccounts.smeird.com](https://newaccounts.smeird.com/) from `/var/www/newaccounts` and tracks `origin/main`.

| Component | Hosted configuration |
| --- | --- |
| Nginx | `/etc/nginx/sites-enabled/newaccounts` |
| PHP-FPM pool | `/etc/php/8.5/fpm/pool.d/newaccounts.conf` |
| PHP-FPM socket | `/run/php/php8.5-fpm-newaccounts.sock` |
| Runtime and checkout owner | `newaccounts`; Nginx connects as `www-data` |
| Database | PostgreSQL; pool credentials stay outside the checkout |
| Frontend cache policy | `/etc/nginx/snippets/accounts-frontend-cache.conf` |

Use **System → Application Updates** for a guarded update. On the managed host, the interactive deployment account also has `update-newaccounts`. Check the deployed commit and database schema after updating.

```bash
sudo -u newaccounts git -C /var/www/newaccounts status --short
sudo -u newaccounts git -C /var/www/newaccounts log -1 --oneline
sudo nginx -t
sudo systemctl status nginx php8.5-fpm postgresql
```

The Nginx site serves only the application's entry points and assets; any other file in the checkout returns 404. After changing the site block or the cache snippet, check from outside the host that a repository file such as `/AGENTS.md` returns 404 and that pages carry the security headers:

```bash
curl -sI https://newaccounts.smeird.com/AGENTS.md | head -1
curl -sI https://newaccounts.smeird.com/frontend/instant.html | grep -iE 'strict-transport|x-frame|x-content-type'
```

## Fresh Ubuntu installation

The [README quick install](../README.md#fresh-ubuntu-installation) provisions a new Accounts instance on Ubuntu 26.04 LTS using the distribution packages. Before running it:

1. Point a public DNS record at the host and allow inbound TCP ports 80 and 443 through the firewall and any cloud security group. Keep SSH access available.
2. Confirm outbound HTTPS access and at least 2 GiB free under `/var`.
3. Leave `/var/www/newaccounts`, the `newaccounts` runtime identity, the `accounts` database and the `accounts_app` database role for the installer to create. Use the existing-installation procedure on a managed host.

Run from an interactive SSH or local terminal:

```bash
curl -fsSL https://raw.githubusercontent.com/smeird/Accounts/main/deploy.sh | sudo bash
```

The installer reads passwords from the terminal, generates a database password and writes it to the root-only PHP-FPM pool file outside Git. The temporary Nginx host serves only the ACME challenge during certificate issuance. After provisioning PostgreSQL and the first user, the installer validates PHP-FPM and Nginx and enables HTTPS. HTTP redirects to HTTPS, with the challenge path available for renewal. Host firewall and operating system maintenance are managed separately.

On a failed installation, review `/var/log/accounts-installer.log` and correct the reported problem before retrying. The installer attempts to remove the application resources it created. OS packages and issued certificates may remain for reuse. Certificate renewal is managed by `certbot.timer`; the deploy hook validates and reloads Nginx. PDF email delivery requires a separate mail transport.

```bash
sudo nginx -t
sudo php-fpm8.5 -t
sudo systemctl status nginx php8.5-fpm postgresql certbot.timer
sudo certbot renew --dry-run
```

After sign-in, check **System → Database Health** and store a backup securely off-device.

## Database configuration

The live pool passes a PostgreSQL `DB_DSN`, `DB_USER` and `DB_PASS` to PHP. Keep the pool root-owned and readable only by root. A manual pool may use the individual connection fields instead of a DSN.

```ini
clear_env = yes
env[DB_DSN] = "pgsql:host=localhost;port=5432;dbname=accounts;sslmode=prefer"
env[DB_USER] = accounts_app
env[DB_PASS] = "replace_with_the_database_password"
```

The alternative fields are `DB_HOST`, `DB_PORT` (normally 5432), `DB_NAME`, `DB_USER`, `DB_PASS` and optional `DB_SSLMODE` (defaults to `prefer`). PHP can infer the passkey origin and relying-party hostname from HTTPS; set `PASSKEY_ORIGIN` and `PASSKEY_RP_ID` explicitly if a proxy prevents that. `DB_DSN=sqlite::memory:` is for isolated tests.

PHP-FPM pool variables apply to web requests. For CLI tasks, securely supply the same destination credentials to the command separately. Revalidate and reload PHP-FPM after changing its pool configuration.

## Restoring an application backup

1. Use **System → Backup & Restore** to make a complete backup of the source workspace. Stop source writes before taking the final export for a migration.
2. Prepare a separate PostgreSQL installation, then restore the backup in **System → Backup & Restore**. With the destination connection configured, a local administrator can also restore from the CLI:

   ```bash
   php php_backend/public/restore.php /secure/path/accounts-final.json.gz
   ```

3. Versioned backups must use the recognised application format, currently version 8. Older application backups may omit newer sections. Test the actual backup on a disposable destination before a migration.
4. Verify Database Health, users, account totals and balance dates, transaction counts and amounts, transfer/IGNORE exclusions, taxonomy, projects, budgets and saved planners. An existing passkey requires its original HTTPS hostname and relying-party identity. Keep password recovery available and test passkeys separately.
5. Switch traffic after verification and retain the export securely off-device.

## Manual installation and local development

Install PostgreSQL and PHP 8.5 with the modules listed above. The following database-creation commands assume a Debian-style PostgreSQL administrator named `postgres`; adapt the administrator command for your platform:

```bash
sudo -u postgres createuser --pwprompt accounts_app
sudo -u postgres createdb --owner=accounts_app accounts

git clone https://github.com/smeird/Accounts.git
cd Accounts
export DB_HOST=localhost DB_PORT=5432 DB_NAME=accounts DB_USER=accounts_app DB_SSLMODE=prefer
unset DB_DSN
printf 'Database password: '
IFS= read -r -s DB_PASS
printf '\n'
export DB_PASS
```

These shell exports are for this terminal only. For production, configure the same connection in the PHP-FPM pool outside the checkout. Confirm the destination is new and empty before running the next command: **it drops and recreates all application tables**. Use Database Health for an existing installation.

```bash
php php_backend/create_tables.php
```

Create the first user explicitly; `index.php` is a sign-in page, not a registration wizard. From the repository root, in the same terminal:

```bash
printf 'Initial username: '
IFS= read -r ACCOUNTS_ADMIN_USER
printf 'Initial password (use at least 12 characters): '
IFS= read -r -s ACCOUNTS_ADMIN_PASSWORD
printf '\n'
export ACCOUNTS_ADMIN_USER ACCOUNTS_ADMIN_PASSWORD
php -r 'require "php_backend/models/User.php"; User::create(getenv("ACCOUNTS_ADMIN_USER"), getenv("ACCOUNTS_ADMIN_PASSWORD"));'
unset ACCOUNTS_ADMIN_USER ACCOUNTS_ADMIN_PASSWORD
php -S localhost:8000
```

Open `http://localhost:8000/` and sign in. Do not open frontend files directly from disk. Localhost is the development exception for passkeys; production needs trusted HTTPS. Add further users under **System → Users**. Use Nginx and PHP-FPM for production.

For a manual production installation, configure Nginx with trusted HTTPS, a Unix socket for the dedicated PHP-FPM pool, and body limits aligned with the pool’s upload and POST limits. Serve only the root application entry points, `frontend/`, the root service worker and icons, and `php_backend/public/` endpoints. Keep dotfiles, private backend code and uploads outside public routing. Apply the [cache policy](#cache-behaviour) and test the configuration before exposing the site.

## Upgrades

1. Back up the database and any uploaded/configuration assets outside Git.
2. Prefer **System → Application Updates**: check, review the offered change, then install. It fetches and rechecks before a clean fast-forward of the currently checked-out branch. Keep production on `main`. For a manual deployment, fetch `origin`, verify the checkout is clean, and merge `origin/main` with `--ff-only`; never reset over local changes.
3. Run any release-specific migration documented in the README.
4. Open **System → Database Health** and review the audit.
5. Review and apply the catalogue-generated structural repairs required by your release. The one-off taxonomy recovery tools are direct administrative URLs, not normal sidebar tasks; see [Tag Taxonomy Rebuild](TagTaxonomyRebuild.md). Do not run the fresh-install schema reset during an upgrade.
6. If service configuration changed, validate and reload Nginx and PHP-FPM as needed. Verify the production site.

### Passkeys after migration

Passkeys require HTTPS in production and are included in a complete logical backup. After migration, verify an existing passkey and keep password access available as a recovery route.

Do not use `git pull --allow-unrelated-histories` to repair a deployment directory. If the directory is not descended from this repository, preserve its configuration and uploads, then deploy a clean clone.

### Transaction identity migration

Installations predating the current importer must run:

```bash
php php_backend/migrations/20260814_transaction_identity.php
```

This removes the legacy uniqueness rule that could reject legitimate matching same-day transactions while retaining per-account bank-FITID protection.

## Cache behaviour

Page shells use `no-store` and local CSS, JavaScript, JSON, manifests and the service worker require revalidation. The PHP application sets its own cache policy on authenticated responses and sign-in pages.

For a root-hosted Nginx installation, install `scripts/nginx-frontend-cache.conf` as `/etc/nginx/snippets/accounts-frontend-cache.conf` and include it inside the Accounts server blocks after their dot-file deny rules. Keep the PHP-FPM handler. Adapt the paths for a prefix-hosted installation. When the snippet changes, update the installed copy, run `nginx -t`, reload Nginx, and inspect the response headers:

```bash
curl -fsSI https://newaccounts.smeird.com/frontend/index.html
curl -fsSI https://newaccounts.smeird.com/frontend/js/menu.js
curl -fsSI https://newaccounts.smeird.com/frontend/manifest.webmanifest
curl -fsSI https://newaccounts.smeird.com/sw.js
```

Expect `no-store` on HTML and `must-revalidate` on the other responses. The manifest should have content type `application/manifest+json`. Static HTML retains its cache-control meta tag as a fallback.

### In-application updates for a private repository

Keep deployment SSH keys under the authorised deployment account. For a private checkout that needs the helper, confirm that the checkout is clean and that its deployment account can fetch the matching branch. Replace `deployment-user` with that account and pass the PHP-FPM pool user as the third argument:

```bash
sudo -u deployment-user git -C /var/www/newaccounts status --short
sudo -u deployment-user git -C /var/www/newaccounts fetch --prune origin main
sudo bash /var/www/newaccounts/scripts/install-application-update-helper.sh /var/www/newaccounts deployment-user newaccounts
```

The first command must print nothing. The installer creates `/usr/local/sbin/accounts-application-git`, a root-only configuration file, and one narrow sudoers entry. The helper runs GitHub access as the deployment user but accepts only the exact inspection, fetch and fast-forward commands generated by **System → Application Updates**. It never accepts a repository path, remote URL, reset, checkout, arbitrary shell command or non-fast-forward merge from the browser.

After installing it, open **System → Application Updates** and run **Check now**. If either helper source changes in a future release, deploy that release normally and re-run the installer so the protected system copy receives the reviewed update.

## Testing

The main suite uses SQLite in memory:

```bash
php tests/run_tests.php
```

Run all frontend regression tests:

```bash
for test_file in frontend/js/*.test.js; do node "$test_file"; done
```

Run syntax and whitespace checks:

```bash
find . -path './vendor' -prune -o -path './node_modules' -prune -o -name '*.php' -print0 | xargs -0 -n1 php -l
git diff --check
```

Check installer validation and, when ShellCheck is installed, its static analysis:

```bash
bash tests/deploy_installer_test.sh
shellcheck deploy.sh
```

UI changes also require browser verification at desktop and mobile widths. Confirm loading, populated, empty and error states; filters; chart rendering; scrolling; and absence of horizontal document overflow.


## iPhone web app

Use the installation’s existing HTTPS hostname, with a trusted certificate. The iPhone must be able to reach that server through your network or VPN. In Safari choose **Share → Add to Home Screen** (possibly under **More**), leave **Open as Web App** enabled if offered, then launch the Accounts icon. Installation does not move the database onto the phone. Sign in using a registered passkey or the password/TOTP fallback; manage passkeys in **System → Users**.

Phones route to the dedicated **Overview / This month / Search** product. Sign-in uses a matching full-screen light/dark presentation, including recovery inside the installed app; the shared passkey, password, verification-code and original-user checks are unchanged. The phone sign-in does not automatically open the keyboard. Choose **Options → Full website** for imports, planners or administration; installation is optional and ordinary Safari works too. The full website retains its responsive desktop navigation. See [Phone Interface](PhoneInterface.md).

The dedicated phone manifest is `frontend/phone.webmanifest`; the shared sign-in/full-site manifest is `frontend/manifest.webmanifest`. Its relative paths support root and subdirectory installations. `sw.js` lives at the installation root so its scope includes login and frontend pages. Nginx must serve it as JavaScript and the manifest as `application/manifest+json`. Both must be same-origin and reachable without authentication. Existing API authentication remains enforced by PHP.

The service worker stores only `frontend/offline.html`, which contains no account data. All application navigations remain network-first with `no-store`; APIs, uploads, downloads and non-GET requests bypass the worker. No financial records, session tokens or form drafts are written to Cache API, IndexedDB or browser storage. If you lose connection during a write, inspect its current server state before retrying. Requests are never queued or automatically replayed.

On session expiry, keep the original app window open. Choose **Sign in here** and complete authentication in the recovery panel. Its same-origin sign-in frame shares the installed app’s cookie store; a separate Safari window may not, because [WebKit isolates installed web-app storage](https://webkit.org/blog/14787/webkit-features-in-safari-17-2/). The app checks the restored session before returning to your edit. **Continue after signing in** also lets you check an already restored session. **Start again at sign-in** leaves the current page and may discard unfinished edits. The original form is retained in memory, and recovery requires the same account. iOS may discard a suspended app at any time, so this is not a durable draft backup. Save before closing the app. Existing passkey and one-time-code semantics are unchanged.

Returning after a background absence exceeding 30 seconds, restoring a browser history page, or reconnecting checks the session. A statement-import revision determines whether data changed: unchanged sessions stay quiet. An import that creates transactions/accounts or changes the stored balance/date advances this revision atomically; failed or unchanged imports do not. When a changed revision is detected, the dedicated phone view refreshes, and full-site pages opted into `data-resume-refresh` reload. Other pages offer an explicit refresh action. Unfinished tracked edits or a busy phone classification editor defer the refresh until it is safe. The revision is kept in memory, not device storage. Other kinds of edits are not covered by this import signal; use manual refresh for them. Transaction, Budget, Pension and Mortgage forms protect unfinished edits; use `data-preserve-edits` for additional editable forms and call `AppWeb.markSaved(form)` only after a successful save. The shared inactivity timer locks on its original deadline when iOS resumes a suspended window.

App updates are offered explicitly when a new worker is ready; save unfinished edits before choosing **Update**. Increment the worker’s public-cache version when changing the offline screen. This refreshes the browser experience only; the existing guarded Application Updates page remains the deployment authority. To remove a broken worker during development, use Safari’s Web Inspector service worker controls or clear website data, then reopen the site online.

### Importing a statement from iPhone Files

In the dedicated phone interface, choose **Options → Full website**, then **Transactions → Import Transactions**. Browse to the downloaded `.ofx` or `.qfx` statement and submit it. Up to 20 files can be selected. Extension checks are case-insensitive; the native picker is deliberately unfiltered, because iOS type recognition can otherwise grey out valid statements. JavaScript and the server still reject unsupported extensions. The user confirmed this fix on a physical iPhone on 24 October 2026.

If a file is still unavailable, make sure it is downloaded locally in Files. Copy a cloud-provider file to **On My iPhone** and retry. Refresh an already open import page after an upgrade. Do not rename a PDF/CSV to OFX; obtain the bank’s actual OFX/QFX export. After import, use the exact imported-entry links; their session-owned evidence expires after two hours and never expands to the full ledger silently.

### Physical iPhone verification

Automated Chromium and WebKit checks cover phone layouts, navigation, the classification sheet, session recovery, selected OFX files, CSV/Excel downloads and transaction evidence. Chromium also exercises actual offline navigation; Playwright’s WebKit offline emulation can fail before dispatching to the service worker, so verify that path on the device.

Before production rollout, check on your iPhone:

1. Install from Safari, confirm the icon and standalone window, then relaunch from the Home Screen.
2. Sign in using Face ID/passkeys, and separately test password plus six-digit verification-code AutoFill.
3. Check top/bottom safe areas, text enlargement, keyboard dismissal, portrait/landscape and VoiceOver navigation.
4. Edit a transaction, background the app past the configured session timeout, sign in again and confirm the edit is still present. Verify a different user cannot continue it.
5. Select an OFX/QFX file from Files, import it once, and inspect the result. Check CSV, Excel and timestamped PDF downloads in Files or the share/open interface offered by iOS.
6. Follow a dashboard amount into its exact transaction evidence, then use Back.
7. Disable connectivity, attempt navigation and confirm the public offline screen. Reconnect and retry; verify no write or import is repeated automatically.
8. Deploy an update, save edits, and accept the update offer. Check Glass/Paper on the full website and light/dark on the dedicated phone interface.
9. Return without importing and confirm no refresh prompt. Import a changed statement in another window, return after 30 seconds and confirm the figures refresh. Repeat with an unsaved classification and confirm the draft is preserved. An unchanged duplicate import should not trigger a refresh.

Installer shell syntax, validation/self-tests and static policy checks can be run locally. Fresh Ubuntu provisioning, DNS, HTTPS issuance and reboot recovery require a separate end-to-end test; see [Documentation and release readiness](Documentation.md).
