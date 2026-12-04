# Drade Consulting — QA Test Plan: Booking, Payments & Admin

Branch under test: `feature/booking-payments-seo`
Author: qa-engineer
Status: **static-verification plan + environment prerequisites.** All dynamic results
are intentionally blank; only `tests/static-checks.ps1` has actually been executed here.

> **Reality note (read first).** On this workstation **PHP is not installed, no MySQL
> server is running, no Paystack test keys exist, and there is no web server or SMTP
> mailbox.** Therefore **no dynamic test in this plan can be executed here.** Everything
> below is written to be executable *on a provisioned test environment*. Do not record a
> pass/fail until the environment in section 1 exists.

---

## 1. Environments & prerequisites

### 1.1 What must be provisioned before any dynamic test

| # | Component | Requirement |
|---|-----------|-------------|
| E1 | PHP | PHP 8.3 CLI + web SAPI; extensions: pdo_mysql, curl, mbstring, openssl, fileinfo. Verify: `php -v`, `php -m`. |
| E2 | Web server | Apache with mod_rewrite, mod_headers, mod_deflate, mod_expires, mod_authz_core (or equivalent honouring .htaccess / inc/.htaccess). Serve the repo root as document root. |
| E3 | Test database | MySQL 8 / MariaDB. Run `database/schema.sql`, then `database/migrations/001_admin_lockout.sql`. Disposable DB, never production. |
| E4 | Config file | Copy `inc/config.sample.php` to ONE LEVEL ABOVE the webroot as `drade-config.php` (`dirname(__DIR__,2)`), replace every CHANGE_ME; `chmod 600`. Must include Paystack TEST keys (`sk_test_...`, `pk_test_...`), a `private_dir` outside the webroot, and an `admin_setup_token` of 24+ random chars. |
| E5 | Paystack TEST account | Paystack dashboard in Test mode; webhook endpoint set to `https://<test-host>/api/payment/webhook.php`; test cards (success card, and the decline / insufficient-funds card). |
| E6 | SMTP mailbox | A mailbox accepting the config smtp_* values. For deliverability checks use a domain you control. |
| E7 | Mail capture | MailHog/Mailpit or catch-all mailbox to assert both customer + staff recipients. |
| E8 | Browsers/devices | Chrome + Firefox + Safari desktop; iOS Safari + Android Chrome; or Playwright/WebDriver. |
| E9 | Tooling | curl, jq, mysql client; ability to send a raw body for webhook replay (`curl --data-binary`). |
| E10 | Admin account | Create first admin via `admin/index.php` setup using `admin_setup_token`, or set the password directly in the DB. |

### 1.2 Not available in this static repo (blockers)

- No PHP binary: nothing under api/, admin/, inc/, pay*.php, reserve.php can run.
- No DB: schema, prepared statements, conflict logic, lockout counters cannot be exercised.
- No keys: Paystack init/verify/webhook cannot run; no valid signature can be produced.
- No SMTP: no email can be sent or inspected.
- No server: .htaccess rules (HTTPS redirect, CSP/security headers, inc/ deny) cannot be observed on the wire.

Consequence: **100% of the dynamic tests in sections 2-8 are BLOCKED here.** Only static
analysis (section 9) runs.

### 1.3 Test data fixtures

- Venues seeded by schema.sql: training, workspace, outdoor (price 0, active 1).
- Settings seeded: whatsapp_enabled=1, whatsapp_number=2347055555987,
  booking_email=booking@dradeconsulting.com.ng, notify_email=info@dradeconsulting.com.ng,
  plus placeholder cancellation policy.
- Create for tests: >=1 confirmed booking with amount_kobo>0; one paid booking; one new
  booking; one whole-day availability block and one timed block.

---

## 2. Functional test matrix - Booking request flow

Applies to BOTH entry points:
- A = homepage dialog (`index.html` #bookingForm, `assets/site.js`; posts to
  api/create-booking.php with fields space/start_time/end_time/privacy mapped to
  venue/start/end/consent).
- B = `reserve.php` form (#reserveForm, `assets/booking.js`; posts to
  api/create-booking.php with fields already named venue/start/end/consent).

Run each case at desktop (1440x900) and mobile (390x844).

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| BK-01 | Valid slot free | A/B fill valid date (today+), guests 1, start<end, name, email, phone, purpose, consent; submit | 200 {ok:true, reference "DRD-yymm-XXXX"}; success message w/ ref; form resets; DB row status=new; staff + customer emails sent | | |
| BK-02 | - | Submit past date | Client blocks ("Please choose today or a future date."). Bypass client (curl): API 422 "Please choose a valid date." | | |
| BK-03 | - | Submit end<=start (equal and earlier) | Client blocks ("End time must be later than start time."). Server 422 "The end time must be after the start time." | | |
| BK-04 | - | guests = 0, then 501, then -1 | Client min=1 blocks 0; server 422 "Number of guests must be between 1 and 500." for <=0 and >500 | | |
| BK-05 | - | Submit missing required fields (name, email, phone, purpose) one at a time | Client reportValidity blocks; server independently 422 each. Note: phone is required in HTML but server allows blank phone, so blank phone must pass server-side. | | |
| BK-06 | - | Fill honeypot (website) and submit | 200 {ok:true} benign; NO DB row; NO email | | |
| BK-07 | confirmed/paid booking occupies slot (same venue/date/overlap) | Submit overlapping request | 409 "That time is not available; please choose another." No row inserted. | | |
| BK-08 | availability block covers slot (whole-day and timed) | Submit into blocked window | 409 same as BK-07 | | |
| BK-09 | - | POST without CSRF / wrong token | 419 "Your session expired. Please reload and try again." No row inserted. | | |
| BK-10 | - | GET to api/create-booking.php | 405 "Method not allowed." Allow: POST | | |
| BK-11 | - | Repeat >5 times within 10 min from one IP | 6th returns 429 "Too many requests. Please try again shortly." (only when private_dir configured & writable) | | |
| BK-12 | Existing confirmed 10:00-11:00 | Submit 11:00-12:00 and 09:00-10:00 | Both 409 (overlap inclusive of touching boundaries per drade_overlapping_booking). Confirm intended conservative behaviour. | | |
| BK-13 | - | Unicode/emoji name + notes; 100-char name; 2000-char notes | Accepted, stored intact (utf8mb4). Name truncated at 100, notes at 2000. | | |
| BK-14 | - | Homepage notes textarea maxlength=2500 but API caps 2000 | Observation: a 2100-char note is silently truncated server-side. | | |
| BK-15 | - | Force a reference collision | Insert once; on duplicate 23000 retry once; second success returns a fresh reference. | | |

---

## 3. Contact form

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| CT-01 | SMTP working | Submit homepage #contactForm (name, valid email, topic, message >=10 chars) | 200 {ok:true}; email to booking_email; Reply-To = sender; success toast | | |
| CT-02 | - | Message < 10 chars | 422 "Please enter a message between 10 and 3000 characters." | | |
| CT-03 | - | Malformed email | 422 "Please enter a valid email address." | | |
| CT-04 | - | Honeypot website filled | 200 benign; no email sent | | |
| CT-05 | - | No CSRF | 419 | | |
| CT-06 | - | >5 in 10 min | 429 | | |
| CT-07 | booking_email and notify_email both empty | Submit | 503 "We could not send your message right now..." | | |
| CT-08 | - | GET request | 405 | | |

---

## 4. Pricing / availability endpoint (GET api/pricing.php)

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| PR-01 | - | GET api/pricing.php (no params) | 200 {ok:true, venues:[...]} listing the three active venues | | |
| PR-02 | - | ?venue=training | 200 venue block with key,name,price_kobo,price_unit; available:true when no slot given | | |
| PR-03 | - | ?venue=bogus | 404 "Unknown venue." | | |
| PR-04 | - | ?venue=training&date=<past> | 422 "Invalid date." | | |
| PR-05 | Confirmed booking 10:00-11:00 | ?venue=..&date=..&start=10:30&end=11:30 | available:false, overlapping:true | | |
| PR-06 | Availability block set | query within block | available:false, blocked:[...] | | |
| PR-07 | - | POST method | 405 | | |
| PR-08 | - | 61 requests in 10 min | 429 | | |

---

## 5. Admin console

Test while logged out (section 7) and logged in.

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| AD-01 | No admin; valid admin_setup_token | Open admin/index.php; complete setup (matching passwords >=8, correct token) | Admin created (bcrypt); notice "Admin created. Please log in."; switches to login | | |
| AD-02 | Admin exists | Re-open setup form / POST setup | Setup form never shown; drade_admin_setup() false; no second admin row | | |
| AD-03 | No admin; wrong token | Submit setup | "Setup failed..."; attempt recorded vs IP; >=5 wrong tokens throttled (delay) | | |
| AD-04 | No admin; weak/placeholder token | Submit setup | Rejected outright | | |
| AD-05 | Admin exists | Login correct email+password | Redirect dashboard.php; session id regenerated; last_login_at set | | |
| AD-06 | Admin exists | Login wrong password / unknown email | Generic "Invalid credentials."; attempt recorded | | |
| AD-07 | Admin exists | 5 failed logins same IP/email within 15 min, then correct login | Subsequent logins refused (throttled, 300ms delay) until window expires; correct creds do NOT bypass lockout | | |
| AD-08 | Migration NOT applied | Repeat AD-07 | File-counter fallback (admin-login-<ip>.txt) throttles; verify no unlimited guessing (security residual) | | |
| AD-09 | Logged in | Idle > 30 min then click admin nav | Redirect to login; session destroyed | | |
| AD-10 | Logged in | dashboard.php filters: status tabs, search q, venue, from/to | Results filtered correctly; tabs preserve filters; stat counts reflect global totals not the filter | | |
| AD-11 | >20 bookings | Pagination Newer/Older | 20/page; page clamp; filters persist | | |
| AD-12 | A new booking | Open booking.php?id=..; press Confirm | status=confirmed; green pill; flash; PRG redirect | | |
| AD-13 | - | Decline, then Mark cancelled, then Mark refunded | Status changes accordingly; data-confirm dialog with JS on | | |
| AD-14 | A new booking | Set price e.g. 150000 | amount_kobo=15000000, price_set_at set, status=confirmed; overlap warning if another confirmed booking overlaps | | |
| AD-15 | - | Set price 0 or empty | Flash error "Enter a price greater than zero."; no change | | |
| AD-16 | confirmed + price>0 | Generate payment link | Paystack init; authorization_url shown with Copy/Open; gateway=paystack, gateway_ref=<ref> persisted | | |
| AD-17 | new (not confirmed) | Generate payment link | Flash error "Confirm the booking before generating a payment link." | | |
| AD-18 | confirmed but price=0 | Generate payment link | Flash error "Set a price first." | | |
| AD-19 | - | Save staff note | staff_note saved; displayed; escaped | | |
| AD-20 | - | availability.php add whole-day then timed block | Rows inserted; pricing endpoint now reports blocked | | |
| AD-21 | block exists | Remove block | Row deleted; pricing endpoint reports available again | | |
| AD-22 | - | Add block with only one of start/end | Flash error "Provide both a start and end time, or leave both blank for a whole day." | | |
| AD-23 | - | Add block end<=start | Flash error "The end time must be after the start time." | | |
| AD-24 | - | settings.php change WhatsApp number/enabled, booking/notify emails; save | Rows upserted; reflected across reserve.php/pay.php/booking.php/emails | | |
| AD-25 | - | Enable WhatsApp but blank number | Flash error; no save | | |
| AD-26 | - | Settings invalid booking/notify email | Flash error; no save | | |
| AD-27 | Logged in | logout.php | Session destroyed; redirect index.php; back button does not restore authenticated view | | |

---

## 6. Payment (Paystack TEST)

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| PY-01 | confirmed booking, price set, admin | Open generated payment link -> pay.php?ref=.. | Server creates Paystack checkout server-side and 302-redirects (test mode). Amount = booking.amount_kobo. No secret in the page. | | |
| PY-02 | On Paystack test checkout | Pay with success test card | Redirect to pay-return.php?reference=.. | | |
| PY-03 | returned from PY-02 | Observe pay-return.php | Server-side verify; amount+currency+ref matched; status=paid, payment_verified_at set; "Payment confirmed"; confirmation email sent | | |
| PY-04 | Webhook configured | Fire Paystack charge.success webhook (or dashboard resend) | Signature verified (HMAC-SHA512 of raw body); booking flips to paid; confirmation email; webhook_events row created | | |
| PY-05 | PY-04 processed | Replay identical webhook | INSERT IGNORE finds duplicate (rowCount()=0); returns 200 ok; NO second email; status unchanged | | |
| PY-06 | - | Webhook with tampered body but original signature | 401 "Invalid signature" | | |
| PY-07 | - | Webhook valid signature but data.amount != stored amount | Server re-verifies; on mismatch logs and returns 200 ok but does NOT mark paid | | |
| PY-08 | - | Attempt to pay with a client-side altered amount | Server amount is authoritative and checked on verify; tampering fails; not paid | | |
| PY-09 | confirmed, price set | Pay with decline / insufficient-funds test card | pay-return.php "Payment not completed" + "Try payment again"; booking stays confirmed | | |
| PY-10 | Already paid | Open pay.php?ref=.. again | "Already paid"; NO re-charge; no new checkout | | |
| PY-11 | new / no price | Open pay.php?ref=.. | "Awaiting confirmation"; no checkout | | |
| PY-12 | - | pay.php missing/malformed ref; unknown ref | "Invalid link" / "Booking not found"; no error leakage | | |
| PY-13 | - | pay-return.php with no/garbage reference | "Payment not completed"; no crash, no internals leaked | | |
| PY-14 | - | Redirect back with different reference/amount than stored | Verify fails; not marked paid | | |
| PY-15 | - | Race pay-return AND webhook for same booking | Both guard status<>paid; exactly one flips; idempotency table prevents double email; pay-return skips if already paid | | |
| PY-16 | - | Block egress to api.paystack.co | Generic error only; raw error logged privately, never shown | | |
| PY-17 | - | Inspect all responses/pages for sk_test/sk_live/secret | Secret never present in any response | | |

---

## 7. Authorization & security tests

| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| SEC-01 | Logged out | GET each of admin/dashboard.php, booking.php, availability.php, settings.php | 302 to <base>/admin/index.php; empty body | | |
| SEC-02 | Logged out | POST each admin page with valid-looking body, no session | Redirect to login; no state change | | |
| SEC-03 | Logged out | GET/POST api/payment/init.php | drade_require_admin() -> redirect to login (no JSON auth bypass); no {ok:true} | | |
| SEC-04 | Logged in | POST every admin form WITHOUT csrf | Flash "Your session expired." / 419; no state change | | |
| SEC-05 | Logged in | POST with wrong csrf | Same refusal | | |
| SEC-06 | - | Direct fetch /inc/db.php, /inc/config.sample.php, /inc/bootstrap.php | 403 forbidden (inc/.htaccess + RewriteRule ^inc/ - [F,L]) | | |
| SEC-07 | - | /inc/bootstrap.php with mod_rewrite disabled | inc/.htaccess still denies (Require all denied). Record result. | | |
| SEC-08 | Logged in | XSS payload in name/notes/purpose/reason/staff_note | Stored escaped; admin renders text, NO script execution (drade_h ENT_QUOTES; json_encode) | | |
| SEC-09 | - | Insert <script> via SQL then view admin | Still escaped at render | | |
| SEC-10 | - | Observe headers on any page | X-Content-Type-Options nosniff, X-Frame-Options SAMEORIGIN, Referrer-Policy, CSP present; HTTPS 301 works | | |
| SEC-11 | - | Preserve the site with CSP active | Site works: inline scripts/styles allowed ('unsafe-inline'); Google Fonts, Maps iframe, GA, Paystack all load; NO CSP violations | | |
| SEC-12 | - | Session cookie inspection | DRADESESSID HttpOnly, SameSite=Lax, Secure; use_strict_mode; id regenerated on login | | |
| SEC-13 | - | Hammer api/create-booking, api/contact, api/pricing, admin login | 429 per sections 2/3/4/5 | | |
| SEC-14 | private_dir unset/CHANGE_ME | Repeat SEC-13 | Rate limit FAILS OPEN (documented residual). Confirm intended. | | |
| SEC-15 | - | Path-traversal via ref/reference params (pay.php, pay-return, thank-you) | Regex ^[A-Za-z0-9._-]{4,80}$ rejects anything else | | |
| SEC-16 | - | SQL injection in admin filters (q, status, venue, dates) and API params | All bound/prepared; no error, no injection | | |
| SEC-17 | - | Verify admin/settings.php never exposes gateway/SMTP secrets | Only the 5 operational settings editable | | |

---

## 8. WhatsApp, email & accessibility/responsive

### 8.1 WhatsApp
| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| WA-01 | whatsapp_enabled=1, number set | Load reserve.php; complete a request | WhatsApp button + float link use https://wa.me/2347055555987?text=... with booking text | | |
| WA-02 | whatsapp_enabled=0 | Load reserve.php | No wa.me link anywhere; email fallback (mailto:booking@..) shown instead | | |
| WA-03 | enabled, number empty | Load pages | No wa.me link (guard $waNumber !== '') | | |
| WA-04 | enabled | Admin booking page "Message customer (WhatsApp)" | Opens wa.me prefilled with customer name + reference | | |

### 8.2 Email delivery
| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| EM-01 | SMTP configured | Booking request | Staff email to notify_email (or booking_email) with Reply-To customer; Customer acknowledgement email | | |
| EM-02 | - | Payment success | Customer confirmation email ("Payment received") | | |
| EM-03 | - | Contact form | Email to booking_email with Reply-To sender | | |
| EM-04 | Real domain | Inspect headers / spam score | SPF/DKIM/DMARC pass; inbox not spam; From = booking_email; Message-ID present; multipart/alternative text+HTML | | |
| EM-05 | SMTP misconfigured | Trigger sends | Message dropped and logged privately; never throws to user; booking still succeeds | | |

### 8.3 Accessibility & responsive
| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| A11Y-01 | - | Keyboard-only: Tab through header, open booking dialog, complete+submit; Esc to close | Focus order logical; focus enters dialog; Esc closes; focus returns to trigger; visible focus rings | | |
| A11Y-02 | - | Screen reader on booking + reserve forms | Labels announced; aria-live feedback announced; space selector exposes aria-pressed | | |
| A11Y-03 | - | Contrast check gold-on-dark and muted text | Meets WCAG AA for text | | |
| RES-01 | - | View at <=650px | Single-column layout; dialog usable; nav collapses to mobile-toggle; sticky WhatsApp float doesn't overlap CTAs | | |
| RES-02 | - | View at <=900px | Desktop nav hidden; booking form grid stacks; admin cards readable | | |
| RES-03 | - | View admin at 375px | Stats, filters, forms, payment-link copy control usable without horizontal scroll | | |
| RES-04 | - | prefers-reduced-motion: reduce | Hero video does not autoplay; reveal animations suppressed/visible | | |

---

## 9. Static verification (executed here)

`tests/static-checks.ps1` runs the checks that do NOT require PHP/MySQL: require-path
resolution, BOM / `<?php` header, brace/paren balance, forbidden-pattern greps,
.gitignore / secret hygiene, and robots.txt disallow rules.

Run: `powershell -ExecutionPolicy Bypass -File tests/static-checks.ps1`
See the QA final report for captured output and pass/fail counts.

### 9.1 Regression / soak (dynamic - BLOCKED)
| ID | Precondition | Steps | Expected result | Actual | P/F |
|----|--------------|-------|-----------------|--------|-----|
| RG-01 | Two clients, same free slot | Fire two api/create-booking.php requests CONCURRENTLY for the same venue/date/time | EXPECTED vs ACTUAL RISK: the conflict check is a non-transactional advisory SELECT with no SELECT .. FOR UPDATE and no unique constraint on (venue_id, booking_date, start_time, end_time). Both requests can pass before either inserts -> two new rows for the same slot. Tolerable in the enquiry-first design (requests are not reservations until staff confirm; staff + pricing surface the overlap). Document the risk; do NOT treat two new rows as a correctness failure, but verify no confirmed/paid double-booking can occur. | | |
| RG-02 | Server under load | 50 sequential booking posts from distinct IPs | No 500s; p95 latency stable; rate-limit only per-IP | | |
| RG-03 | - | 1000 pricing.php GETs | No DB connection leak; no memory growth | | |

---

## 10. Known issues / observations from static review (confirm dynamically)

| Ref | Location | Observation |
|-----|----------|-------------|
| D1 | .cpanel.yml | Tasks do `cp -R ./* $DEPLOYPATH` - copies EVERYTHING in the repo root, including .gitignore, .well-known/, .user.ini, README.md, *.zip. It does NOT match the PLAN's rsync exclusions and could publish a drade_html.zip / dotfiles. Verify this file is not used by the Actions deploy (the workflow uses its own rsync+SFTP which DOES exclude these). Likely a stale cPanel Git-deploy artifact - confirm no secrets are in the archive. |
| D2 | inc/db.php drade_load_config() | Defines a SECOND config loader that re-require_once's bootstrap; harmless due to guards, but a duplicate source of truth. Confirm no double-config divergence. |
| D3 | inc/auth.php drade_admin_redirect() | Uses absolute <base>/admin/index.php. Requires app_base_url to be correct else the redirect target is malformed. Test SEC-01 with a real base URL. |
| D4 | Payment idempotency table | Requires webhook_events (in schema.sql). Migration 001 adds only admin_login_attempts. Confirm both scripts are run. |
| D5 | Concurrency | bookings table has NO unique guard on slot; conflict check is advisory (RG-01). By design, but must be stated to the owner. |
| D6 | pay.php | If headers_sent() is true it falls back to a "Continue to payment" link with state=ready but $url may be undefined on some paths - verify the link renders. |
| D7 | Admin lockout migration | Setup throttling depends on admin_login_attempts; if 001_admin_lockout.sql is NOT applied, DB counters return -1 and the file fallback governs. Ensure both DB scripts run in E3. |
| D8 | reserve.php fallback email | Hard-codes booking@dradeconsulting.com.ng in the no-WhatsApp fallback and footer rather than reading the setting. Confirm consistent with Settings. |
| D9 | CSP | script-src/style-src include 'unsafe-inline' (weakens XSS defence, acknowledged). Acceptable given inline scripts; confirm no third-party breakage (SEC-11). |
| D10 | HSTS | Commented out in .htaccess. Confirm intentional for rollout. |

---

## 11. Exit criteria

- All dynamic tests executed on the provisioned environment with zero P1/P2 failures.
- Payment integrity (section 6) proven end-to-end in Paystack TEST, incl. webhook replay idempotency and tamper rejection.
- Authorization (section 7) proven: every admin page and api/payment/init.php deny unauthenticated access; CSRF enforced on every POST.
- Emails (both recipients) delivered and pass SPF/DKIM/DMARC.
- Concurrency risk (section 9.1) explicitly documented and accepted by the owner.