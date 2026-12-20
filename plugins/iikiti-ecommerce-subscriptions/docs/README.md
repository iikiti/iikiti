# `iikiti-ecommerce-subscriptions` — iikiti E-Commerce Subscriptions

Recurring billing & subscriptions with ecommerce_subscription Symfony Workflow, idempotent renewal cycles, smart dunning, exact minor-unit proration, metered usage billing, and UserGroup/DigitalEntitlement access sync.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-subscriptions --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-catalog`
- `iikiti-ecommerce-payments`
- `iikiti-ecommerce-checkout`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
