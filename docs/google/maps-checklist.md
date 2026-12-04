# Google Maps — Pin & Embed Checklist

Goal: the Google Maps pin for Drade Consulting must match the site's structured data, the
embedded map must resolve to the same place, and directions must work from any device.

## 1. Pin vs. site structured data

The homepage JSON-LD (index.html) currently contains an `address` block but **no `geo`
coordinates**:

```
"address": {
  "@type": "PostalAddress",
  "streetAddress": "Plot 901 Olu Awotesu St, Utako",
  "addressLocality": "Abuja",
  "postalCode": "900108",
  "addressRegion": "Federal Capital Territory",
  "addressCountry": "NG"
}
```

**Dependency:** Segment 5 (E1) must add a `geo` object
(`{"@type":"GeoCoordinates","latitude":...,"longitude":...}`) and an
`openingHoursSpecification` to the `ProfessionalService` block. Until that code change
ships, the pin cannot be reconciled against the site — flag it, do not guess coordinates.

- [ ] Drop a pin on the exact building in Google Maps; read the latitude/longitude.
- [ ] Cross-check the pin address equals `Plot 901 Olu Awotesu St, (N3), Utako, Abuja 900108, FCT`.
- [ ] Capture coordinates, then hand them to E1 to insert in the JSON-LD `geo` object.
- [ ] After deploy, run the Rich Results Test / Schema Markup Validator on
      `https://dradeconsulting.com.ng/` and confirm `geo` renders.
- [ ] Confirm the same lat/long is set in the GBP profile so the pin and the profile agree.

## 2. Embedded map on the homepage

The homepage already embeds an iframe pointing at a text query, not coordinates:

```
https://maps.google.com/maps?q=Plot%20901%20Olu%20Awotesu%20Street%20Utako%20Abuja%20Nigeria&output=embed
```

- [ ] Load `https://dradeconsulting.com.ng/` and confirm the map renders (not blocked by
      CSP frame-src).
- [ ] Confirm the callout marker lands on the correct building, not a street midpoint.
- [ ] Prefer a coordinate-based embed once coordinates are confirmed
      (`...&q=<LAT>,<LONG>&z=17&output=embed`) for pin accuracy.
- [ ] Ensure the iframe keeps a descriptive `title` and `loading="lazy"`.

## 3. Directions link

The site uses a query-based directions link (no API key required):

```
https://www.google.com/maps/search/?api=1&query=Plot%20901%20Olu%20Awotesu%20Street%20Utako%20Abuja%20Nigeria
```

- [ ] Click "Get directions" on desktop and mobile; confirm Maps opens with the correct
      destination.
- [ ] Test from a mobile browser and from the WhatsApp in-app browser.
- [ ] Verify the same destination link is set as the GBP website/booking profile link.

## 4. Service-area notes

- [ ] Profile is a **storefront/brick-and-mortar** business (customers visit), so a
      physical address is correct — do **not** switch to service-area-only.
- [ ] If service-area settings are enabled, keep Utako/Abuja as origin; do not add broad
      region coverage that dilutes the local signal.
- [ ] Confirm the pin is not placed on a neighbouring plot; Utako addresses are dense.
- [ ] Check Google Maps, Google Search and Google Maps mobile each show the same pin after
      verification.
