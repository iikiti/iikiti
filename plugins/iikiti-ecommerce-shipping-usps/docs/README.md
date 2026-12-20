# `iikiti-ecommerce-shipping-usps` — USPS v3 Carrier Adapter

Official USPS v3 REST OAuth2 adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-usps --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_usps`): `client_id`, `client_secret` (cached OAuth2 token via `CarrierOAuthTokenProvider`).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_usps`): verifies `X-USPS-Signature` HMAC-SHA256.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/usps`.

## Endpoints & Label Formats

- Sandbox: `https://apis-tem.usps.com`
- Production: `https://apis.usps.com`
- Inline base64 label formats: `pdf`, `zpl`.
