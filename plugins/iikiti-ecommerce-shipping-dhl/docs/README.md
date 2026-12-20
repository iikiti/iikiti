# `iikiti-ecommerce-shipping-dhl` — DHL Express Carrier Adapter

Official DHL Express MyDHL API adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-dhl --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_dhl`): `api_key`, `api_secret` (Basic auth).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_dhl`): verifies `X-DHL-Signature` HMAC-SHA256.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/dhl`.

## Endpoints & Label Formats

- Sandbox: `https://express.api.dhl.com/mydhlapi/test`
- Production: `https://express.api.dhl.com/mydhlapi`
- Inline base64 label formats: `pdf`, `zpl`.
