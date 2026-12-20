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

## Cross-Entity Dependency & Impact Graph

Registers `PromotionReferenceContributor` and `PromotionEntityDescriptorResolver` (`price_list_entry`, `promotion`) to track product/variant pricing and promotion targeting dependencies (resolving `PriceListEntry` `site_id` from its parent `PriceList`). See `docs/dependency-impact-graph.md`.
