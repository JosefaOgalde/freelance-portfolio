# Freelance Portfolio — Josefa Ogalde Martínez

**Web Developer & Digital Solutions Specialist** — WordPress & WooCommerce, responsive front-end development, Python & API/webhook automation, technical SEO and QA.

Three complete, documented deliverables that mirror the work small businesses and agencies hire freelancers for. Every project runs locally with no paid services, and uses 100% original demo data and fictional brands.

| # | Deliverable | Stack | Typical client need |
| --- | --- | --- | --- |
| 01 | [**WooCommerce Order Webhook & SEO plugin**](./01-woocommerce-order-webhook-seo) | PHP 8, WordPress/WooCommerce APIs, HMAC-SHA256, JSON-LD | Custom checkout data, secure order notifications to a CRM/ERP, product-page SEO |
| 02 | [**Conversion Landing Page — "Andes Studio"**](./02-conversion-landing-page) | Semantic HTML5, modern CSS, vanilla JS, `fetch` | Fast, accessible, SEO-ready lead-generation page with an interactive estimator |
| 03 | [**Python Lead Automation**](./03-python-lead-automation) | Python 3 (standard library), `unittest` | Cleaning, deduplicating, scoring and reporting on form/webhook leads |

The projects fit together: the landing page captures a lead and posts it to a webhook; the Python pipeline cleans and prioritizes it; the WooCommerce plugin shows the same signed-webhook pattern for order events.

## Quick start

### 01 · WooCommerce plugin

```bash
php -l 01-woocommerce-order-webhook-seo/wc-order-webhook-seo.php        # syntax check
# Install: copy the file into wp-content/plugins/wc-order-webhook-seo/ and activate it,
# then configure WooCommerce → Order Webhook & SEO. Details in the project README.
```

### 02 · Landing page

```bash
cd 02-conversion-landing-page
python3 -m http.server 8080        # open http://localhost:8080
```

Form submissions run in demo mode until a webhook URL is set in `index.html`.

### 03 · Python lead automation

```bash
cd 03-python-lead-automation
python3 lead_pipeline.py sample_leads.json --out-dir output   # run the pipeline
python3 -m unittest -v                                        # run the 12 tests
```

## Repository layout

```
freelance-portfolio/
├── README.md
├── 01-woocommerce-order-webhook-seo/
│   ├── README.md
│   └── wc-order-webhook-seo.php
├── 02-conversion-landing-page/
│   ├── README.md
│   ├── index.html
│   ├── styles.css
│   └── app.js
└── 03-python-lead-automation/
    ├── README.md
    ├── requirements.txt
    ├── lead_pipeline.py
    ├── sample_leads.json
    └── test_lead_pipeline.py
```

## Working together

I deliver clean, documented, maintainable code with a written scope, fixed quotes and post-launch support.

- Email: [josefa.ogalde@gmail.com](mailto:josefa.ogalde@gmail.com)
- LinkedIn: [linkedin.com/in/josefaogalde](https://linkedin.com/in/josefaogalde)
- GitHub: [github.com/JosefaOgalde](https://github.com/JosefaOgalde)

---

*Resumen en español:* tres entregables freelance listos para clientes — plugin de WooCommerce con webhooks firmados y SEO técnico, landing page de conversión accesible y automatización de leads en Python. Cada carpeta incluye su README con instrucciones de uso y pruebas.
