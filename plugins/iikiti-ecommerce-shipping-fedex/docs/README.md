# `iikiti-ecommerce-shipping-fedex` — FedEx Carrier Adapter

Official FedEx REST OAuth2 adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-fedex --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_fedex`): `client_id`, `client_secret`, `account_number` (cached OAuth2 token via `CarrierOAuthTokenProvider`).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_fedex`): verifies `x-fedex-signature` HMAC-SHA256.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/fedex`.

## Endpoints & Label Formats

- Sandbox: `https://apis-sandbox.fedex.com`
- Production: `https://apis.fedex.com`
- Inline base64 label formats: `pdf`, `zpl`.
