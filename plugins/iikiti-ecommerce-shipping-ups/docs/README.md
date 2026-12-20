# `iikiti-ecommerce-shipping-ups` — UPS Carrier Adapter

Official UPS REST OAuth2 adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-ups --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_ups`): `client_id`, `client_secret` (cached OAuth2 token via `CarrierOAuthTokenProvider`).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_ups`): verifies `X-Ups-Signature` HMAC-SHA256 or `Authorization: Bearer <secret>`.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/ups`.

## Endpoints & Label Formats

- Sandbox: `https://wwwcie.ups.com`
- Production: `https://onlinetools.ups.com`
- Inline base64 label formats: `pdf`, `zpl`.
