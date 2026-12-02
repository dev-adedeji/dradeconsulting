# Google Analytics 4 — Setup & Events

GA4 property for `dradeconsulting.com.ng`. Measurement ID is **TBD** — use the
placeholder `G-XXXXXXXXXX` in config until the owner supplies the real ID. GA4 confirms
the enquiry-first booking flow (`/reserve.php` → request → payment link → paid).

## 1. Create the property

1. analytics.google.com → Admin → **Create property**.
2. Property name: `Drade Consulting`; time zone: **Africa/Lagos (GMT+1)**; currency:
   **NGN**.
3. Create a **Web** data stream for `https://dradeconsulting.com.ng`.
4. Copy the **Measurement ID** (`G-XXXXXXXXXX`) — this goes into config, not the repo.

## 2. Measurement ID placement

The ID is a config value per [../PLAN.md](../PLAN.md). The site is native PHP/HTML with no
build step, so the gtag snippet is inserted in the shared `<head>`:

```html
<!-- Google tag (gtag.js) -->
<script async src="https://www.googletagmanager.com/gtag/js?id=G-XXXXXXXXXX"></script>
<script>
  window.dataLayer = window.dataLayer || [];
  function gtag(){dataLayer.push(arguments);}
  gtag('js', new Date());
  gtag('config', 'G-XXXXXXXXXX');
</script>
```

- [ ] Inject on `index.html` and `reserve.php` (public pages) only.
- [ ] Do **not** add the tag to `admin/`, `pay*.php`, `api/` or `booking-thank-you.php`
      beyond the purchase event below (no PII, no admin traffic).
- [ ] After deploy, confirm with **Realtime** and **Tag Assistant**.
- [ ] Update the CSP in `.htaccess` `connect-src`/`script-src` to allow
      `https://www.googletagmanager.com` and `https://www.google-analytics.com`.

## 3. Conversion events

Mark events 1 and 2 as **conversions** in GA4 Admin → Events. Bookings are captured as a
request first (no charge), so `booking_request_submitted` is the primary conversion and
`payment_completed` is the revenue event.

| Event | Trigger | Key parameters | Conversion |
| --- | --- | --- | --- |
| `booking_request_submitted` | Success on `POST api/create-booking.php` from `/reserve.php` | `space` (`training`\|`workspace`\|`outdoor`), `booking_reference`, `guests` | Yes |
| `payment_completed` | `pay-return.php` / thank-you page after server-side verify | `booking_reference`, `value`, `currency` (`NGN`), `payment_method` (`paystack`) | Yes |
| `whatsapp_click` | Click on any `wa.me` / WhatsApp click-to-chat link | `page_location`, `link_text` | No |
| `contact_submitted` | Success on `POST api/contact.php` | `topic` (e.g. `Accounting & Tax`) | No |

### Snippets

```js
// booking_request_submitted — fire on successful create-booking response
gtag('event', 'booking_request_submitted', {
  space: selectedSpace,           // 'training' | 'workspace' | 'outdoor'
  booking_reference: reference,   // server-returned reference
  guests: guestCount
});

// payment_completed — fire on booking-thank-you.php (noindex page)
gtag('event', 'payment_completed', {
  booking_reference: reference,
  value: amountNgn,               // numeric, NGN
  currency: 'NGN',
  payment_method: 'paystack'
});

// whatsapp_click — delegate on wa.me anchors
gtag('event', 'whatsapp_click', {
  page_location: location.href,
  link_text: 'Chat on WhatsApp'
});

// contact_submitted — fire on successful contact response
gtag('event', 'contact_submitted', { topic: selectedTopic });
```

- [ ] Do **not** send names, emails, phone numbers or card data to GA4.
- [ ] Fire `payment_completed` only after server-side verification, never on redirect
      alone.
- [ ] For server-confirmed conversions you may additionally use the **Measurement
      Protocol** from `pay-return.php`, but only if the GA4 API secret is stored
      server-side (never in the repo).

## 4. Verification

- [ ] DebugView shows `booking_request_submitted` with `space` and `booking_reference`.
- [ ] Realtime shows `payment_completed` after a test payment.
- [ ] `whatsapp_click` and `contact_submitted` appear in DebugView.
- [ ] Both conversions show **Yes** under Admin → Events.
- [ ] Mark `payment_completed` with the `value`/`currency` so revenue reports populate.
