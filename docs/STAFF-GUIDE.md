# Drade Consulting — Bookings Team Guide

A short, plain-English guide for the staff who manage booking requests. No
technical knowledge needed.

---

## Logging in

1. Go to **`https://dradeconsulting.com.ng/admin/`**.
2. Enter your **email** and **password**, then click **Sign in**.
3. You'll land on the **Bookings** dashboard.

If you're idle for 30 minutes you'll be logged out automatically (and after 8
hours no matter what). Just sign in again.

---

## Seeing new booking requests

Your **Bookings** dashboard lists every request, newest first.

- The four numbers at the top show **Total**, **Awaiting review**, **Confirmed**
  and **Paid**.
- The tabs across the middle filter by status: **All, New, Reviewing, Confirmed,
  Paid, Declined, Cancelled, Refunded**.
- You can also **search** by reference, name or email, filter by **space**, and
  set a **From/To** date range.

**New requests** appear in the **New** tab (and count under "Awaiting review").

---

## Opening a request

Click any request to open it. You'll see the customer's name, email, phone, the
space, date, start/end time, number of guests, purpose, any notes they left, and
the current **status**.

> A "heads up" note appears if another confirmed/paid booking already overlaps
> the same space and time.

---

## Confirming or declining

Use the **Confirm** or **Decline** buttons on the request.

- **Confirm** sets the status to **confirmed** (the space is now held).
- **Decline** sets it to **declined** (the request is rejected).

Please check the date/time is actually free before confirming.

---

## Setting a price

In the **Set price** box, type the amount in **Naira** (e.g. `150000`) and click
**Save price**.

- If the request was **New** or **Reviewing**, saving a price also **confirms**
  it automatically.
- There is no published price list — you decide the amount per booking.

---

## Sending the payment link

Once a booking is **confirmed** and has a price above zero:

1. In the **Generate payment link** box, click **Generate payment link**.
2. A Paystack payment link appears. Click **Copy link** and send it to the
   customer (email or WhatsApp), or **Open payment page** to view it.

The customer pays on Paystack, and the booking flips to **Paid** automatically
once the payment is verified. They also get a confirmation email.

> You cannot generate a link until the booking is **confirmed** and a price is
> set.

---

## Messaging the customer on WhatsApp

If WhatsApp is enabled, a **Message customer (WhatsApp)** button appears on the
request. Clicking it opens WhatsApp with a pre-filled message that includes the
customer's name and their booking reference. Send it from your WhatsApp.

---

## Blocking dates for maintenance

1. Open **Availability** in the admin menu.
2. Fill in the **Block out a slot** form: choose the **space**, the **date**, and
   optionally a **start** and **end** time. Add a **reason** (e.g. "Private
   event").
3. Click **Add block**.

**Leave both times blank to block the whole day.**

To remove a block later, find it in the list and click **Remove block**.

---

## Editing settings (cancellation policy, WhatsApp number)

1. Open **Settings** in the admin menu.
2. You can edit:
   - **Cancellation & refund policy** — shown to customers and used in
     confirmation emails.
   - **WhatsApp click-to-chat enabled** — Enabled / Disabled.
   - **WhatsApp number** — digits only, with country code (e.g.
     `2347055555987`).
   - **Booking sender email** — the "from" address on booking emails.
   - **Staff notification email** — where new booking requests are sent.
3. Click **Save settings**.

> Payment keys and email passwords are **not** on this screen; they are managed
> by the technical team and stored securely on the server.

---

## What each booking status means

| Status | Meaning |
| --- | --- |
| **New** | A request just came in. Nobody has reviewed it yet. |
| **Reviewing** | Someone is looking into availability/details. |
| **Confirmed** | Availability is confirmed — the space is held. A price can be set and a payment link sent. |
| **Declined** | The request was rejected (e.g. the slot isn't available). |
| **Paid** | Payment was received and verified. The booking is locked in. |
| **Cancelled** | The booking was cancelled after being made. |
| **Refunded** | The booking was marked refunded. |

---

## "I paid but it still says awaiting"

Sometimes a customer pays but the status hasn't updated yet. Here's what to do:

1. **Wait a minute and refresh.** Payment confirmation usually arrives within
   seconds (via the payment return page and/or Paystack's webhook). Statuses can
   also lag if the customer closes the browser before returning to the site.
2. **Check the booking in admin.** Open the request and look at **Payment
   verified** and **Gateway ref**. If the payment is confirmed there, the
   booking should show **Paid**.
3. **If it's still not showing Paid but the customer says they paid**, ask them
   for:
   - their **booking reference** (format `DRD-yyMM-XXXX`), and
   - the **Paystack receipt / transaction reference**.
4. **Check Paystack** (Transactions) to confirm the payment succeeded and the
   amount matches.
5. **If Paystack shows a successful payment but the booking is not Paid**, tell
   the technical team — do **not** mark it Paid manually, as the system verifies
   payments automatically. The most likely causes are a webhook/callback
   configuration issue that the technical team needs to fix.

> Never confirm a payment you can't see in Paystack. If in doubt, ask the
> technical team.
