# Drade Consulting — Secrets & Configuration Inventory

Every secret and credential used by the booking/payment system, where it lives,
and how to provision or rotate it.

## Where configuration lives

There are **two** configuration surfaces:

1. **Server config file** — `/home/vcrjuuhd/drade-config.php`, **outside the
   webroot**, `chmod 600`. Holds all secrets (DB, Paystack, SMTP, setup token).
   Template: `inc/config.sample.php` (placeholders only). This file is **never
   committed**.
2. **Database `settings` table** — non-secret operational values editable from
   the admin **Settings** screen. Secrets are deliberately **not** stored here.

> Reading order (`inc/bootstrap.php`): the above-webroot `drade-config.php`
> first, then `DRADE_CONFIG` env path, then the placeholder sample. Any secret
> value that still contains `CHANGE_ME` is treated as unconfigured.

---

## Secrets and settings table

| Name | Where it lives | Where it's used | Rotates? |
| --- | --- | --- | --- |
| `paystack_secret_key` | Config file | Server-side Paystack calls: create checkout (`inc/paystack.php` init) and verify transactions (`pay-return.php`, `api/payment/webhook.php`). Never sent to the browser. | Yes — replace on Paystack key rotation and when switching test→live. |
| `paystack_public_key` | Config file | Paystack public key. | Yes — rotate with the key pair; switch test→live together with the secret. |
| `paystack_webhook_secret` | Config file | HMAC-SHA512 verification of the `x-paystack-signature` header on `api/payment/webhook.php`. Falls back to `paystack_secret_key` when blank/placeholder. | Yes — rotate if the signing secret changes. |
| `db_host` | Config file | MySQL host for the PDO connection (`inc/db.php`). | Rarely. |
| `db_name` | Config file | MySQL database name. | Rarely. |
| `db_user` | Config file | MySQL user. | Yes — rotate with the DB password. |
| `db_pass` | Config file | MySQL password. | Yes — rotate periodically or on suspicion; update config immediately. |
| `db_charset` | Config file | Connection charset (`utf8mb4`). | No. |
| `app_base_url` | Config file | Canonical base URL; drives admin redirects and the Paystack `callback_url` (`/pay-return.php`). | Only if the domain changes. |
| `smtp_host` | Config file | SMTP server for outgoing email (`inc/mailer.php`). | Rarely. |
| `smtp_port` | Config file | SMTP port (465 ssl / 587 tls). | Rarely. |
| `smtp_user` | Config file | SMTP username (mailbox). | Rarely. |
| `smtp_pass` | Config file | SMTP password. | Yes — rotate with the mailbox password. |
| `smtp_secure` | Config file | Transport: `ssl` or `tls`. | No. |
| `admin_setup_token` | Config file | Guards the one-time first-admin setup route at `/admin/index.php`. Must be ≥ 24 chars; rejects placeholders. Self-disables once an admin exists. | Change after setup (or remove); it can no longer be used. |
| `private_dir` | Config file | Server-writable directory **outside** the webroot for logs (`drade-error.log`, `mail.log`) and rate-limit counters. | No. |
| `booking_email` | DB `settings` (fallback: config) | From address for outgoing booking emails. | Rarely. |
| `notify_email` | DB `settings` | Where new booking requests / contact messages are sent. | Rarely. |
| `whatsapp_number` | DB `settings` | WhatsApp number for click-to-chat links (digits only, with country code). | If the number changes. |
| `whatsapp_enabled` | DB `settings` | `1`/`0` — show or hide click-to-chat links. | Toggle as needed. |
| `cancellation_policy` | DB `settings` | Cancellation/refund text shown to customers and used in emails. | Edit as policy changes. |

`booking_email` and `notify_email` also exist as **config keys** (`config.sample.php`),
used as fallbacks when the DB value is absent. The DB `settings` value wins.

---

## Rules

1. **Never commit secrets to git.** `inc/config.sample.php` contains placeholders
   only; `.env*` is excluded from deploys.
2. **The real config lives outside the webroot** at
   `/home/vcrjuuhd/drade-config.php` with `chmod 600`. It is not part of the
   deploy and cannot be overwritten by one.
3. **Do not add secrets to the GitHub Actions workflow or repo.** The workflow
   uses only GitHub Actions *secrets* (`CPANEL_HOST`, `CPANEL_PORT`,
   `CPANEL_USER`, `CPANEL_SSH_KEY`, `CPANEL_SSH_PASSPHRASE`) for SFTP — these are
   stored in GitHub, not in any file.
4. **Use Paystack TEST keys until go-live.** Keep `sk_test_…` / `pk_test_…`
   until you deliberately switch to live keys in `drade-config.php` (see
   [RUNBOOK.md](RUNBOOK.md), "Going live with payments").
5. **Rotate on suspicion.** If a secret may have leaked, replace it at the
   provider (Paystack / mailbox / MySQL), update `drade-config.php`, and re-test.

---

## Provisioning quick reference

```bash
# 1. Copy the template above the webroot and lock it down
cp inc/config.sample.php /home/vcrjuuhd/drade-config.php
chmod 600 /home/vcrjuuhd/drade-config.php

# 2. Create the private log/counter directory
mkdir -p /home/vcrjuuhd/drade-private

# 3. Edit /home/vcrjuuhd/drade-config.php and replace every CHANGE_ME value.
```

Then set the operational values (`booking_email`, `notify_email`,
`whatsapp_number`, `whatsapp_enabled`, `cancellation_policy`) from the admin
**Settings** screen.

## Related documents

- [RUNBOOK.md](RUNBOOK.md) — deployment, backups and going live.
- [STAFF-GUIDE.md](STAFF-GUIDE.md) — guide for the bookings team.
- [PLAN.md](PLAN.md) — architecture and design decisions.
