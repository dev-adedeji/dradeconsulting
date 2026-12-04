# Drade Consulting — Deployment & Operations Runbook

Operational guide for deploying and running the Drade Consulting website,
booking/payment system and admin portal on cPanel shared hosting.

- Host account: `vcrjuuhd`
- Web root: `/home/vcrjuuhd/public_html/`
- Config (secrets): `/home/vcrjuuhd/drade-config.php` (**outside** the webroot)
- Private data (logs + counters): a directory **outside** the webroot (the
  `private_dir` config value), e.g. `/home/vcrjuuhd/drade-private/`

---

## 1. Prerequisites

Before first-time provisioning, confirm:

1. **cPanel MySQL database and user** created, with the user granted all
   privileges on the database. Note the DB name, user, password and host.
2. **Mailbox** for the booking/notification address (default candidate
   `booking@dradeconsulting.com.ng`) with **SMTP access** details.
3. **Paystack TEST keys** available: secret key (`sk_test_…`) and public key
   (`pk_test_…`).
4. **SSH/SFTP access working** and the GitHub Actions secrets set so the deploy
   workflow can connect (see §3).

---

## 2. First-time provisioning (ordered)

Do these once, in order.

### Step 1 — Create the MySQL database and user

1. cPanel → **MySQL® Databases**.
2. Create a database, e.g. `vcrjuuhd_drade`.
3. Create a user with a strong password, e.g. `vcrjuuhd_drade`.
4. Add the user to the database with **ALL PRIVILEGES**.
5. Note the credentials: **db_host** (usually `localhost`), **db_name**,
   **db_user**, **db_pass**.

### Step 2 — Import the schema

Import `database/schema.sql` first, then
`database/migrations/001_admin_lockout.sql`.

Via **phpMyAdmin** (cPanel → phpMyAdmin): select the database → **Import** →
choose the file → **Go**. Repeat for the migration.

Via **MySQL CLI**:

```bash
mysql -u vcrjuuhd_drade -p vcrjuuhd_drade < database/schema.sql
mysql -u vcrjuuhd_drade -p vcrjuuhd_drade < database/migrations/001_admin_lockout.sql
```

`schema.sql` is forward-only and idempotent (`CREATE TABLE IF NOT EXISTS`,
`INSERT IGNORE`): it creates `venues`, `bookings`, `availability_blocks`,
`admin_users`, `settings`, `webhook_events` and seeds three venues and the
default settings. `001_admin_lockout.sql` adds the `admin_login_attempts` table
used for admin login/setup lockout.

> If the migration is not run, the app still throttles logins via a file counter
> with a fixed delay; the table just makes the limit authoritative.

### Step 3 — Create the server config (outside the webroot)

Copy the template to the host account's home directory (one level **above**
`public_html/`) and fill in real values:

```bash
cp inc/config.sample.php /home/vcrjuuhd/drade-config.php
chmod 600 /home/vcrjuuhd/drade-config.php
```

Then edit `/home/vcrjuuhd/drade-config.php`. Every key:

| Key | What it is |
| --- | --- |
| `db_host` | MySQL host (usually `localhost`). |
| `db_name` | MySQL database name. |
| `db_user` | MySQL user. |
| `db_pass` | MySQL password. |
| `db_charset` | Connection charset; keep `utf8mb4`. |
| `app_base_url` | Canonical base URL, e.g. `https://dradeconsulting.com.ng`. Drives redirects/callback URL. |
| `paystack_secret_key` | Paystack **secret** key (test `sk_test_…` first). Server-side only. |
| `paystack_public_key` | Paystack **public** key (test `pk_test_…`). |
| `paystack_webhook_secret` | Webhook signing secret. Falls back to the secret key if left blank/placeholder. |
| `smtp_host` | SMTP server hostname. |
| `smtp_port` | SMTP port (465 for implicit TLS/`ssl`, 587 for STARTTLS/`tls`). |
| `smtp_user` | SMTP username (often the mailbox address). |
| `smtp_pass` | SMTP password. |
| `smtp_secure` | `ssl` (implicit TLS) or `tls` (STARTTLS). |
| `booking_email` | From address for outgoing booking email. |
| `notify_email` | Where new booking requests / contact messages are sent. |
| `whatsapp_number` | WhatsApp number in international digits only (no `+`). |
| `whatsapp_enabled` | `1` to show click-to-chat links, `0` to hide them. |
| `private_dir` | Server-writable directory **outside** the webroot for logs and counters. Must exist and be writable. |
| `admin_setup_token` | One-time token (≥ 24 characters) guarding first-admin creation. Self-disable after first admin. |

Create the private directory and make it writable, e.g.:

```bash
mkdir -p /home/vcrjuuhd/drade-private
```

> The config resolver order (`inc/bootstrap.php`) is:
> 1. `dirname(__DIR__, 2) . '/drade-config.php'` (above the webroot)
> 2. `DRADE_CONFIG` environment variable (override path)
> 3. `inc/config.sample.php` (placeholders; DB access refuses to run with these).

### Step 4 — Create the first admin

Open `https://<domain>/admin/index.php` in a browser. While **no admin exists**,
the page shows a **one-time setup form** instead of the login form. Enter:

- Admin email
- Password (min 8 characters, entered twice)
- **Setup token** — must exactly match the `admin_setup_token` in
  `drade-config.php` (≥ 24 characters)

On success, the setup page disables itself and switches to the normal login
form (an admin now exists; setup cannot run again).

**Alternative (manual insert):** generate a bcrypt hash with
`password_hash($password, PASSWORD_DEFAULT)` in PHP and insert it directly:

```sql
INSERT INTO admin_users (email, password_hash) VALUES ('you@example.com', '$2y$...');
```

### Step 5 — Configure Paystack URLs

In the Paystack dashboard:

- **Callback URL**: `https://<domain>/pay-return.php`
- **Webhook URL**: `https://<domain>/api/payment/webhook.php`

Store the webhook signing secret in `paystack_webhook_secret` (or leave it blank
to use `paystack_secret_key`, which Paystack uses to sign webhooks by default).

### Step 6 — Confirm mail

Confirm the SMTP mailbox works and that **SPF and DKIM** DNS records are in place
for the sending domain, so booking/contact emails are not marked as spam.

---

## 3. Deployment

### How deployment triggers

- A **push to `main`** triggers `.github/workflows/deploy.yml` ("Deploy Drade
  Consulting Website").
- The workflow stages files into `deploy/` (excluding `.git`, `.github`, `.env*`,
  `.gitignore`, `.cpanel.yml`, `README.md`, `*.zip`, `deploy/`) and uploads
  `deploy/*` over SFTP to `/home/vcrjuuhd/public_html/`.
- `delete_remote_files: false` → **uploads merge; nothing on the server is
  deleted.**
- Required GitHub Actions secrets: `CPANEL_HOST`, `CPANEL_PORT`, `CPANEL_USER`,
  `CPANEL_SSH_KEY`, `CPANEL_SSH_PASSPHRASE`.

### Run it manually

```bash
gh workflow run "Deploy Drade Consulting Website"
```

(Or in GitHub: **Actions → Deploy Drade Consulting Website → Run workflow**.)

### Safety notes

- The **config file and the MySQL database live OUTSIDE the deploy** (above the
  webroot / in MySQL), so a deploy **cannot clobber secrets or data**.
- Feature branches do not deploy. Merge to `main` (or run the workflow manually)
  to ship.

---

## 4. Rollback

- **Code:** deploy a previous commit.
  - Revert the bad change and push to `main` (creates a new forward commit), or
  - Re-run an **older successful workflow run** from the Actions tab (its
    artifact reflects that commit's code).
- **Database:** migrations are **forward-only**. There is no automatic down
  migration. Restore from a backup (§5) if a schema change must be undone.

---

## 5. Backups

### MySQL database

Via cPanel **Backup Wizard** / **phpMyAdmin → Export**, or CLI:

```bash
mysqldump -u vcrjuuhd_drade -p vcrjuuhd_drade > drade-db-$(date +%F).sql
```

### Config file

Back up `/home/vcrjuuhd/drade-config.php` securely (it contains all secrets).
Store it somewhere encrypted, not in the repo and not on shared hosting alone.

### Logs and where they are

- Application error log: `<private_dir>/drade-error.log`
- Mail log: `<private_dir>/mail.log`
- PHP error log (cPanel-generated): `/home/vcrjuuhd/logs/php.error.log`

`private_dir` is the directory you set in `drade-config.php` (outside the
webroot). Rate-limit counter files (e.g. `rate-booking-<ip>.txt`,
`admin-login-<ip>.txt`) also live there and are safe to delete.

---

## 6. Going live with payments

1. In `drade-config.php`, replace the Paystack **test** keys with **live** keys:
   `paystack_secret_key`, `paystack_public_key` (and `paystack_webhook_secret` if
   set). No code change is needed — test and live share the same code path.
2. Keep the **same callback and webhook URLs** configured in the live Paystack
   dashboard:
   - Callback: `https://<domain>/pay-return.php`
   - Webhook: `https://<domain>/api/payment/webhook.php`
3. Run **one small live transaction** end-to-end and confirm the booking flips to
   `paid` (verified by `pay-return.php` and/or the webhook) and the confirmation
   email arrives.

---

## 7. Troubleshooting

| Symptom | Likely cause | Fix |
| --- | --- | --- |
| **500 on any PHP page** | Config file missing/not found, or DB credentials wrong | Confirm `/home/vcrjuuhd/drade-config.php` exists above the webroot and DB creds are correct; check `logs/php.error.log` and `<private_dir>/drade-error.log`. |
| **Emails not arriving** | SMTP not configured, wrong port/secure, or SPF/DKIM missing | Verify `smtp_*` values in config; check `<private_dir>/mail.log`; confirm SPF/DKIM for the sending domain. |
| **Payment not confirming** | Wrong webhook URL, signature mismatch, or amount/reference mismatch | Confirm webhook URL is `https://<domain>/api/payment/webhook.php`; confirm `paystack_webhook_secret`; check `drade-error.log` for "webhook verify/amount mismatch". |
| **Admin locked out** | Too many failed attempts within 15 minutes (email or IP) | Wait out the window, or clear `admin_login_attempts` rows for that email/IP and delete `admin-login-<ip>.txt` in `private_dir`. |
| **Attachment / resource blocked** | CSP in `.htaccess` disallowing a new host | Add the host to the relevant CSP directive (`img-src`, `script-src`, `style-src`, `connect-src`, `frame-src`) and redeploy. |
| **Booking request rejected as unavailable** | Overlapping confirmed/paid booking, or an availability block | Review the booking/`availability.php`; remember blocks with no start/end time cover the whole day. |
| **"Could not start payment"** | Booking not `confirmed`, or amount not set (> 0), or Paystack key missing | Confirm the booking, set a price > 0, and check the Paystack key in config. |

---

## Related documents

- [README.md](../README.md) — project overview.
- [SECRETS.md](SECRETS.md) — secrets inventory and provisioning.
- [STAFF-GUIDE.md](STAFF-GUIDE.md) — guide for the bookings team.
- [PLAN.md](PLAN.md) — architecture and design decisions.
