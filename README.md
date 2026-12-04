# Drade Consulting — Website, Booking & Payments

Official website for **Drade Consulting** (accounting, tax and audit firm, with a
training & conference hall, a shared workspace/library and an outdoor event space
in Utako, Abuja). It combines a **static marketing site** with a **PHP booking and
payment system** and an **admin portal**.

Live domain (canonical): `https://dradeconsulting.com.ng`

## What this is

- A static marketing site: `index.html` plus assets (CSS, JS, images, video).
- A booking/enquiry flow: customers request a space and time; staff confirm
  availability, set a price, and send a payment link.
- A payment system built on **Paystack** (test keys first; live keys provisioned
  on the server). Confirmation is verified server-side and by webhook.
- An admin portal for managing booking requests, availability and settings.
- Deployment to **cPanel shared hosting** via **GitHub Actions SFTP**.

The booking flow is **enquiry-first, not instant checkout**. There is no published
pricing: a request is captured with no charge, staff confirm availability and set
the amount, then the customer pays.

## Tech overview

- **Static HTML/CSS/JS** for the marketing pages (no build step, no bundler).
- **Native PHP 8.3** for the booking, payment, API and admin code.
- **MySQL (InnoDB, utf8mb4)** for bookings and settings, accessed through **PDO
  prepared statements**.
- **No framework, no Composer, no build step.** The SMTP mailer is hand-rolled.

## Repository layout

```
index.html                 Static homepage (default document)
assets/                    CSS (site.css, admin.css), JS (site.js, booking.js), images/, videos/
reserve.php                Public booking REQUEST page (enquiry; no charge)
pay.php                    Loads/creates a Paystack checkout for a confirmed booking
pay-return.php             Paystack return URL; verifies payment server-side, confirms booking
booking-thank-you.php      Booking/payment status landing page (noindex)
api/
  create-booking.php       POST  Public booking request (no charge)
  contact.php              POST  Contact form -> email
  pricing.php              GET   Availability/quote lookup (enquiry; no charge)
  csrf.php                 GET   Issues/refreshes the CSRF token for the public forms
  payment/init.php         POST  Staff-triggered: create a payment link for a confirmed booking
  payment/webhook.php      POST  Paystack webhook (signature-verified, idempotent)
admin/
  index.php                Admin login + one-time first-admin setup
  dashboard.php            Booking list, stats, filters
  booking.php              Single booking: confirm/decline/cancel/refund, set price, payment link, staff note
  availability.php         Block/unblock dates and slots
  settings.php             Editable settings (policy, WhatsApp, emails)
  logout.php               Ends the admin session
  partials/                Shared admin header/footer
  assets/admin.js          Admin client JS
inc/
  bootstrap.php            Loads config (outside webroot), helpers, sessions
  db.php                   PDO connection + private error log
  auth.php                 Admin auth, rate limiting, session timeouts
  csrf.php                 CSRF token issue/verify
  helpers.php              Validation, formatting, availability/conflict queries
  mailer.php               SMTP mailer + email templates
  paystack.php             Paystack adapter (init, verify, webhook signature)
  config.sample.php        Committed template (placeholders only — never real secrets)
database/
  schema.sql               Full schema + seed (venues, settings)
  migrations/              Forward-only migrations (e.g. 001_admin_lockout.sql)
docs/
  PLAN.md                  Scope, architecture and decisions
  RUNBOOK.md               Deployment + operations runbook
  STAFF-GUIDE.md           Plain-English guide for the bookings team
  SECRETS.md               Every secret, where it lives, how to provision it
  google/                  Google Business Profile / Search Console / GA4 / SEO artifacts
.github/workflows/deploy.yml   GitHub Actions deploy (push to main -> SFTP)
.cpanel.yml                cPanel Git deployment task (alternative path)
```

## How deployment works

- Pushing to the **`main`** branch triggers `.github/workflows/deploy.yml`, which
  uploads the site over **SFTP** to `/home/vcrjuuhd/public_html/`.
- **Feature branches do NOT deploy.** Only `main` (or a manual run) deploys.
- The upload uses `delete_remote_files: false`, so files **merge** onto the server
  and nothing is deleted.
- Secrets and the database live **outside the deploy** (above the webroot), so a
  deploy cannot overwrite them.

See **[docs/RUNBOOK.md](docs/RUNBOOK.md)** for the full first-time setup,
deployment, rollback and backup procedures.

## Documentation

- [docs/RUNBOOK.md](docs/RUNBOOK.md) — deployment and operations runbook.
- [docs/STAFF-GUIDE.md](docs/STAFF-GUIDE.md) — plain-English guide for the bookings team.
- [docs/SECRETS.md](docs/SECRETS.md) — secrets inventory, storage and provisioning.
- [docs/PLAN.md](docs/PLAN.md) — scope, architecture and design decisions.
- [docs/google/README.md](docs/google/README.md) — Google Business Profile, Maps, Search Console, GA4 and SEO work.

## Local development

- **Static pages need nothing installed.** Open `index.html` in a browser.
- **To run the PHP pages locally** you need **PHP 8.3** and **MySQL**. Import
  `database/schema.sql` (then `database/migrations/001_admin_lockout.sql`), and
  provision a `drade-config.php` **outside the webroot** by copying
  `inc/config.sample.php`, filling in real values, and pointing `app_base_url` at
  your local host.
  - PHP is **not** installed on the maintainer workstation; PHP is verified by
    static review and on the deployed environment (see `docs/PLAN.md`).

## Security: never commit secrets

- **Never commit real secrets.** `inc/config.sample.php` contains placeholders
  only.
- Real secrets live in `/home/vcrjuuhd/drade-config.php`, **above** the webroot,
  `chmod 600`. See [docs/SECRETS.md](docs/SECRETS.md).
- **Do not add secrets to the GitHub Actions workflow** or repository. The only
  values the workflow needs are the SFTP host/port/user/key, which are stored as
  **GitHub Actions secrets** (`CPANEL_HOST`, `CPANEL_PORT`, `CPANEL_USER`,
  `CPANEL_SSH_KEY`, `CPANEL_SSH_PASSPHRASE`), not in any file.
