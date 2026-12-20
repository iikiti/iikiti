# `iikiti-ecommerce-shipping-shippo` — Shippo Carrier Adapter

Official Shippo adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-shippo --site=<site-id>
```

## Credentials & Webhooks (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_shippo`): `api_token` (`Authorization: ShippoToken <key>`).
- Webhook secret (`iikiti_ecommerce_carrier_webhook_secret_shippo`): verifies `X-Shippo-Signature` HMAC-SHA256 or `?token=` secret.
- Webhook endpoint: `POST /api/ecommerce/webhooks/shipping/shippo`.

## Endpoints & Label Security

- API Base: `https://api.goshippo.com` (`/shipments`, `/transactions`, `/refunds`, `/tracks/{carrier}/{number}`).
- Supported label formats: `pdf`, `zpl`, `png`.
- Allowlisted remote label host: `deliver.goshippo.com`.
