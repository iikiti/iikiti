# `iikiti-ecommerce-shipping-easypost` — EasyPost Carrier Adapter

Official EasyPost adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-easypost --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_easypost`): `api_key` (Basic auth).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_easypost`): verifies `X-Hmac-Signature-V2` (`hmac-sha256-hex=...`) with dual-secret rotation support.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/easypost`.

## Endpoints & Label Security

- API Base: `https://api.easypost.com/v2` (`/shipments`, `/shipments/{id}/buy`, `/shipments/{id}/refund`, `/trackers`).
- Supported label formats: `pdf`, `zpl`, `png`.
- Allowlisted remote label host: `easypost-files.s3.us-west-2.amazonaws.com`.
