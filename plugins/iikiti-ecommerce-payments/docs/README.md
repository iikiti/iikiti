# `iikiti-ecommerce-payments` — iikiti E-Commerce Payments

Payment gateway abstraction (authorize, capture, void, refund), idempotency keys, signed webhook verification with replay protection, ecommerce_payment Symfony Workflow, and manual/offline reference driver.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-payments --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
