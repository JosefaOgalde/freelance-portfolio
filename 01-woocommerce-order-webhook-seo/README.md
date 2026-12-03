# 01 · WooCommerce Order Webhook & SEO Plugin

A lightweight, standards-compliant WordPress/WooCommerce plugin (PHP 8+) that adds a customizable checkout field, pushes signed order webhooks to any external system (CRM, ERP, Slack automation, Zapier/Make, a custom API), and outputs clean technical-SEO markup.

## Business problem

Small online stores typically need three things that off-the-shelf plugins handle poorly or bloat with settings:

1. Capture one extra piece of checkout information (delivery instructions, or a **tax ID** for invoicing) and see it in the order screen.
2. Notify an external system **reliably and securely** when an order is paid or fulfilled — without exposing customer data to forgeable requests.
3. Make product pages crawler-friendly: valid `Product` structured data, no duplicate schema, canonical URLs and meta descriptions that don't depend on yet another plugin.

## Features

| Feature | Details |
| --- | --- |
| **Checkout field** | "Delivery Notes / Tax ID" textarea (label and required-state configurable), sanitized, length-limited and saved to order meta `_wc_owse_delivery_notes`. Shown in the admin order screen and admin emails. HPOS compatible. |
| **Signed webhooks** | JSON `POST` via `wp_remote_post` when an order moves to `processing` or `completed`. HMAC-SHA256 signature with timestamp, unique delivery ID, idempotent per order and status, order notes and WooCommerce logs for success/failure. |
| **Settings page** | *WooCommerce → Order Webhook & SEO*: endpoint URL (HTTPS enforced in production), signing secret, field label/required toggle, SEO toggle, and a **Send test event** button. |
| **Technical SEO** | Clean JSON-LD `Product` (`Offer` / `AggregateOffer` for variable products, availability, SKU, image, ratings), replaces WooCommerce's core schema to avoid duplicates, canonical for product-category archives (query args stripped), meta description fallbacks. Automatically steps aside when Yoast, Rank Math, AIOSEO or SEOPress is active. |
| **Security** | `ABSPATH` guard, capability checks (`manage_woocommerce`), nonces (Settings API + `check_admin_referer`), `sanitize_*` on input, `esc_*` on output, `JSON_HEX_TAG` on inline JSON, no direct `$_POST` access in the checkout flow. |

## Requirements

WordPress 6.2+, WooCommerce 7+, PHP 8.0+.

## Installation

1. Copy `wc-order-webhook-seo.php` to `wp-content/plugins/wc-order-webhook-seo/` (or zip the folder and upload it via *Plugins → Add New → Upload*).
2. Activate **WC Order Webhook & SEO**.
3. Go to **WooCommerce → Order Webhook & SEO**, enter your endpoint URL and a long random secret (e.g. `openssl rand -hex 32`), and save.
4. Click **Send test event** to confirm your endpoint returns a `2xx`.

> The classic checkout shortcode is supported. For the block-based checkout, register the field with WooCommerce's Additional Checkout Fields API (see "Extending").

## Webhook payload example

`POST https://hooks.example.com/orders`

Headers:

```
Content-Type: application/json; charset=utf-8
X-Webhook-Event: order.processing
X-Webhook-Delivery: 6f1c2d34-8a5e-4b0a-9a53-0c2f3b1d7e11
X-Webhook-Timestamp: 1767277800
X-Webhook-Signature: sha256=3b7c…e91
```

Body:

```json
{
  "event": "order.processing",
  "timestamp": "2026-01-01T14:30:00+00:00",
  "site": { "name": "Demo Shop", "url": "https://shop.example/" },
  "order": {
    "id": 1042,
    "number": "1042",
    "status": "processing",
    "previous_status": "pending",
    "currency": "USD",
    "total": "129.90",
    "payment_method": "stripe",
    "created_at": "2026-01-01T14:29:12+00:00",
    "delivery_notes_tax_id": "Tax ID 76.123.456-7 — ring bell twice",
    "customer": { "first_name": "Ana", "last_name": "Pérez", "email": "ana@demo.example", "country": "CL" },
    "items": [
      { "product_id": 88, "sku": "TEA-ANDES-250", "name": "Andes Highland Tea 250 g", "quantity": 2, "total": "29.90" }
    ]
  }
}
```

### Verifying the signature

The signature is `HMAC_SHA256("{timestamp}.{raw_body}", secret)`. Always verify against the **raw** request body and reject stale timestamps (e.g. older than 5 minutes) to prevent replays.

```php
$raw       = file_get_contents( 'php://input' );
$timestamp = $_SERVER['HTTP_X_WEBHOOK_TIMESTAMP'] ?? '';
$expected  = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $raw, $secret );
if ( ! hash_equals( $expected, $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] ?? '' ) || abs( time() - (int) $timestamp ) > 300 ) {
    http_response_code( 401 );
    exit;
}
```

```python
import hmac, hashlib, time
def is_valid(raw: bytes, timestamp: str, signature: str, secret: str) -> bool:
    expected = "sha256=" + hmac.new(secret.encode(), timestamp.encode() + b"." + raw, hashlib.sha256).hexdigest()
    return hmac.compare_digest(expected, signature) and abs(time.time() - int(timestamp)) < 300
```

## Hooks used

| Hook | Type | Purpose |
| --- | --- | --- |
| `woocommerce_checkout_fields` | filter | Add the Delivery Notes / Tax ID field |
| `woocommerce_checkout_create_order` | action | Save the sanitized value to order meta |
| `woocommerce_admin_order_data_after_billing_address` | action | Display the value in the admin order screen |
| `woocommerce_email_order_meta_fields` | filter | Include the value in admin emails |
| `woocommerce_order_status_changed` | action | Trigger the webhook on `processing` / `completed` |
| `before_woocommerce_init` | action | Declare HPOS compatibility |
| `admin_menu`, `admin_init`, `admin_post_wc_owse_test_webhook` | actions | Settings page and test delivery |
| `wp`, `wp_head` | actions | Replace core Product schema; print canonical, meta description and JSON-LD |

### Extension points (for developers)

| Hook | Use |
| --- | --- |
| `wc_owse_webhook_args` | Filter `wp_remote_post` arguments (timeout, extra headers) |
| `wc_owse_product_schema` | Add `brand`, `gtin`, `review` etc. to the Product JSON-LD |
| `wc_owse_replace_core_product_schema` | Return `false` to keep WooCommerce's own schema |
| `wc_owse_seo_plugin_active` | Return `true` to disable canonical/meta output for a custom SEO setup |

## Testing

- **Syntax:** `php -l wc-order-webhook-seo.php`
- **Webhook:** point the URL to a request inspector (e.g. a local `php -S` script or webhook.site), click **Send test event**, then move a test order to *Processing*. The order notes and *WooCommerce → Status → Logs* (`wc-order-webhook-seo`) record each delivery.
- **SEO:** open a product page, view source for the single `application/ld+json` block, and validate with Google's Rich Results Test.

All brands, emails and domains in this demo are fictional.
