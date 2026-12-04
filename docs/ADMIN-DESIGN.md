# Drade Consulting — Admin Console Design Language (v2)

Single source of truth for `assets/admin.css` v2 and every admin page in the
**Admin v2** rebuild. Anything not defined here must be added here first, then
implemented. The existing v3 stylesheet (`.dashboard`, `.stats`, `.tabs`,
`.filters`, `.records`, `.record`, `.status-pill`, `.booking-*`) is the seed of
this system; v2 keeps the dark/gold identity and adds the sidebar shell,
iconography, KPI/trend cards, tabs-with-counts, data table, calendar, tabbed
settings, timeline and toast set.

Status: **DESIGN SPEC (planning).** Not yet implemented.

---

## 0. Design principles

1. **Dark, editorial, calm.** Near-black surfaces, warm gold accent, generous
   whitespace.
2. **One accent.** Gold (`--gold`) signals: active nav, primary action, focus,
   emphasis numbers. Never a second brand hue.
3. **Data first.** Numbers large and legible; chrome quiet. A delta is shown
   only when computed from real data, otherwise omitted.
4. **Escape at the edge.** All data through `drade_h()`. No inline colours.
5. **Progressive enhancement.** Shell, tabs (links), filters (GET form) and
   tables work with JS disabled; `assets/admin.js` only upgrades.
6. **Native, no build step.** Plain CSS custom properties in one file.

---

## 1. Design tokens

### 1.1 Colour — surfaces

| Token | Value | Use |
| --- | --- | --- |
| `--bg` | `#0d0f10` | App background (body) |
| `--surface-1` | `#131415` | Page panels, empty states |
| `--surface-2` | `#151717` | Cards (`.record-detail`, `.record`) |
| `--surface-3` | `#1a1c1c` | Raised cards, hero band, dropdowns |
| `--surface-inset` | `#101213` | Inputs / table header fill |
| `--sidebar-bg` | `#08090a` | Left sidebar + top bar |
| `--scrim` | `rgba(0,0,0,.55)` | Right-panel / modal overlay |
| `--overlay-shadow` | `0 25px 60px rgba(0,0,0,.45)` | Floating panels |

### 1.2 Colour — gold accent

| Token | Value | Use |
| --- | --- | --- |
| `--gold` | `#d7b36a` | Primary accent |
| `--gold-strong` | `#c49c54` | Primary button border |
| `--gold-deep` | `#a08a63` | Muted label text |
| `--gold-soft` | `rgba(215,179,106,.18)` | Focus ring, active nav wash |
| `--gold-line` | `linear-gradient(90deg,transparent,var(--gold),transparent)` | 2px top rule |

### 1.3 Colour — text tiers

| Token | Value | Use |
| --- | --- | --- |
| `--text-1` | `#f6f1e7` | Body / primary |
| `--text-2` | `#d8d5cc` | Strong secondary |
| `--text-3` | `#b8b8b3` | Secondary metadata |
| `--text-4` | `#8f918c` | Muted / placeholder / disabled |
| `--text-on-gold` | `#0d0f10` | Text on a gold fill |

### 1.4 Colour — borders & lines

| Token | Value | Use |
| --- | --- | --- |
| `--line` | `#363635` | Standard hairline |
| `--line-strong` | `#3b382f` | Section separators inside cards |
| `--line-input` | `#50504b` | Input borders |
| `--line-hover` | `#6a6a62` | Hover border |
| `--line-gold` | `#6b5a37` | Hover border on interactive cards |

### 1.5 Status colours (booking status enum)

Pill base: `.status-pill { border:1px solid transparent; border-radius:2px;
padding:6px 11px; font-size:10px; font-weight:700; letter-spacing:.1em;
text-transform:uppercase; }`. All **seven** enum values have a rule.

| Status | Class | Background | Border | Text |
| --- | --- | --- | --- | --- |
| `new` | `.status-new` | `#1d1712` | `#8a6f3c` | `#e3c28f` |
| `reviewing` | `.status-reviewing` | `#141c26` | `#536e90` | `#bad5ff` |
| `confirmed` | `.status-confirmed` | `#12211a` | `#4e8554` | `#a8e9a1` |
| `paid` | `.status-paid` | `#12211a` | `#4e8554` | `#a8e9a1` |
| `declined` | `.status-declined` | `#241414` | `#a85c5c` | `#e59e9e` |
| `cancelled` | `.status-cancelled` | `#1c1d1c` | `#5a5a55` | `#cfcfc9` |
| `refunded` | `.status-refunded` | `#141c26` | `#536e90` | `#bad5ff` |

Semantic tokens:

| Token | Value | Meaning |
| --- | --- | --- |
| `--ok` | `#a8e9a1` | Positive trend, "available" |
| `--warn` | `#e3c28f` | Limited capacity, caution |
| `--danger` | `#e59e9e` | Negative trend, blocked, destructive |
| `--info` | `#bad5ff` | Informational |
| `--ok-bg` / `--warn-bg` / `--danger-bg` | `#12211a` / `#1d1712` / `#241414` | Tinted surfaces |

### 1.6 Type

Manrope (display/numerals) + DM Sans (body).

| Token | Value | Use |
| --- | --- | --- |
| `--font-display` | `"Manrope", system-ui, sans-serif` | KPIs, titles, amounts |
| `--font-body` | `"DM Sans", system-ui, sans-serif` | Body |
| `--fs-xs` | `10px` | Eyebrows, pills, table head |
| `--fs-sm` | `12px` | Metadata, help text |
| `--fs-base` | `14px` | Body |
| `--fs-md` | `16px` | Card titles |
| `--fs-lg` | `23px` | Record headings |
| `--fs-xl` | `27px` | Detail hero name |
| `--fs-kpi` | `34px` | KPI number |
| `--fs-h1` | `clamp(32px,3.6vw,50px)` | Page hero title |
| `--tracking-eyebrow` | `.24em` | Eyebrow |
| `--tracking-tight` | `-.04em` | Headings |

### 1.7 Spacing scale (4px base)

`--sp-1:4 --sp-2:8 --sp-3:12 --sp-4:16 --sp-5:18 --sp-6:20 --sp-7:24 --sp-8:28
--sp-9:32 --sp-10:40 --sp-12:56`. Standard card padding = `20px 28px`.

### 1.8 Radii

Near-square. `--radius-sm:2px` (pills, notices, buttons), `--radius-md:4px`
(dropdowns, toasts only). Never round cards or inputs.

### 1.9 Shadows

| Token | Value | Use |
| --- | --- | --- |
| `--shadow-btn` | `0 10px 24px rgba(0,0,0,.25)` | Buttons |
| `--shadow-card-hover` | `0 16px 34px rgba(0,0,0,.3)` | Record/card hover |
| `--shadow-panel` | `0 25px 60px rgba(0,0,0,.45)` | Dropdown, right panel, toast |

### 1.10 Iconography

- Inline SVG, 1.5px stroke, `currentColor`, 20×20 viewBox, rounded caps. No icon
  font/sprite/CDN.
- `drade_icon(string $name, int $size = 20): string` — the ONLY place SVG path
  data lives. Icons: `dashboard, bookings, availability, settings, staff,
  logout, bell, search, calendar, person, money, chevron-left, chevron-right,
  plus, check, x, shield, chart`.
- Nav 18px; KPI 20px in a 40px tinted square; inline button 16px; empty-state
  26px. Colour inherits text; KPI chip `--gold-soft` bg + `--gold` stroke.
- A11y: decorative icons `aria-hidden="true"`; icon-only buttons get
  `aria-label`. No emoji as icons.

### 1.11 Motion

`--t-fast:.2s`, `--t-slow:.3s`, easing `ease`. Respect
`prefers-reduced-motion: reduce`. Hover lift `-1px` buttons, `-2px` cards.

### 1.12 Money display

`drade_money_display(int $kobo, string $cur = 'NGN'): string`:
- **Recommended:** `₦450,000` — `₦` (U+20A6), `number_format`, **no space**.
- Keep `drade_money()` (`NGN 450,000.00`) for emails/gateway.
- Zero/empty → muted `—` (`.is-empty`), never `₦0`.

---

## 2. Component library

### 2.1 App shell — sidebar + top bar

- `.app-shell` (grid), `.sidebar`, `.sidebar-logo`, `.sidebar-nav`,
  `.sidebar-nav a`, `.sidebar-nav a.active`, `.sidebar-foot`, `.topbar`,
  `.topbar-wordmark`, `.user-chip`, `.user-menu`.
- `grid-template-columns: 248px minmax(0,1fr)`.
- `.sidebar-nav a`: 40px row, icon + label, `--text-3`; hover → `--text-1` +
  `--gold-soft`; `.active` → gold text + 2px gold left bar + `--gold-soft`.
- `.sidebar-foot` pins Logout (`margin-top:auto`).
- `.user-chip`: 28px initials circle + name/role + chevron; toggles `.user-menu`.
- **Nav set (final):** Dashboard, Bookings, Availability, Settings, Staff.
  Reports and Notifications are OMITTED (backends deferred; no dead links).
- A11y: `<nav aria-label="Primary">`; active `aria-current="page"`; chip is a
  real `<button aria-expanded>`; menu closes on Escape/outside click.
- Responsive: ≤980px → overlay drawer over `--scrim` via hamburger; ≤600px
  wordmark hides.

### 2.2 Top bar

`.topbar`, `.topbar-wordmark` — `DRADE CONSULTING · BOOKING ADMIN` in
`--font-display`, `--tracking-eyebrow`, `--fs-xs`, `--gold`, centred. Right =
`.user-chip`. No page actions.

### 2.3 KPI / stat card

`.kpis` (`repeat(4,minmax(0,1fr))`), `.kpi`, `.kpi-icon`, `.kpi-value`,
`.kpi-label`, `.delta`, `.delta.up/.down/.flat`. `.delta`: arrow + integer % +
period label. `.up`→`--ok`, `.down`→`--danger`, `.flat`→`--text-4`. If previous
period = 0 render `.flat` "New" or omit — never divide by zero. ≤900px 2 cols;
≤600px 1 col.

### 2.4 Tabs with counts

`.tabs`/`.tab`/`.tab.active` + `.tab-count`. `.tab-count`: `--fs-xs`,
`--surface-inset` bg, `--text-4`, `4px 8px`, `--radius-sm`. Tabs: All, Pending
(`new`+`reviewing`), Confirmed, Paid, Cancelled, Refunded, Declined.

### 2.5 Filter bar

`.filters` + `data-filter-form` / `data-filter-auto` hooks. Search grows,
selects fixed, from/to date pair, **Search** + **Reset**. Server-side GET; no JS
required.

### 2.6 Data table

`.table-wrap`, `.data-table`, `.cell-ref`, `.cell-amount`, `.cell-actions`,
`.table-foot`. Columns: Ref #, Customer, Space, Date & Time, Guests, Amount,
Status, Actions. `thead` `--surface-inset`/`--fs-xs`/uppercase/`--text-4`; row
hover `--surface-3`; `.cell-amount` `--font-display` + `drade_money_display()`;
row → `booking.php?id=`. Below `--bp-md` → `.records` cards or h-scroll.
Pagination: prev/next + `Showing X–Y of Z`. A11y: real `<table>`,
`<th scope="col">`; empty → `.empty`.

### 2.7 Status pill / badge

See §1.5. Generic `.badge` for non-status labels.

### 2.8 Detail panel cards

`.panel-card`, `.panel-card-title`, `.card-kicker`, `.info-grid`, `.is-empty`.
Reuses `.booking-group` / `.booking-group-title` / `.booking-info`. 2 cols → 1
col ≤600px.

### 2.9 Activity timeline

`.timeline`, `.timeline-item`, `.timeline-dot`, `.timeline-when`,
`.timeline-what`, `.timeline-who`. 2px rail, dots (gold newest, `--text-4`
past), newest first. Backed by `booking_activity`. Empty: "No activity yet."

### 2.10 Quick-action list

`.quick-actions`, `.qa-item`, `.qa-primary`, `.qa-danger`, `.qa-kicker`. Seeded
by `.booking-actions`. Primary gold first, then outline, then destructive zone.

### 2.11 Calendar + slot grid

`.calendar`, `.calendar-head`, `.calendar-grid`, `.cal-cell`, `.cal-day`,
`.cal-dot`, `.cal-nav`; `.slot-grid`, `.slot(.available/.limited/.blocked)`;
`.legend`, `.legend-item`, `.legend-swatch`. 7-col month grid, prev/next, ≤3
status dots/day. Legend: Available (`--ok`), Limited (`--warn`), Blocked
(`--danger`). Edit panel = server-side POST form. A11y: status never by colour
alone.

### 2.12 Tabbed settings

`.settings-tabs` (reuse `.tabs`), `.settings-panel`, `.settings-split`,
`.space-list`, `.space-item`, `.space-editor`. Tabs: Spaces | Rates | Booking
Rules | Payments | Notifications | Staff Access. `?tab=` links (no-JS).

### 2.13 Form controls

Retain existing input/select/textarea rules. Add `.field-error`, `.help`,
`.checkbox-row`, `.radio-row`. Labels above inputs.

### 2.14 Notices / toasts

`.notice.success/.error` for PRG flash. Add `.toast-stack` + `.toast`
(`.success/.error/.info`): fixed bottom-right, `--shadow-panel`, JS auto-dismiss.

### 2.15 Empty states

Retain `.empty` with a specific hint on every list/table/timeline/calendar.

### 2.16 Notifications bell

`.bell` + `.bell-dot` (`--danger` unread) in topbar; dropdown of `notifications`
rows + "Mark all read".

---

## 3. Layout rules

| Rule | Value |
| --- | --- |
| Sidebar width | `248px` (overlay ≤980px) |
| Top bar height | `64px` |
| Content max-width | `1180px` |
| Content padding | `max(30px, calc((100vw - 1180px)/2))` |
| Card grid gap | `18px` |
| Booking workspace | `minmax(0,1fr) 350px` |

| Token | Width | Behaviour |
| --- | --- | --- |
| `--bp-xl` | `1180px` | Content caps; sidebar visible |
| `--bp-lg` | `980px` | Sidebar → drawer; booking layout → 1 col |
| `--bp-md` | `900px` | KPIs → 2 col; info grids → 1 col |
| `--bp-sm` | `600px` | KPIs → 1 col; hide wordmark |

Existing queries at 1100/980/900/750/520px preserved or retargeted; never delete
behaviour.

---

## 4. Extending the language (future pages)

1. Start from tokens; add a token here before using a new shade.
2. Compose, don't restyle. Reuse `.panel-card`, `.info-grid`, `.empty`,
   `.notice`.
3. One action per view is gold (the suggested next step).
4. Every list has empty + error states.
5. Every booking state change writes a `booking_activity` row.
6. Trends only from real data; omit when baseline is 0.
7. Icons only via `drade_icon()`.
8. A11y baseline per component.
9. No new dependencies; JS in `assets/admin.js` (IIFE + `data-*` hooks).
10. Bump the `?v=` cache-buster in partials (`admin.css?v=3`→`v=4`).

---

## 5. Migration note (v3 → v2 CSS)

Additive first: existing class names keep working. Add tokens/components,
migrate pages one at a time. Final `admin.css` v2 is the only stylesheet.
