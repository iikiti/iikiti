# `iikiti-connector-xero` — iikiti Xero Connector

Bi-directional Xero accounting connector (official Xero PHP OAuth2 SDK) for e-commerce order, invoice, payment, and credit note sync.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-connector-xero --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-checkout`

## Capabilities

- `services`

## Privacy & External Endpoints

**External domains:**
- `login.xero.com`
- `identity.xero.com`
- `api.xero.com`


## Related Documentation

- [Connectors Guide](../../../docs/connectors.md)
