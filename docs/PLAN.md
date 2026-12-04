# Drade Consulting — Booking + Payments + Admin + Google + SEO

Branch: `feature/booking-payments-seo`
Status: In progress (Option A — build non-secret-dependent work; gate live payments on user-provided
credentials).

## Scope (segments)

- **Segment 2 — Reservation & Payment:** booking request flow on the existing site; customers choose
  training hall OR workspace, pick date + duration; **request → admin confirms and sets price → pay
  online → confirmation**. Admin view to manage bookings and availability. Confirmation emails +
  WhatsApp click-to-chat.
- **Segment 3 — Google Optimization (setup):** Google Business Profile, Maps listing, Search Console +
  Analytics 4, review-request process.
- **Segment 5 — SEO:** keyword research (Abuja: audit, training room, coworking), technical SEO, on-page
  optimization with location keywords, local SEO + directories, final report.

## Key decisions (agreed with owner)

1. **No published pricing.** The site already sells by enquiry ("Enquire for rates", "Events by
   enquiry", prices on request). Therefore the flow is **enquiry-first, not instant checkout**:
   request is captured (no charge) → staff confirm availability and set the amount in Admin →
   a **payment link** is generated → customer pays → status `paid/confirmed`.
2. **Gateway: Paystack**, **test mode first**. Real keys are supplied by the owner later and stored
   **on the server only** (never in the repo).
3. **MySQL** (cPanel) confirmed available. Fallback: SQLite (documented, not used unless needed).
4. **SMTP** mailbox to be confirmed by owner (default candidate `booking@dradeconsulting.com.ng`).
5. **WhatsApp:** reuse `+2347055555987` (centralised in config; `WHATSAPP_ENABLED` flag with email
   fallback so no broken `wa.me` link can ship).
6. **GA4** measurement ID supplied later.
7. **Cancellation/refund policy:** not written yet → stored as editable **Settings** text used in
   confirmation emails and admin refund semantics (placeholder default provided).
8. Security is high priority (see hardening below).

## Architecture

- **Native PHP 8.3, no framework, no Composer, no build step. MySQL via PDO prepared statements.**
- Static `index.html` stays the directory default; new PHP entry points are served by the existing
  `ea-php83` handler in `.htaccess`.

### File layout

```
public_html/
  index.html                     (existing; +GA +canonical +JSON-LD graph)
  reserve.php                    NEW booking request page (reuses site.css)
  pay.php                        NEW: creates/loads Paystack checkout for a confirmed booking
  pay-return.php                 NEW: verify payment server-side → confirm
  booking-thank-you.php          NEW (noindex)
  assets/booking.js              NEW client JS for reserve.php
  assets/site.js                 (wire booking + contact forms to real POSTs)
  api/
    create-booking.php           POST booking request (no charge)
    contact.php                  POST contact form → email
    pricing.php                  GET availability/quote (enquiry; no charge)
    payment/init.php             POST create payment link for a confirmed booking (staff-triggered)
    payment/webhook.php          POST gateway webhook (signature-verified, idempotent)
  admin/
    index.php  dashboard.php  booking.php  availability.php  settings.php  logout.php
  inc/
    bootstrap.php db.php csrf.php auth.php helpers.php mailer.php paystack.php
    config.sample.php            committed template (placeholders only)
  sitemap.xml  robots.txt
/home/vcrjuuhd/
  drade-config.php               REAL secrets — OUTSIDE webroot, chmod 600 (owner-provisioned)
  drade-private/                 server-writable logs + rate-limit counters (outside webroot)
```

### Deploy safety

GitHub Actions rsync stage EXCLUDES `.git,.github,.env,.env.*,.gitignore,.cpanel.yml,README.md,*.zip`
and SFTP-copies `deploy/*` into `public_html/` with `delete_remote_files:false`.
- **No `.env` in the repo at all.** Secrets live in `/home/vcrjuuhd/drade-config.php` above the webroot,
  so the deploy physically cannot clobber them. `deploy.yml` stays unchanged.
- Mutable data (DB) is MySQL, not files in the webroot.

## Data model (MySQL, InnoDB, utf8mb4)

- `venues(id, key UNIQUE, name, price_kobo, price_unit ENUM('hour','day','flat'), capacity, active)`
- `bookings(id, reference UNIQUE, venue_id, booking_date, start_time, end_time, guests,
   customer_name, customer_email, customer_phone, purpose, notes,
   amount_kobo, currency='NGN',
   status ENUM('new','reviewing','confirmed','declined','paid','cancelled','refunded'),
   gateway, gateway_ref, payment_verified_at, price_set_at, created_at, updated_at)`
- `availability_blocks(id, venue_id, block_date, start_time, end_time, reason, created_by, created_at)`
- `admin_users(id, email UNIQUE, password_hash, created_at, last_login_at)`
- `settings(key PRIMARY KEY, value)`  (e.g. cancellation policy, WhatsApp enabled, business hours)
- `webhook_events(id, gateway, event_id UNIQUE, payload_sha256, received_at)` (idempotency/audit)

Status set matches the existing `assets/admin.css` pills (`status-new`, `status-confirmed`,
`status-declined`, `status-reviewing`) plus payment states.

## Payment flow (Paystack)

```
reserve.php → POST api/create-booking.php  → INSERT booking status='new' (NO charge) → email staff+customer
admin confirms + sets amount → status='confirmed' → admin clicks "Send payment link"
  → pay.php?ref=... → POST Paystack /transaction/initialize (secret on server, amount=booking.amount_kobo)
  → redirect to Paystack checkout (test mode)
  → pay-return.php?reference=... → server GET /transaction/verify/:ref → compare amount+currency+ref
  → status='paid', payment_verified_at set → confirmation email
api/payment/webhook.php → verify x-paystack-signature (HMAC-SHA512 of RAW body) → idempotent per event.id
```
Rules: amount server-computed; never trust redirect alone; webhook authoritative; no PII/card data stored.

## Security hardening

- PDO prepared statements only; `ATTR_EMULATE_PREPARES=false`.
- Output escaping (`htmlspecialchars ENT_QUOTES`) on all admin/echoed values; `json_encode` for JSON.
- CSRF tokens on every state-changing form (public + admin); `SameSite=Lax`, `HttpOnly`, `Secure`,
  `use_strict_mode`; session ID regen on login; idle + absolute timeout.
- bcrypt (`password_hash`); login rate-limit per-IP + per-email; generic errors; single admin; one-time
  setup route guarded by a config token, self-disabling once an admin exists.
- Webhook signature verification over the raw body; server-side verify; idempotency table.
- `.htaccess`: force HTTPS; `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, HSTS,
  minimal CSP (self + Paystack + Google); deny direct access to `inc/*`. No user file uploads in v1.

## SEO / Google deliverables

- On-site (committed): `index.html` meta/canonical/GA4/JSON-LD graph (ProfessionalService +
  LocalBusiness/AccountingService + geo + openingHours + hasOfferCatalog); `reserve.php` unique
  title/desc/canonical + Service/Breadcrumb JSON-LD; `sitemap.xml`; `robots.txt` (disallow
  `/admin/`, `/api/`, `/pay*`, thank-you); `.htaccess` caching + gzip.
- Off-site (artifacts under `docs/google/`): `gbp-profile-spec.md`, `maps-checklist.md`,
  `gsc-setup.md`, `ga4-events.md`, `review-request-template.md`.

## Inputs still required from the owner (gate live/test payment + Google)

1. Paystack **test** secret + public keys (server-side only).
2. MySQL DB name / user / password / host.
3. SMTP host/port/user/password + mailbox confirmation.
4. Admin email + who sets first password.
5. Confirm WhatsApp reuse of `+2347055555987` and live-vs-email-fallback.
6. GA4 measurement ID (`G-…`) and canonical domain confirmation.
7. Cancellation/refund policy text.
8. Google account for GBP; business hours; GBP categories; photos.

## Local tooling limitations

- **PHP is not installed on this workstation** (`php` not found), so PHP cannot be linted/run locally.
  Verification is by static review + `qa-engineer` on the deployed test environment. QA must note this.

## Workstreams / ownership

- A1 **database-engineer** — `inc/db.php`, `schema.sql`, `inc/config.sample.php`, seed `venues`.
- A2 **security-auditor** — design sign-off (secrets-outside-webroot, .htaccess/CSP).
- B1 **api-engineer** — booking request, helpers, slot/double-booking logic.
- B2 **api-engineer** — Paystack adapter, payment init, webhook, pay-return verify.
- B3 **api-engineer** — contact endpoint + SMTP mailer.
- B4 **api-engineer** — pricing/availability endpoint (subtract blocks).
- C1/C2 **implementer** — admin auth + screens (match `assets/admin.css`).
- D1 **implementer** — `reserve.php`, `assets/booking.js`, wire `site.js`, WhatsApp button.
- E1 **implementer** — SEO head/meta/JSON-LD/sitemap/robots/.htaccess.
- E2 **docs-writer** — `docs/google/*`.
- F1 **performance-engineer**, F2 **security-auditor**, F3 **qa-engineer**, F4 **docs-writer** (README/
  runbook, staff one-pager).

Sequencing: A → (B ∥ C ∥ E) → D → F.
