# `iikiti-ecommerce-shipping-canadapost` — Canada Post Carrier Adapter

Official Canada Post REST/XML adapter plugin for [`iikiti-ecommerce-shipping-carriers`](../../iikiti-ecommerce-shipping-carriers/docs/README.md).

## Enable

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-carriers --site=<site-id>
php bin/console iikiti:plugin:enable iikiti-ecommerce-shipping-canadapost --site=<site-id>
```

## Credentials (`SecretsApi`)

- Credentials (`iikiti_ecommerce_carrier_credentials_canadapost`): `username`, `password` (Basic auth).

## Endpoints & Security

- Sandbox: `https://ct.soa-gw.canadapost.ca`
- Production: `https://soa-gw.canadapost.ca`
- Supported label formats: `pdf`, `zpl`.
- Allowlisted remote label hosts: `soa-gw.canadapost.ca`, `ct.soa-gw.canadapost.ca`.
- **XXE Protection**: XML responses are parsed via `parseXmlSafely()`, rejecting `<!DOCTYPE`/`<!ENTITY` declarations and parsing with `LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING`.
