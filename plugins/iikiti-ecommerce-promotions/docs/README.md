# `iikiti-ecommerce-promotions` — iikiti E-Commerce Promotions

Pluggable promotion rule/action engine, coupons with atomic concurrency-safe redemption, UserGroup & quantity-tiered price lists, and free-shipping thresholds.

## Installation & Activation

- **Scope:** `site`
- **Activation Mode:** `opt_in`

```bash
php bin/console iikiti:plugin:enable iikiti-ecommerce-promotions --site=<site-id>
```

## Dependencies

- `iikiti-ecommerce-core`
- `iikiti-ecommerce-catalog`

## Capabilities

- `services`
- `routes`
- `doctrine_mappings`

## Related Documentation

- [E-Commerce Suite Guide](../../iikiti-ecommerce-core/docs/README.md)
