# `iikiti-connector-quickbooks` — iikiti QuickBooks Online Connector

Bi-directional QuickBooks Online accounting connector (official Intuit QBO v3 PHP SDK) for e-commerce order, invoice, payment, and credit memo sync.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-connector-quickbooks --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-checkout`

## Capabilities

- `services`

## Privacy & External Endpoints

**External domains:**
- `appcenter.intuit.com`
- `oauth.platform.intuit.com`
- `quickbooks.api.intuit.com`
- `sandbox-quickbooks.api.intuit.com`


## Related Documentation

- [Connectors Guide](../../../docs/connectors.md)
