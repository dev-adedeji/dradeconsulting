# Drade Consulting — Admin v2 Backend + Page Spec

Branch: `feature/booking-payments-seo`. Target: native PHP 8.3 + MySQL on cPanel
shared hosting, no framework/build step. **Read-only spec** — no app code is
changed by this document.

Depends on: `docs/ADMIN-DESIGN.md`. Migration to be written as
`database/migrations/002_admin_v2.sql`.

---

## 0. Grounding (verified against current code)

- `bookings` status enum: `new, reviewing, confirmed, declined, paid, cancelled,
  refunded`; has `created_at`, `updated_at`, `price_set_at`,
  `payment_verified_at`, `staff_note`, `gateway`, `gateway_ref`, `amount_kobo`,
  `currency`.
- `venues(id,key,name,price_kobo,price_unit ENUM(hour,day,flat),capacity,active)`.
- `admin_users(id,email UNIQUE,password_hash,created_at,last_login_at)` — single
  admin; auth in `inc/auth.php`.
- `admin_login_attempts(id,email,ip,attempted_at)` (migration 001).
- `settings(setting_key PK, setting_value)`; `drade_setting($key,$default)`.
- Pages: `admin/index.php`, `dashboard.php`, `booking.php` (already redesigned),
  `availability.php`, `settings.php`, `logout.php`, `partials/header.php`,
  `partials/footer.php`, `assets/admin.js`; `assets/admin.css` at `?v=3`.

> ⚠ `admin/booking.php` was redesigned (logic lines 1–227 byte-identical,
> additive CSS). Do not revert.

---

## 1. DB migration — `database/migrations/002_admin_v2.sql`

Forward-only, idempotent. Does NOT drop/alter existing tables.

### 1.1 `staff_users` (merge path for `admin_users`)

```sql
CREATE TABLE IF NOT EXISTS `staff_users` (
  `id`            INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `email`         VARCHAR(150) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `name`          VARCHAR(120) NOT NULL DEFAULT '',
  `role`          ENUM('admin','staff') NOT NULL DEFAULT 'staff',
  `active`        TINYINT(1) NOT NULL DEFAULT 1,
  `created_at`    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_login_at` DATETIME NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_staff_users_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO `staff_users` (`email`, `password_hash`, `name`, `role`, `active`, `created_at`, `last_login_at`)
SELECT LOWER(TRIM(`email`)), `password_hash`, '', 'admin', 1, `created_at`, `last_login_at`
FROM `admin_users`;
```

**Recommendation: replace/merge, not keep-both as logical sources.**
`admin_users` remains physically (rollback) but the app reads only `staff_users`.

### 1.2 `booking_activity` (audit log)

```sql
CREATE TABLE IF NOT EXISTS `booking_activity` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `booking_id` INT UNSIGNED NOT NULL,
  `staff_id`   INT UNSIGNED NULL DEFAULT NULL,
  `action`     VARCHAR(40) NOT NULL,
  `detail`     TEXT NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_activity_booking` (`booking_id`, `created_at`),
  CONSTRAINT `fk_activity_booking` FOREIGN KEY (`booking_id`)
    REFERENCES `bookings` (`id`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Events: `created`, `status_confirmed`, `status_declined`, `status_cancelled`,
`status_refunded`, `price_set`, `payment_link_generated`, `paid`, `note_added`.
`staff_id` NULL for system/webhook events. No FK on `staff_id` deliberate.

### 1.3 `notifications`

```sql
CREATE TABLE IF NOT EXISTS `notifications` (
  `id`         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `type`       VARCHAR(40) NOT NULL,
  `title`      VARCHAR(160) NOT NULL,
  `body`       TEXT NULL DEFAULT NULL,
  `booking_id` INT UNSIGNED NULL DEFAULT NULL,
  `is_read`    TINYINT(1) NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_notifications_unread` (`is_read`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

Types: `booking_created`, `booking_paid`, `payment_failed`, `status_changed`.

### 1.4 `rates`

**Dedicated `rates` table; keep `venues.price_kobo/price_unit` as the default.**

```sql
CREATE TABLE IF NOT EXISTS `rates` (
  `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `venue_id`   INT UNSIGNED NOT NULL,
  `label`      VARCHAR(120) NOT NULL,
  `price_kobo` INT UNSIGNED NOT NULL DEFAULT 0,
  `unit`       ENUM('hour','day','flat') NOT NULL DEFAULT 'flat',
  `active`     TINYINT(1) NOT NULL DEFAULT 1,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_rates_venue` (`venue_id`, `active`),
  CONSTRAINT `fk_rates_venue` FOREIGN KEY (`venue_id`)
    REFERENCES `venues` (`id`) ON UPDATE CASCADE ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```

### 1.5 `booking_rules` + `payment_settings` → `settings` keys

Use the existing key/value store. Seeded keys:

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `booking_rules_min_notice_hours` | int | `24` | Min lead time |
| `booking_rules_max_advance_days` | int | `180` | Max future window |
| `booking_rules_min_hours` | int | `1` | Min duration |
| `booking_rules_require_deposit` | `0/1` | `0` | Deposit before confirm |
| `booking_rules_deposit_pct` | int | `50` | Deposit percentage |
| `booking_rules_text` | text | `''` | Customer-facing rules |
| `payments_gateway` | str | `paystack` | Active gateway |
| `payments_test_mode` | `0/1` | `1` | TEST badge in admin |
| `payments_link_expiry_hours` | int | `24` | Link lifetime |
| `payments_currency` | char(3) | `NGN` | Display currency |
| `payments_display_decimals` | `0/1` | `0` | 0 = `₦450,000` |

Secrets stay in server-only config — never in `settings`.

### 1.6 `venues` addendum (Spaces editor)

```sql
ALTER TABLE `venues` ADD COLUMN IF NOT EXISTS `description` TEXT NULL DEFAULT NULL;
ALTER TABLE `venues` ADD COLUMN IF NOT EXISTS `image_url` VARCHAR(255) NULL DEFAULT NULL;
```
(In MySQL 8 the `ADD COLUMN IF NOT EXISTS` may need a guard; use an
information_schema check or run once.)

**Rollback:** none (forward-only). Restore from backup to back out. New tables
are additive and unread until the app deploys.

---

## 2. Auth / roles spec

### 2.1 Session (`inc/auth.php`)

- `drade_admin_login()` reads `staff_users`; on success sets
  `$_SESSION['admin_id'|'admin_role'|'admin_name'|'admin_email'|'_last'|'_created']`.
- Reject `active = 0`. Keep the hardened lockout unchanged.
- `drade_admin_user()` → `array{id:int,email:string,name:string,role:string}`.

### 2.2 Guard

- Add `drade_require_admin_role(string ...$roles): array` — calls
  `drade_require_admin()`, checks `$_SESSION['admin_role']`, else `403` page +
  exit.
- Keep `drade_require_admin()` = "any authenticated staff".

### 2.3 Role matrix

| Capability | `admin` | `staff` |
| --- | --- | --- |
| View dashboard/bookings/availability/settings(read)/staff list | ✅ | ✅ |
| Confirm/decline/set price/note/generate link/cancel | ✅ | ✅ |
| Refund | ✅ | ❌ |
| Edit Settings | ✅ | ❌ |
| Staff CRUD | ✅ | ❌ |
| Rates CRUD | ✅ | ❌ |
| Delete availability blocks | ✅ | ✅ |

Enforce server-side on every POST branch.

### 2.4 Page/action gating

| Page / action | Requirement |
| --- | --- |
| `index.php` login/setup | public (setup token) |
| `dashboard.php`, `booking.php` (view) | `drade_require_admin()` |
| `booking.php` refund | `drade_require_admin_role('admin')` |
| `availability.php` add/delete | `drade_require_admin()` |
| `settings.php` view | `drade_require_admin()` |
| `settings.php` save | `drade_require_admin_role('admin')` |

### 2.5 Login page

Copy: "Staff access". First created account = `role='admin'`.

---

## 3. Activity-logging spec (write points — specified, not edited)

Helpers (foundation builder, `inc/helpers.php`):

```php
function drade_log_activity(int $bookingId, ?int $staffId, string $action, ?string $detail = null): void
function drade_notify(string $type, string $title, ?string $body, ?int $bookingId): void
```
Both fail silently (try/catch + `drade_log_error`).

| Write point | File / branch | action | staff_id | detail |
| --- | --- | --- | --- | --- |
| Request captured | `api/create-booking.php` | `created` | NULL | venue + date |
| Confirm | `admin/booking.php` `case 'confirm'` | `status_confirmed` | session id | — |
| Decline | `admin/booking.php` `case 'decline'` | `status_declined` | session id | — |
| Cancel | `admin/booking.php` `case 'cancel'` | `status_cancelled` | session id | — |
| Refund | `admin/booking.php` `case 'refund'` | `status_refunded` | session id | — |
| Set price | `admin/booking.php` `case 'set_price'` | `price_set` | session id | amount |
| Generate link | `admin/booking.php` `case 'generate_link'` | `payment_link_generated` | session id | gateway ref |
| Staff note | `admin/booking.php` `case 'staff_note'` | `note_added` | session id | excerpt |
| Paid flip | `api/payment/webhook.php` | `paid` | NULL | amount + ref |

Notifications alongside: `created`→booking_created, `paid`→booking_paid,
failed verify→payment_failed, status changes→status_changed.

---

## 4. Reports spec

**Decision: OMIT the Reports page from Admin v2** (backend not built; avoid a
dead link). Sidebar = Dashboard, Bookings, Availability, Settings, Staff. KPI
cards on the Bookings/Dashboard page cover the reporting need. A `notifications`
bell IS included (backend built), not a nav page.

---

## 5. KPI / trend spec (real data only)

Four cards, last 30 days vs previous 30 days, anchored on `created_at`.

| Card | Value (last 30d) | Delta vs prev 30d |
| --- | --- | --- |
| Bookings | `COUNT(*)` | total delta % |
| Pending | `status IN('new','reviewing')` | pending delta % |
| Confirmed | `status='confirmed'` | delta % |
| Paid revenue | `SUM(amount_kobo) status='paid'` | revenue delta % |

```sql
SELECT
  SUM(CASE WHEN `created_at` >= :a_from AND `created_at` < :a_to THEN 1 ELSE 0 END) AS total_cur,
  SUM(CASE WHEN `created_at` >= :b_from AND `created_at` < :b_to THEN 1 ELSE 0 END) AS total_prev,
  SUM(CASE WHEN `created_at` >= :a_from AND `created_at` < :a_to AND `status` IN ('new','reviewing') THEN 1 ELSE 0 END) AS pending_cur,
  SUM(CASE WHEN `created_at` >= :b_from AND `created_at` < :b_to AND `status` IN ('new','reviewing') THEN 1 ELSE 0 END) AS pending_prev,
  SUM(CASE WHEN `created_at` >= :a_from AND `created_at` < :a_to AND `status` = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_cur,
  SUM(CASE WHEN `created_at` >= :b_from AND `created_at` < :b_to AND `status` = 'confirmed' THEN 1 ELSE 0 END) AS confirmed_prev,
  SUM(CASE WHEN `created_at` >= :a_from AND `created_at` < :a_to AND `status` = 'paid' THEN `amount_kobo` ELSE 0 END) AS revenue_cur,
  SUM(CASE WHEN `created_at` >= :b_from AND `created_at` < :b_to AND `status` = 'paid' THEN `amount_kobo` ELSE 0 END) AS revenue_prev
FROM `bookings`;
```

Delta: `pct = prev > 0 ? round((cur-prev)/prev*100) : null`; null ⇒ `.delta.flat`
"New" or omit.

Tabs-with-counts (whole table):

```sql
SELECT COUNT(*) AS all_c,
  SUM(`status` IN ('new','reviewing')) AS pending_c,
  SUM(`status`='confirmed') AS confirmed_c,
  SUM(`status`='paid') AS paid_c,
  SUM(`status`='cancelled') AS cancelled_c,
  SUM(`status`='refunded') AS refunded_c,
  SUM(`status`='declined') AS declined_c
FROM `bookings`;
```

---

## 6. Per-page build spec

### 6.1 Shell — `admin/partials/header.php` + `footer.php`

- `.app-shell` grid = `.sidebar` + main column (`.topbar` + `<main class="dashboard">`).
- Sidebar items: Dashboard, Bookings, Availability, Settings, Staff; Logout in
  `.sidebar-foot`. `$adminActive` extended: `dashboard`, `bookings`,
  `availability`, `settings`, `staff`.
- Add `drade_icon()`; bump `admin.css?v=4`, `admin.js?v=3`.
- Top bar: wordmark + `.user-chip` (initials) + dropdown + `.bell`.
- Fix `drade_admin_redirect()` to absolute (owner of `inc/auth.php`).

### 6.2 Dashboard / Bookings — `admin/dashboard.php`

KPI row + tabs-with-counts + filter bar + data table + pagination. Keep existing
WHERE builder; add `venue_name` to Space column and `drade_money_display()` for
Amount. Add `pending` two-value WHERE branch.

### 6.3 Booking Detail — `admin/booking.php`

Keep the redesign (do not revert). Additive: Customer Information card, Event
Information/Schedule cards, **Activity History timeline** above the quick-action
rail. Add activity writes at each POST `case`; guard `refund` with
`drade_require_admin_role('admin')`.

### 6.4 Availability — `admin/availability.php`

Add month calendar + slot grid + Edit Availability panel + legend, alongside the
existing block list/forms. Day status derived from bookings + blocks. `reason`
maps to notes; whole-day = NULL times.

### 6.5 Settings — `admin/settings.php`

Tabbed (`?tab=`), admin-only save: **Spaces** (list + editor; needs
`venues.description`/`image_url`), **Rates** (CRUD `rates`), **Booking Rules**
(keys), **Payments** (keys + TEST badge), **Notifications** (emails/WhatsApp +
toggles), **Staff Access** (staff_users CRUD).

### 6.6 Staff

Canonical: `settings.php?tab=staff`. Sidebar "Staff" → `settings.php?tab=staff`.
A dedicated `admin/staff.php` only if the owner prefers.

---

## 7. File ownership map

| File | Owner | Change |
| --- | --- | --- |
| `database/migrations/002_admin_v2.sql` | database-engineer | NEW |
| `inc/auth.php` | foundation builder | staff login, role guard, redirect fix |
| `inc/helpers.php` | foundation builder | `drade_money_display`, `drade_log_activity`, `drade_notify`, `drade_icon` |
| `admin/partials/header.php` + `footer.php` | shell implementer | sidebar + topbar + icons |
| `assets/admin.css` | design implementer | v2 tokens + components |
| `assets/admin.js` | design implementer | menu, drawer, toasts, filter auto |
| `admin/dashboard.php` | page implementer A | KPIs, tabs-counts, table |
| `admin/booking.php` | page implementer B | timeline + activity writes |
| `admin/availability.php` | page implementer C | calendar + slots |
| `admin/settings.php` | page implementer D | tabs + staff |
| `api/payment/webhook.php` | api-engineer | add activity + notify |
| `api/notifications.php` (NEW) | api-engineer | list + mark-read |

**Rule:** one owner per file at a time. `inc/auth.php` + `inc/helpers.php` land
before any page that calls the new helpers.

---

## 8. Risks & open questions

**Risks:** dual-read window `staff_users`/`admin_users` (R1); two-agent hazard on
`booking.php` (R2); `settings` growth (R3); activity-log write cost (R4);
zero-baseline trends (R5); relative-redirect bug pre-exists (R6); no FK on
`staff_id`/`booking_id` deliberate (R7).

**Open questions (user decision):**
1. Money display: `₦450,000` (recommended) vs `NGN 450,000.00`.
2. Staff page shape: `settings.php?tab=staff` (recommended) vs `admin/staff.php`.
3. Confirm omit Reports entirely; confirm bell acceptable without a nav page.
4. Refund admin-only (recommended) — confirm.
5. `rates` table (recommended) vs extend `venues`.
6. Add `venues.description` + `image_url` — confirm.

## 9. Acceptance criteria

- [ ] `002_admin_v2.sql` runs twice with zero errors (idempotent); admins appear
      in `staff_users` as `admin`.
- [ ] Staff login against `staff_users`; deactivated refused; lockout unchanged.
- [ ] `staff` can confirm/set-price/generate-link but not refund/save Settings.
- [ ] Every state change writes one `booking_activity` row; timeline newest-first.
- [ ] KPI cards show real last-30d values; zero baseline → "New"/omitted.
- [ ] Tabs show real per-status counts consistent with "All".
- [ ] Bookings table shows all columns + "Showing X–Y of Z".
- [ ] Availability month calendar + legend + edit panel writes blocks.
- [ ] Settings has all six working tabs; Staff Access CRUD (admin-only).
- [ ] Sidebar has no dead links.
- [ ] No inline hex; `drade_h()` throughout; focus + `aria-*` per design doc.
