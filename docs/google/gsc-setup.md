# Google Search Console — Setup

Property: `dradeconsulting.com.ng`. Owner must have access to the domain's DNS (cPanel)
or the ability to upload a file to the webroot. Replace `<DNS_TOKEN>` with the value
Google issues.

## 1. Add the property (Domain preferred)

Use a **Domain property** (`sc-domain:dradeconsulting.com.ng`) — it covers
`http`, `https`, `www` and all subdomains in one, which is the most durable choice.

1. Search Console → Add property → **Domain**.
2. Enter `dradeconsulting.com.ng` (no scheme, no `www`).
3. Google issues a **TXT verification token** to add to DNS.

## 2. DNS TXT verification

Add one TXT record at the domain root via cPanel → Zone Editor:

| Field | Value |
| --- | --- |
| Type | TXT |
| Name/Host | `@` (the root domain) |
| Value | `google-site-verification=<DNS_TOKEN>` |
| TTL | 3600 (or default) |

- [ ] Save the record, wait for propagation (minutes to ~1 hour).
- [ ] Return to Search Console and click **Verify**.
- [ ] If verification fails, confirm there is only one TXT record per host and no
      conflicting `@` TXT value.

## 3. HTML-tag alternative (fallback)

If DNS is not available, verify with an HTML meta tag placed in the homepage `<head>`
(index.html), immediately after the `<meta name="description">`:

```html
<meta name="google-site-verification" content="<DNS_TOKEN>" />
```

- [ ] Add the tag, deploy, confirm the live page returns it (view-source or Rich Results
      Test).
- [ ] Click **Verify** in Search Console.
- [ ] Keep the tag in place after verification (Google re-checks it).

> Note: an HTML-tag verification only covers the URL-prefix property it was created for,
> not all subdomains — prefer the Domain property + DNS TXT.

## 4. Submit the sitemap

Sitemap location: `https://dradeconsulting.com.ng/sitemap.xml`

- [ ] Confirm `sitemap.xml` is live and lists at least `/` and `/reserve.php`.
- [ ] Search Console → Sitemaps → submit `sitemap.xml`.
- [ ] Confirm `robots.txt` references the sitemap and does **not** block `/reserve.php`.
- [ ] Re-submit after any page-set change.

## 5. URL inspection

Run **URL Inspection** and request indexing for both key pages:

- [ ] `https://dradeconsulting.com.ng/` — confirm it is indexed, canonical resolves to
      the https non-www URL, and no mobile-usability errors.
- [ ] `https://dradeconsulting.com.ng/reserve.php` — confirm it is crawlable (not blocked
      by robots or `noindex`), canonical is self-referencing.
- [ ] Ensure `/booking-thank-you.php`, `/pay*`, `/admin/` and `/api/` are excluded from
      indexing but not accidentally blocking `/reserve.php`.

## 6. Ongoing

- [ ] Check the **Pages** report weekly for the first month for indexing errors.
- [ ] Watch **Queries** to validate the Abuja keywords in
      [README.md](README.md#keyword-research-summary--abuja).
- [ ] Link the GA4 property in Admin → Property settings once
      [ga4-events.md](ga4-events.md) is done.
