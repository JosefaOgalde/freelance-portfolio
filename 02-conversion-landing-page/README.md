# 02 · Conversion Landing Page — Andes Studio

A responsive, accessible, SEO-ready landing page for **Andes Studio — Digital Growth & Web Solutions**, a fictional boutique agency created for this portfolio. It shows how I build pages that load fast, rank well and convert: no frameworks, no build step, three files.

## Highlights

| Area | What's implemented |
| --- | --- |
| **Performance** | Zero external frameworks, fonts or images; system font stack, inline SVG favicon, deferred JS, tiny CSS. Designed to hit 95+ on Lighthouse. |
| **Accessibility** | Semantic landmarks, skip link, visible focus states, labelled form controls, `aria-live` error and status messages, ARIA accordion with arrow/Home/End key support, `prefers-reduced-motion` support, AA-level contrast. |
| **SEO** | Unique `<title>` and meta description, canonical URL, robots, Open Graph + Twitter card tags, JSON-LD (`ProfessionalService` + `FAQPage`). |
| **Conversion** | Clear hero CTA, services grid, interactive project/ROI estimator, FAQ, and a validated lead form that carries the estimate into the payload. |
| **Lead capture** | Client-side validation (name, email, optional phone, message length, consent), honeypot spam trap, double-submit protection, `fetch` webhook with timeout and a graceful demo fallback. |

Palette: ink `#0F4C5C`, accent `#0D7A6F`, mint `#3CC8B4`, surfaces `#E6FAF6` / `#CFF5ED`.

## Run it

No install required. Open `index.html` in a browser, or serve the folder:

```bash
cd 02-conversion-landing-page
python3 -m http.server 8080   # then visit http://localhost:8080
```

## Connect a webhook

By default no endpoint is configured, so submitting the form runs in **demo mode** (nothing leaves the browser; the payload is logged to the console). To go live, set the endpoint in `index.html`:

```html
<meta name="lead-webhook-url" content="https://hooks.example.com/leads">
```

The page `POST`s JSON:

```json
{
  "name": "Camila Reyes",
  "email": "camila@northwind-demo.example",
  "phone": "+56 9 5555 0101",
  "company": "Northwind Outfitters (demo)",
  "budget": "5k-10k",
  "timeline": "1-month",
  "message": "We need a WooCommerce store rebuild.",
  "estimate": { "price": 7600, "weeks": 5, "monthlyGain": 7500, "paybackMonths": 1.1 },
  "page_url": "https://andes-studio.example/?utm_source=google&utm_medium=cpc",
  "submitted_at": "2026-01-15T14:30:00.000Z"
}
```

This payload is compatible with the [03 · Python Lead Automation](../03-python-lead-automation) pipeline (UTM values are parsed from `page_url`). Your endpoint must allow CORS for the site origin.

## Test it

`app.js` exports its pure logic for Node, so the estimator, validation and webhook behavior can be checked without a browser:

```bash
node -e "const a=require('./app.js'); console.log(a.estimateProject({type:'store',pages:10,addons:['seo'],visitors:5000,value:300})); console.log(a.validateLead({name:'A',email:'bad'}))"
```

Manual checklist: submit an empty form (errors appear and focus moves to the first invalid field); fill it correctly (demo success message); tab through the page and the FAQ using only the keyboard; resize from 320 px to desktop.

## Files

- `index.html` — semantic markup, meta/OpenGraph/JSON-LD
- `styles.css` — mobile-first styles with CSS custom properties
- `app.js` — estimator, validation, webhook submission
