# Production Go-Live Runbook — Drade Consulting Booking System

Branch: `feature/booking-payments-seo` → merges to `main` (auto-deploys via GitHub
Actions SFTP to `/home/vcrjuuhd/public_html/`).

> **Order matters.** The PHP pages (reserve/admin/pay) will error on the live site
> until the production database and `drade-config.php` exist. Do **Steps 1–4**
> BEFORE merging to `main` (Step 5). Merging first = broken live pages.

Credentials/values you must supply are marked `<<<FILL>>>`.

---

## 0. Pre-flight (already done in this branch)

- [x] Payment-driven availability + audit log built and tested locally.
- [x] Pre-live security fixes:
  - Client IP no longer trusts spoofable `X-Forwarded-For`/`CF-Connecting-IP`.
  - Public payment pages require an unguessable per-booking `payment_token`.
  - Rate limits fail **closed**.
  - `reserve.php` full site nav + mobile menu (site.js guarded).
- [x] Migrations `001`–`004` present and idempotent.
- [ ] **Outstanding:** full security re-audit of the payment-token change (run
      before or immediately after merge).

---

## 1. Create the production MySQL database (cPanel → MySQL® Databases)

1. **Create database:** e.g. `<<<FILL cPanel prefix>>>_drade` (cPanel prefixes with
   your account name; note the full name).
2. **Create user:** e.g. `<<<FILL>>>_drade` with a **strong** password.
3. **Add user to database:** grant **ALL PRIVILEGES** on that database. (This is a
   separate step on cPanel — do not skip it.)
4. Record: `DB_HOST` (usually `localhost`), `DB_NAME`, `DB_USER`, `DB_PASS`.

---

## 2. Import the schema + migrations (cPanel → phpMyAdmin)

Select your new database, then **Import** each file **in this order**:

1. `database/schema.sql`
2. `database/migrations/001_admin_lockout.sql`
3. `database/migrations/002_admin_v2.sql`
4. `database/migrations/003_availability_audit.sql`
5. `database/migrations/004_payment_token.sql`

Verify: tables `bookings, venues, settings, staff_users, admin_audit,
booking_activity, notifications, rates, availability_blocks, admin_users,
admin_login_attempts, webhook_events` exist, and `bookings.payment_token` +
`bookings.hold_expires_at` columns exist.

---

## 3. Create `drade-config.php` (OUTSIDE the webroot)

Copy `inc/config.sample.php` to **`/home/vcrjuuhd/drade-config.php`** (one level
**above** `public_html`, so the SFTP deploy cannot overwrite it). Set `chmod 600`.

Fill in:

| Key | Value |
| --- | --- |
| `db_host` | `localhost` (confirm with host) |
| `db_name` | from Step 1 |
| `db_user` | from Step 1 |
| `db_pass` | from Step 1 |
| `db_charset` | `utf8mb4` |
| `app_base_url` | `https://dradeconsulting.com.ng` |
| `paystack_secret_key` | Paystack **test** key `sk_test_…` (switch to live later) |
| `paystack_public_key` | `pk_test_…` |
| `paystack_webhook_secret` | from Paystack dashboard (webhook signing) |
| `smtp_host`/`port`/`user`/`pass`/`secure` | cPanel mailbox SMTP (e.g. `mail.dradeconsulting.com.ng`, 465 ssl) |
| `booking_email` | `booking@dradeconsulting.com.ng` |
| `notify_email` | `info@dradeconsulting.com.ng` |
| `whatsapp_number` | `2347055555987`, `whatsapp_enabled` `1` |
| `private_dir` | e.g. `/home/vcrjuuhd/drade-private` (create it, chmod 700) |
| `admin_setup_token` | a random **≥24-char** string you keep secret |

Create the `private_dir` folder and ensure it is writable by the app.

---

## 4. Paystack dashboard configuration

- **Callback URL:** `https://dradeconsulting.com.ng/pay-return.php`
- **Webhook URL:** `https://dradeconsulting.com.ng/api/payment/webhook.php`
- Copy the webhook signing secret into `paystack_webhook_secret` (Step 3).
- Keep **TEST mode** until a live smoke test is done.

---

## 5. Merge to `main` (triggers deploy)

Only after Steps 1–4 are confirmed:

```
git checkout main
git merge feature/booking-payments-seo
git push origin main
```

The GitHub Actions workflow `Deploy Drade Consulting Website` runs the SFTP
upload (excludes `.git`, `.github`, `.env*`, `.gitignore`, `.cpanel.yml`,
`README.md`, `docs/`, `tests/`, `database/`, `*.zip`). Watch the Actions tab for a
green tick. Confirm the site still loads.

> If the deploy workflow's excludes do **not** cover `database/`, `tests/`,
> `docs/`, ensure those are not uploaded (they are not needed at runtime and
> `database/` contains schema only — no secrets). Adjust
> `.github/workflows/deploy.yml` excludes if needed.

---

## 6. Create the first admin (one-time)

Visit `https://dradeconsulting.com.ng/admin/index.php`. Because no admin exists,
the **one-time setup** form appears. Enter your email, a strong password, and the
`admin_setup_token` from Step 3. The route self-disables once an admin exists.

Then log in and verify: dashboard KPIs, book a test slot via `/reserve.php`
(collect the payment link from the booking), and the Audit page.

---

## 7. Post-go-live smoke test (TEST Paystack)

1. Make a booking request on `/reserve.php`.
2. In admin, confirm it → a **Held** hold is set; set a price; generate the
   payment link (now includes `&t=<token>`).
3. Open the link, complete a **test** card payment.
4. Confirm the webhook fires and the booking flips to **Paid** (Activity + Audit
   show `payment_verified`).
5. Confirm emails arrive (check spam / SPF-DKIM).

Then switch to **live** Paystack keys in `drade-config.php` and repeat with one
small live transaction.

---

## 8. Rollback

- **Code:** revert the merge commit on `main` and push (auto-redeploys previous
  version). Or re-run an older workflow run.
- **DB:** migrations are forward-only; restore from your pre-deploy DB backup.

---

## 9. Known residual risks (accepted / post-launch)

- Double-booking conflict check is advisory (non-transactional) — a sub-second
  race between two simultaneous requests is possible; add a transactional guard
  later if needed.
- CSP allows `'unsafe-inline'` for script/style (all output is escaped, so no
  known XSS sink).
- `.cpanel.yml` (legacy copy-deploy) copies the whole tree if ever triggered;
  GitHub Actions is the active deploy path. Consider deleting `.cpanel.yml`.
- Staff role (not just admin) can generate payment links by design — confirm this
  is intended.
