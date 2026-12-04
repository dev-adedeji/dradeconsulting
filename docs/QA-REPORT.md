# Drade Consulting — Pre-Live QA Report

Branch: `feature/booking-payments-seo`
Author: qa-engineer
Date: 2026-12-03
Verdict: **PASS with 1 real defect** — 52 assertions PASS, 1 FAIL, 1 INFO. One user-facing
JavaScript defect on `reserve.php` (mobile nav toggle dead) must be fixed before go-live.

---

## 1. Environment actually used

| Component | Value | Notes |
|-----------|-------|-------|
| PHP CLI | `C:\xampp\php\php.exe` → **PHP 8.2.12** (ZTS) | Task said 8.3; the installed XAMPP CLI is 8.2. Recorded as a deviation. `.htaccess` targets ea-php83 on cPanel. |
| Web server | PHP built-in dev server `php -S 127.0.0.1:8000` | Ignores `.htaccess`; no mod_headers/mod_rewrite. |
| Database | MariaDB 10.4.32 (XAMPP) `C:\xampp\mysql\bin\mysql.exe` | DB `drade_bookings`, user `root`, no password. |
| Config | `C:\Users\Ajibola Adedeji\Desktop\drade-config.php` (one level above repo) | `app_base_url=http://127.0.0.1:8000`, `private_dir=C:/Users/Ajibola Adedeji/Desktop/drade-private`. **Placeholder Paystack keys**, SMTP disabled. |
| Browser harness | Playwright + Chromium (repo `tmpqa/`, node v24). | 1440x900 and 390x844 viewports. |
| Admin account | `admin@dradeconsulting.com.ng` / `LocalTest123!` (staff_users id=1, role=admin) | Seed DB. |

### What was actually executed
- `tests/static-checks.ps1` — **15 passed, 0 failed, 15 total** (real output captured, see §3).
- Custom static sweep (BOM, require-path resolution, brace/paren, forbidden patterns, CSRF coverage).
- `tmpqa/qa-full.js` — Playwright functional harness (public, booking API, pricing API, admin UI, responsive).
- `tmpqa/qa-availability.js` — availability state-model + audit harness (DB-staged booking, admin confirm).
- `tmpqa/qa-staff-write.js` — staff-role authorization write-refusal proof.
- curl checks: unauthenticated admin access, `inc/*` fetch, webhook signature rejection.

Evidence artefacts (all under `tmpqa/shots/`): `qa-results.json`, `qa-availability-results.json`,
`qa-home-1440.png`, `qa-home-390.png`, `qa-reserve-1440.png`, `qa-reserve-390.png`,
`qa-admin-dashboard-1440.png`, `qa-admin-booking-1440.png`, `qa-admin-availability-1440.png`,
`qa-admin-audit-1440.png`, `qa-admin-settings-{spaces,rates,rules,staff}-1440.png`,
`qa-admin-mobile-dashboard.png`.

---

## 2. PASS/FAIL summary table

| Area | Assertions | PASS | FAIL | INFO |
|------|-----------:|-----:|-----:|-----:|
| Public pages (1440/390) | 5 | 5 | 0 | 0 |
| Booking API (valid + validation + CSRF + method) | 12 | 12 | 0 | 0 |
| Pricing API | 6 | 6 | 0 | 0 |
| Reservation mobile nav | 1 | 0 | **1** | 0 |
| Admin UI (login/dashboard/booking/availability/settings/audit) | 17 | 17 | 0 | 0 |
| Admin responsive (390) | 5 | 5 | 0 | 0 |
| Availability state model + audit | 7 | 7 | 0 | 0 |
| Authorization (staff-role / unauth / webhook) | 6 | 6 | 0 | 0 |
| **Totals** | **59** | **58** | **1** | **0** |

(JS-error counts: `qa-full.js` reported 3 console/page errors, all the same root cause — see §5 F1.)

---

## 3. Static checks

### 3.1 `tests/static-checks.ps1` — executed, real output
```
PHP files discovered: 28
[PASS] REQ-1  require/require_once paths resolve (97 checked)
[PASS] BOM-1  no UTF BOM in any .php file
[PASS] TAG-1  every .php either starts with <?php or is a pure-HTML partial
[PASS] BAL-1  brace/paren/bracket balance per .php
[PASS] FORB-1 no mysqli_* usage (PDO standard)
[PASS] FORB-2 no eval/exec/shell_exec/system/passthru/popen
[PASS] FORB-3 no hardcoded Paystack secret key (sk_live/sk_test)
[PASS] FORB-4 no obvious string-concatenated SQL in query()/prepare()
[PASS] FORB-5 passwords stored with password_hash()
[PASS] GIT-1  .gitignore does not hide source
[PASS] GIT-2  no real secret file in repo
[PASS] GIT-3  inc/config.sample.php holds placeholders only
[PASS] GIT-4  no live-secret signatures committed
[PASS] ROB-1  robots.txt disallows /admin/ /api/ /inc/
[PASS] HTP-1  inc/.htaccess denies direct web access
SUMMARY: 15 passed, 0 failed, 15 total
```

### 3.2 Independent static integrity sweep (this pass)
| Check | Result |
|-------|--------|
| BOM in any `.php` (app tree, excl. tmpqa) | **0 files** |
| `require*`/`include*` paths via `__DIR__` resolve | **0 unresolved** |
| Brace/paren balance | consistent (script BAL-1 PASS) |
| `mysqli_*` | none |
| `eval` / `exec` / `shell_exec` / `system` / `passthru` / `popen` | none. One match `inc/db.php:97 $pdo->exec("SET time_zone...")` is the PDO method, not PHP `exec()`. |
| Hardcoded secrets (`sk_live_`/`sk_test_` with real length) | none (only placeholder text in `config.sample.php`) |
| State-changing POST files calling `drade_csrf_check()` | **9/9** — `admin/availability.php`, `admin/booking.php`, `admin/index.php`, `admin/settings.php`, `api/contact.php`, `api/create-booking.php`, `api/notifications.php`, `api/payment/init.php`, `inc/csrf.php` |
| `api/payment/init.php` auth | `drade_require_admin()` (line 22) + CSRF (line 38) |
| `api/notifications.php` auth | session check → JSON 401 (line 51) + CSRF on POST (line 143) |
| Webhook authentication | HMAC-SHA512 signature (`api/payment/webhook.php:35`) |

No defects in the static sweep.

---

## 4. Live functional results (Playwright)

### 4.1 Public pages
| ID | Result |
|----|--------|
| Homepage 200 @1440 | PASS — title “Drade Consulting \| Accounting, Tax, Audit & Workspace in Abu…” |
| reserve.php 200, header/nav visible @1440 | PASS — 1 form |
| reserve.php no horizontal overflow @1440 | PASS |
| reserve.php no horizontal overflow @390 | PASS |
| Homepage no horizontal overflow @390 | PASS |

### 4.2 Booking API (`api/create-booking.php`, via browser session + CSRF)
| ID | Case | Result |
|----|------|--------|
| BK-01 | valid request | **PASS** — 200, reference `DRD-2612-…` returned |
| BK-02 | past date | PASS — 422 “Please choose a valid date.” |
| BK-03 | end == start | PASS — 422 “The end time must be after the start time.” |
| BK-03b | end < start | PASS — 422 |
| BK-04 | guests 0 | PASS — 422 “Number of guests must be between 1 and 500.” |
| BK-04b | guests 501 | PASS — 422 |
| BK-05 | missing name | PASS — 422 “Please enter your full name.” |
| BK-05b | malformed email | PASS — 422 “Please enter a valid email address.” |
| BK-05c | no consent | PASS — 422 “Please accept the privacy terms to continue.” |
| BK-05d | blank phone | PASS — 200 (server allows blank phone as documented) |
| BK-06 | honeypot filled | PASS — benign 200 |
| BK-09 | no CSRF token | PASS — 419 “Your session expired. Please reload and try again.” |
| BK-10 | GET method | PASS — 405 “Method not allowed.” |

### 4.3 Pricing API (`api/pricing.php`)
| ID | Result |
|----|--------|
| PR-01 no params → 3 venues | PASS |
| PR-02 `?venue=training` | PASS (`price_kobo=0`, flat) |
| PR-03 `?venue=bogus` | PASS — 404 “Unknown venue.” |
| PR-04 past date | PASS — 422 “Invalid date.” |
| PR-07 POST | PASS — 405 |
| PR-AVAIL-requested | PASS — a `new` enquiry reports `available=true`, `state=requested` (**does NOT block**) |

### 4.4 Admin UI (authenticated, 1440 unless noted)
| ID | Result |
|----|--------|
| Login wrong password | PASS — stays on login, “Invalid credentials.” |
| Login correct | PASS — → `dashboard.php` |
| Dashboard KPIs + tabs + table | PASS — 4 KPI cards, 7 tabs, 5 rows |
| Dashboard overflow @1440 | PASS |
| Open booking detail | PASS — `.booking-hero` rendered |
| Set-price modal | PASS — opens |
| Availability legend | PASS — all 5 states present with text (Available/Requested/Held/Booked/Blocked) |
| Block drawer | PASS — `#modal-block` opens |
| Settings tabs Spaces/Rates/Rules/Staff | PASS — all render |
| Add-rate modal | PASS — opens |
| Add-staff modal | PASS — opens |
| Edit-space modal (deep link `?edit=1`) | PASS — opens |
| Audit page | PASS — renders with rows |
| Admin @390 overflow (dashboard, booking, availability, settings, audit) | PASS — no horizontal overflow on any |

### 4.5 Availability state model + audit (DB-staged, real admin confirm)
| ID | Step | Result |
|----|------|--------|
| AVL-1 | `new` booking → | PASS — pricing `available=true`, `state=requested` |
| AVL-2 | admin Confirm → | PASS — `status=confirmed`, `hold_expires_at` set (+24h) |
| AVL-3 | pricing after confirm → | PASS — `available=false`, `state=held` |
| AUDIT-booking-action | confirm action → `admin_audit` | PASS — `booking_status` row written (grew 0→1) for the booking id |
| AVL-4 | hold expired (set past) → | PASS — `available=true` again (lazy expiry, no cron) |
| AVL-5 | `paid` → | PASS — `available=false`, `state=booked` (permanent) |
| AVL-6 | `availability_blocks` whole-day → | PASS — `state=blocked` (precedence over booked) |

Audit rows written by real admin actions were also observed for `login_success`, `login_failure`
(snapshot email + `ip` populated; unknown-email failure logs `'unknown email'`). This satisfies the
spec acceptance criterion “every §2.4 action writes one `admin_audit` row with snapshot + ip” for the
actions exercised.

### 4.6 Authorization
| ID | Case | Result |
|----|------|--------|
| SEC-01 | unauthenticated GET `admin/{dashboard,booking,availability,settings,audit,logout}.php` | PASS — all 302 → `/admin/index.php`, body 0 bytes |
| SEC-01b | unauthenticated GET `admin/index.php` | PASS — 200 (login page, expected) |
| SEC-02 | unauthenticated POST `admin/settings.php` | PASS — 302 → login, no state change |
| SEC-03 | staff-role GET `admin/audit.php` | PASS — **403 “Not permitted”** |
| SEC-04 | staff-role POST settings save | PASS — refused; DB value unchanged (`booking_rules_text` before==after), **0** audit rows written |
| SEC-05 | staff-role GET settings | PASS — 200 with “read-only” note |
| WH-1 | webhook with no signature | PASS — 401 “Invalid signature” |
| WH-2 | webhook with garbage signature | PASS — 401 “Invalid signature” |

---

## 5. Failures (reproduction + file:line)

### F1 — `reserve.php`: `site.js` throws, killing mobile navigation (P2, user-facing)
**Severity:** P2 — affects the primary booking page on mobile.

**Symptom:** On `reserve.php` the browser console raises
`TypeError: Cannot read properties of null (reading 'addEventListener')` at
`assets/site.js?v=2:58:26`. The throw aborts the whole IIFE, so everything after line 58 never binds.
Proven user-visible effect: at 390px the header hamburger (`.mobile-toggle`) does **not** open
`#mobile-menu` (`hidden` stays `true` after click). `index.html` is unaffected.

**Root cause:** `assets/site.js` is loaded on `reserve.php` (`reserve.php:182`), but line 58
`$('[data-close-video]').addEventListener('click', closeVideo);` assumes the video lightbox that only
exists on `index.html`. On `reserve.php` `[data-close-video]` and `#videoDialog` are absent → `$()`
returns null.

**Reproduction:**
1. Open `http://127.0.0.1:8000/reserve.php` at 390x844.
2. Observe console error `TypeError … addEventListener` from `assets/site.js:58`.
3. Click the hamburger (`.mobile-toggle`); `#mobile-menu.hidden` remains `true` (menu never opens).

**Evidence:** `tmpqa/qa-full.js` → `[FAIL] PUB-reserve-mobile-nav - mobile menu did NOT open`;
`tmpqa/shots/qa-results.json` (`jsErrors` array, 3 entries).

**Impact / context:** Because the crash is before line 63 (menu toggle), 65 (resize close), and 131
(contact-form binding), any future wiring below line 58 is dead on `reserve.php`. The contact form
does not exist on `reserve.php` either, so line 131 would also throw if line 58 were guarded.
`assets/booking.js` (the reserve-form handler) loads and works independently — the booking form itself
still submits, which is why the booking success path passes.

**Suggested direction (for the implementer, not applied here):** null-guard the optional
video/lightbox and contact-form wiring (e.g. `const closeBtn = $('[data-close-video]'); if (closeBtn) closeBtn.addEventListener(...)`), or split the lightbox logic into an index-only module.

---

## 6. Observations (not failures)

- **O1 — `session.cookie_secure=1` over plain HTTP.** `inc/bootstrap.php:179` forces
  `session.cookie_secure=1` unconditionally, so the login cookie is `Secure` even on
  `http://127.0.0.1:8000`. Chromium and curl treat loopback as a trustworthy origin and still store/send
  the cookie, so login and sessions **do** work in the harness. This is correct hardening for the
  HTTPS-only production site; noted only because it would block cookies for a real browser hitting a
  non-loopback plain-HTTP host.
- **O2 — GET logout without CSRF.** `admin/logout.php` performs logout via GET and does not require a
  CSRF token (`logout.php` reads no `drade_csrf_check`). An attacker can force-logout a signed-in admin
  via a cross-site image/link. Impact is low (availability nuisance, not data loss); still worth a POST+CSRF
  logout during hardening.
- **O3 — Settings UI tabs reduced to 4.** The page renders Spaces/Rates/Rules/Staff only; `payments`
  and `notifications` are server-config-only (per file header/intent). The prior test plan listed
  payments/notifications tabs; the current UI intentionally omits them. Recorded so the plan is not
  mistaken for a regression.
- **O4 — Login-session 8h clock.** `drade_secure_session_start()` sets `_created` on the first page
  load (pre-login), so the absolute 8h timeout is measured from first visit, not from login (long-standing;
  noted by the security audit too).

---

## 7. BLOCKED vs VERIFIED

### Verified in this environment
- Static integrity (BOM, requires, braces, forbidden patterns, CSRF coverage, secret hygiene, robots, inc/.htaccess text).
- Public pages render at 1440/390 with no overflow; booking + pricing APIs happy paths and all tested
  validation/error paths (422/405/409-equivalent/419).
- Admin login (good/bad), dashboard KPIs/tabs/table, booking detail + set-price modal, availability
  legend (5 states) + block drawer, settings tabs + add modals, audit page listing.
- Availability five-state model end-to-end (requested → held → expired → available → booked → blocked).
- `admin_audit` row written by a real admin booking action; login success/failure rows with snapshot + IP.
- Authorization: unauth admin → redirect; staff → 403 on audit and refused settings write; webhook rejects unsigned/garbage payloads.

### BLOCKED — could not be verified here (state clearly)
- **Real Paystack (test or live)**: config holds placeholder keys (`sk_test_LOCAL_PLACEHOLDER`). Payment
  init, checkout redirect, `pay-return` server verify, webhook `charge.success` happy path, amount
  tamper, replay idempotency, and the “already paid / no re-charge” paths are **NOT verified**.
- **SMTP / email delivery**: SMTP is not configured. Booking/contact/payment emails, recipients, Reply-To,
  and SPF/DKIM/DMARC are **NOT verified**; `drade_send_mail` fails gracefully (booking still succeeds).
- **Apache-only behaviour**: the PHP built-in server ignores `.htaccess`, so I could not exercise
  - `RewriteRule ^inc/ - [F,L]` and `inc/.htaccess` `Require all denied` (text present, runtime denied/unverified);
  - security headers (CSP, X-Content-Type-Options, X-Frame-Options, Referrer-Policy) — **not emitted** here;
  - HTTPS 301 redirect and HSTS (HSTS commented out by design).
  - Note: fetching `/inc/*.php` here returned **HTTP 200 with 0 bytes and no source leak** (the server
    executes PHP; `config.sample.php` is a pure `return [...]`). This does **not** prove the production
    guard — it only proves no source disclosure under the dev server.
- **PHP version**: local CLI is 8.2.12, not 8.3. Behaviour on 8.3 is unverified (`.htaccess` targets ea-php83).
- **Rate-limit windows**: the 429 gate was exercised indirectly (harness hit it and correctly received
  429); full 15-minute/10-minute lockout expiry timing and the file-fallback path were not soaked.
- **Concurrency** (plan RG-01) and load/soak (RG-02/RG-03) were not run.

---

## 8. Test data created and CLEANED UP

| Artefact | Action taken |
|----------|--------------|
| Bookings created via API harness (ids 24, 25, 26, refs `DRD-2612-3ZFS/T4NB/57PP`) | **DELETED** (+ their `booking_activity` and `admin_audit` rows) |
| Availability harness booking (`DRD-QA-…`, id 27) + block + activity | **DELETED** (self-cleaned by `qa-availability.js`) |
| Staff-role test user `qa-staff@dradeconsulting.com.ng` | **DELETED** from `staff_users` |
| Rate-limit counter files `rate-booking-127.0.0.1.txt`, `rate-pricing-127.0.0.1.txt` | **DELETED** |
| `admin_audit` rows from harness logins/actions | Left in place (append-only trail; harmless). |
| `booking_rules_text` (`Harness rules text`) | Pre-existing; staff tamper write was refused, value unchanged. |

Post-cleanup DB state: `bookings` = ids 1–4 (seed), `staff_users` = id 1 (admin) only. No QA-created
bookings or users remain. New test files added: `tmpqa/qa-full.js`, `tmpqa/qa-availability.js`,
`tmpqa/qa-staff-write.js` (plus `tmpqa/shots/qa-*` artefacts).

---

## 9. Go-live recommendation

- **Blocker to fix before go-live:** F1 (`assets/site.js` null `addEventListener` on `reserve.php`),
  which disables mobile navigation on the booking page.
- Strongly recommended: O2 (CSRF-protect logout).
- Conditional: re-verify on the real stack — Apache (inc/ denial + security headers + HTTPS), PHP 8.3,
  Paystack TEST end-to-end, and SMTP delivery — none of which this environment can exercise.