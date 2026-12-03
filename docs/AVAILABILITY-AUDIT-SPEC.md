# Drade Consulting — Payment-Driven Availability + Admin Audit Log Spec

Branch: `feature/booking-payments-seo`. Native PHP 8.3 + MySQL on cPanel shared
hosting, no framework/build step. **Read-only spec** — no app code changed here.

Depends on: `docs/ADMIN-DESIGN.md`, `docs/ADMIN-V2-SPEC.md`, migration
`002_admin_v2.sql`. New migration: `003_availability_audit.sql`.

Grounding: `bookings.status` enum = `new, reviewing, confirmed, declined, paid,
cancelled, refunded`. `inc/helpers.php`: `drade_overlapping_booking()` blocks on
`status IN ('confirmed','paid')`; `drade_blocked_slot()`, `drade_log_activity()`,
`drade_notify()`, `drade_setting()`, `drade_log_error()`; `drade_client_ip()` in
`inc/auth.php`. `api/create-booking.php` inserts `status='new'`. `api/pricing.php`
reports `available = !overlapping && !blocked`.

---

## Section 1 — Slot-state model (Problem A)

### 1.1 The five slot states
Derived, never stored. No new booking status enum value.

| State | Meaning | Blocks a new request? |
| --- | --- | --- |
| **Available** | Nothing blocking covers the slot. | No |
| **Requested** (soft) | A `new`/`reviewing` enquiry covers the slot. Unpaid, unconfirmed. | **No** |
| **Held** | A `confirmed`-but-unpaid booking, within its hold window. | **Yes**, until expiry |
| **Booked** | A `paid` booking, or confirmed whose payment was verified. | **Yes** (permanent) |
| **Blocked** | A staff `availability_blocks` row covers the slot. | **Yes** |

Availability depends on *who pays and when*: an enquiry is soft and must not lock
the calendar; confirming reserves the space (**Held**) for a bounded rescue
window; payment makes it **Booked** and permanent.

### 1.2 Exact blocking rule
A booking blocks when **either**:
1. `status='paid'` (permanent), **or**
2. `status='confirmed'` **and** its hold has not expired.

Does not block: `new`/`reviewing` (Requested), `declined`/`cancelled`/`refunded`
(released), `confirmed` with expired hold (auto-released on read).
`availability_blocks` always block. Precedence: **Blocked > Booked > Held >
Requested > Available**. Overlap boundary unchanged (inclusive).

### 1.3 Hold expiry
- New setting `payments_hold_expiry_hours` (int, default `24`) — distinct from
  `payments_link_expiry_hours`.
- On `confirm`: `hold_expires_at = NOW() + INTERVAL <hours> HOUR`.
- Blocks while `hold_expires_at IS NULL OR hold_expires_at > NOW()` (NULL = legacy
  confirmed rows; treat as still held).
- **Lazy expiry on read** (compare against `NOW()` everywhere). No cron required.
- Optional `admin/availability.php?action=sweep_holds` (admin-only) writes a
  `booking_activity` row `hold_expired` per released row; not required for
  correctness.

### 1.4 DB changes
```sql
ALTER TABLE `bookings`
  ADD COLUMN `hold_expires_at` DATETIME NULL DEFAULT NULL AFTER `price_set_at`;
-- guarded via information_schema like the 002 venues addendum

KEY `idx_bookings_venue_date_status_time`
  (`venue_id`, `booking_date`, `status`, `start_time`, `end_time`);
```

### 1.5 Function changes — `inc/helpers.php`
Replace the predicate in `drade_overlapping_booking()` (keep signature +
`$excludeRef`):
```php
WHERE ... AND (
    `status` = 'paid'
 OR (`status` = 'confirmed'
     AND (`hold_expires_at` IS NULL OR `hold_expires_at` > NOW()))
)
AND `start_time` <= :end AND `end_time` >= :start
```
Add:
```php
/** Derive slot state: 'blocked'|'booked'|'held'|'requested'|'available'. */
function drade_slot_state(int $venue_id, string $date, string $start, string $end): string
```
Blocked → blocks → blocking bookings (`booked` if any paid else `held`) →
`new`/`reviewing` → `requested` → `available`. `drade_overlapping_booking()` stays
the fast boolean path for public endpoints. `drade_blocked_slot()` unchanged.

### 1.6 Why derive, not mutate
Write-on-read inside a public availability query would race and surprise. Derive
keeps reads pure; the only mutation is the explicit sweep (§1.3).

### 1.7 Public impact — `api/pricing.php`, `api/create-booking.php`
- `api/pricing.php`: no signature change; `available` now correct via the updated
  `drade_overlapping_booking()`. Add `'state'` (available|held|booked|blocked).
  `requested` must still report `available = true`.
- `api/create-booking.php`: no change; still inserts `status='new'`. Enquiry-first
  flow unchanged — a new request never blocks anyone.

### 1.8 Admin impact — `admin/availability.php`
Five-state derivation + legend. Day labels: Available / Requested / Held / Booked
/ Blocked. Slot grid colours each hour; `Held` shows remaining time ("Held · 6h
left"). Legend text + `aria-label` (never colour alone). Calendar dot order
`['blocked','booked','held','requested','available']` (≤3/day). CSS: add
`.slot.requested/.held/.booked` + legend swatches to `assets/admin.css`.

### 1.9 Held → Booked recording
- **Webhook**: on verified `paid`, also set `hold_expires_at = NULL`; keep
  `drade_log_activity('paid')`; add `drade_audit('payment_verified','booking',$id,$ref)`.
- **`pay-return.php`**: must not flip status directly (not the authority); if it
  does a server-side verify that sets `paid`, mirror the webhook (clear hold +
  audit).
- **`admin/booking.php`**: `confirm` sets `status='confirmed'` +
  `hold_expires_at = NOW()+INTERVAL :hours HOUR`; `generate_link` optionally
  refreshes `hold_expires_at = GREATEST(...)`; `decline`/`cancel`/`refund` set
  `hold_expires_at = NULL`; each calls `drade_audit(...)`.

---

## Section 2 — Global admin audit log (Problem B)

### 2.1 Distinction
`booking_activity` = a booking's own timeline (shown to staff on the booking
detail). `admin_audit` = system-wide security/ops trail (who did what, when,
where), including actions with no booking. Overlap acceptable.

### 2.2 Table `admin_audit`
```sql
CREATE TABLE IF NOT EXISTS `admin_audit` (
  `id`                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `staff_id`             INT UNSIGNED NULL DEFAULT NULL,
  `staff_email_snapshot` VARCHAR(150) NOT NULL DEFAULT '',
  `action`               VARCHAR(60) NOT NULL,
  `entity`               VARCHAR(40) NULL DEFAULT NULL,
  `entity_id`            INT UNSIGNED NULL DEFAULT NULL,
  `detail`               TEXT NULL DEFAULT NULL,
  `ip`                   VARCHAR(45) NULL DEFAULT NULL,
  `created_at`           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_audit_staff` (`staff_id`,`created_at`),
  KEY `idx_audit_action` (`action`,`created_at`),
  KEY `idx_audit_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
```
`staff_email_snapshot` captured at write time (survives renames/deletion).
No FK (deliberate). `ip` VARCHAR(45) fits IPv6.

### 2.3 Helper `inc/helpers.php`
```php
/** Append one admin_audit row. Fail-safe: never throws. */
function drade_audit(string $action, ?string $entity=null, ?int $entityId=null,
                     ?string $detail=null, ?int $staffId=null): void
```
Actor from `$_SESSION['admin_id']`/`admin_email` when `$staffId` null;
`ip = drade_client_ip()` truncated to 45; try/catch + `drade_log_error`.

### 2.4 Actions to log
`login_success`, `login_failure`, `logout`, `staff_create`, `staff_deactivate`,
`staff_role_change`, `settings_save`, `rate_add`, `rate_delete`, `space_update`,
`block_add`, `block_delete`, `booking_status`, `refund`,
`payment_link_generated`, `payment_verified`, optional `hold_expired`.
Never log passwords, tokens, or card data. Login-failure: log `'unknown email'`
for non-accounts (Q4).

### 2.5 Pages
**`admin/audit.php` (NEW, admin-only, read-only).** Guard
`drade_require_admin_role('admin')`. GET filters: staff, action, from/to, q.
Paginated (50/page), newest first, reusing `.filters`/`.data-table`/`.table-foot`.
Columns: When, Staff, Action, Entity, Detail, IP. Add "Audit" sidebar item
(`drade_icon('shield')`), `$adminActive='audit'`.
**Recommendation: page only, no dashboard card.**

### 2.6 IP capture safety
`drade_client_ip()` (validated), record only, never authorize on it; truncate 45;
never store bodies/tokens/hashes/card payloads.

---

## Section 3 — Migration `003_availability_audit.sql`
Forward-only, idempotent, after `002`. `SET NAMES utf8mb4;`.
1. `bookings.hold_expires_at` (information_schema-guarded PREPARE).
2. `idx_bookings_venue_date_status_time` (guarded).
3. `INSERT IGNORE` setting `payments_hold_expiry_hours='24'`.
4. `CREATE TABLE IF NOT EXISTS admin_audit` (§2.2).
5. Backfill: `UPDATE bookings SET hold_expires_at = NOW()+INTERVAL 24 HOUR WHERE
   status='confirmed' AND hold_expires_at IS NULL;`
Rollback: none (forward-only).

---

## Section 4 — File ownership map
| File | Owner | Change |
| --- | --- | --- |
| `database/migrations/003_availability_audit.sql` | database-engineer | NEW |
| `inc/helpers.php` | foundation builder | edit overlap; ADD `drade_slot_state()`, `drade_audit()` |
| `api/pricing.php` | api-engineer | add `state` field |
| `api/payment/webhook.php` | api-engineer | clear hold on paid; audit |
| `pay-return.php` | api-engineer | clear hold on verified path; audit |
| `api/create-booking.php` | api-engineer | verify only |
| `admin/booking.php` | page implementer B | confirm sets hold; decline/cancel/refund clear; audit |
| `admin/availability.php` | page implementer C | 5-state derivation, legend, slots |
| `admin/audit.php` | page implementer E | NEW read-only page |
| `admin/settings.php` | page implementer D | audit on staff/rate/space/settings writes |
| `admin/index.php` | auth owner | audit login success/failure |
| `admin/logout.php` | auth owner | audit logout |
| `admin/partials/header.php` | shell implementer | Audit sidebar item |
| `assets/admin.css` | design implementer | `.slot.requested/.held/.booked` + legend |
Rule: one owner/file; helpers land before callers.

---

## Section 5 — Risks & open questions
**Risks:** R1 expired hold still shows `status='confirmed'` in the list (show a
"Hold expired" badge); R2 three-query derivation on month view (indexed; EXPLAIN);
R3 same-second request vs confirm still advisory (pre-existing); R4 audit write
negligible; R5 `hold_expires_at IS NULL` MUST mean still held; R6 backfill grants
legacy confirmed rows a fresh 24h.

**Open questions (user decision):**
1. New `payments_hold_expiry_hours` (recommended) vs reuse link expiry.
2. Default 24h (recommended) vs 48/72h.
3. Audit page admin-only (recommended) vs staff read.
4. Login-failure detail: `'unknown email'` (recommended) vs raw email.
5. Include optional `sweep_holds` now vs defer.
6. `generate_link` refresh hold window (recommended: yes).

---

## Section 6 — Acceptance criteria
- [ ] `003` runs twice, zero errors; column/table/setting exist.
- [ ] `new`/`reviewing` covers a slot but `api/pricing.php` reports `available=true`.
- [ ] confirm sets `hold_expires_at`; slot then unavailable (Held blocks).
- [ ] after expiry the slot is `available` again with no cron (lazy).
- [ ] legacy NULL holds keep blocking.
- [ ] verified payment: `status='paid'`, `hold_expires_at=NULL`, permanently blocked.
- [ ] `paid` blocks even after any hold window.
- [ ] staff blocks still block; precedence visible.
- [ ] legend shows all five states with text; no colour-only.
- [ ] every §2.4 action writes one `admin_audit` row with snapshot + ip.
- [ ] `admin/audit.php` admin-only, read-only, filters + paginates; staff gets 403.
- [ ] sidebar has "Audit"; no dead links.
- [ ] `drade_audit()` fail-safe.
- [ ] no new status enum values; derived only.
- [ ] output via `drade_h()`; no inline hex; no new deps.
