# `iikiti-ecommerce-shipping-carriers` — Live Shipping Carriers

Foundation plugin providing the `ShippingCarrierAdapterInterface` SPI, OAuth2 token caching, private local shipping label storage (`var/storage/ecommerce-labels/`), signed webhook ingestion with PostgreSQL deduplication, and `ecommerce_shipment` workflow sync.

## Carrier Adapter Plugins

Each carrier ships as its own opt-in plugin:

- `iikiti-ecommerce-shipping-easypost` (`easypost`)
- `iikiti-ecommerce-shipping-shippo` (`shippo`)
- `iikiti-ecommerce-shipping-ups` (`ups`)
- `iikiti-ecommerce-shipping-fedex` (`fedex`)
- `iikiti-ecommerce-shipping-usps` (`usps`)
- `iikiti-ecommerce-shipping-canadapost` (`canadapost` — XXE-safe XML parsing)
- `iikiti-ecommerce-shipping-dhl` (`dhl`)

## Enable & Configure

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-easypost --site=<site-id>
```

Configure origin addresses, default parcels, markup, label retention days, and fallback policy (`graceful_fallback` default) via `/api/admin/ecommerce/shipping-carriers/{carrierCode}/config`. Store credentials and webhook signing secrets via `SecretsApi` endpoints.

### Webhook URL

`POST /api/ecommerce/webhooks/shipping/{carrierCode}` (rate-limited, site-scoped, signature-verified, idempotent deduplication).

### Label Storage

Labels (PDF/ZPL/PNG, ≤10 MB, magic-byte & SHA-256 verified) are persisted in private local storage and streamed only via `GET /api/admin/ecommerce/shipping-carriers/labels/{labelId}/download`. Remote carrier label URLs are fetched only after `UriHelper`, explicit adapter host allowlist, and public-IP DNS checks pass.

## Visual Pipelines

- Triggers: `ecommerce.shipping.label_purchased`, `ecommerce.shipping.label_voided`, `ecommerce.shipping.tracking_updated`, `ecommerce.shipping.delivered`, `ecommerce.shipping.exception`
- Actions: `ecommerce.shipping.refresh_tracking`
