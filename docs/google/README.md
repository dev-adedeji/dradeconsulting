# Google Optimization + SEO — Drade Consulting

This folder holds the off-site Google and SEO artifacts for **Drade Consulting**
(accounting, tax and audit firm; training hall, shared workspace and outdoor event
space) at Plot 901 Olu Awotesu St, (N3), Utako, Abuja 900108, FCT, Nigeria —
<https://dradeconsulting.com.ng>. Read in order: [gbp-profile-spec.md](gbp-profile-spec.md)
creates and optimizes the Google Business Profile, [maps-checklist.md](maps-checklist.md)
aligns the Maps pin with the site's structured data, [gsc-setup.md](gsc-setup.md) verifies
the property in Search Console, [ga4-events.md](ga4-events.md) sets up Analytics 4 and
conversion events, and [review-request-template.md](review-request-template.md) drives
review collection. Together these cover the Segment 3 (Google setup) and Segment 5 (SEO)
deliverables from [../PLAN.md](../PLAN.md). Placeholders (`<PLACE_ID>`, `G-XXXXXXXXXX`) must
be replaced with real values by the owner.

## Keyword research summary — Abuja

Seed keywords and the page each should target. Intent: **N** = navigational,
**I** = informational, **C** = commercial, **T** = transactional.

| Seed keyword | Intent | Target page |
| --- | --- | --- |
| audit firm Abuja | C | `index.html` (Audit & Assurance) |
| accountant Abuja | C | `index.html` (Accounting & Tax) |
| tax consultant Abuja | C | `index.html` (Tax planning & preparation) |
| training room Abuja | T | `/reserve.php` (Training & Conference Hall) |
| conference hall Abuja | T | `/reserve.php` (Training & Conference Hall) |
| coworking space Abuja | T | `/reserve.php` (Library & Shared Workspace) |
| shared workspace Abuja | T | `/reserve.php` (Library & Shared Workspace) |
| event space Abuja | T | `/reserve.php` (Outdoor Event & Garden Space) |

**Notes for the SEO owner.** Professional-service terms (audit, accountant, tax) map to
the homepage service sections and should be reinforced in title tags, H1/H2 copy and the
GBP service list. Space-rental terms are transactional and should point at `/reserve.php`,
whose title/description/canonical and `Service` JSON-LD are specified in Segment 5. This
is a planning-level seed list, not a volume-ranked study; expand with a keyword tool once
GBP and Search Console data arrive.

## Status of referenced assets

- `sitemap.xml`, `robots.txt`, `reserve.php`, GA4 snippets and extended JSON-LD
  (`geo`, `openingHours`, `hasOfferCatalog`) are **planned deliverables in Segment 5** and
  were not present in the repo when this folder was written.
- The existing homepage JSON-LD (index.html) is a minimal `ProfessionalService` block
  with address, telephone, email and `sameAs` — no `geo` or hours yet. The Maps checklist
  flags this dependency.
