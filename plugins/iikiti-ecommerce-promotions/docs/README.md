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

## Account Types (B2C & B2B)

`ecommerce_account_types` and `ecommerce_account_type_assignments` provide general-purpose customer account tiers (e.g., B2C Premium Memberships, VIP tiers, wholesale/distributor tiers) that work standalone with or without `iikiti-ecommerce-b2b`.

- **Segments:** `b2c`, `b2b`, `any` (B2B companies only accept `b2b` or `any`).
- **Resolution Precedence:** Active `B2bCompany` AccountType > active direct `AccountTypeAssignment` (`expires_at IS NULL OR expires_at > now`) > highest-priority enabled `UserGroup`-linked `AccountType` (excluding `source_key LIKE 'account_type:%'` so expired direct assignments cannot resurrect via fallback; tie-break by lowest `id`).
- **Pricing Precedence:** `CartLinePriceResolver` > `PriceList` (fail-closed `AND` on `user_group_id` and `account_type_id`) > `AccountType.default_discount_bps` (`fallback_only`, `best_price`, `stack_on_price_list`) > `PricingEngine` coupons (respecting `allow_coupons` and `allow_stack_with_price_lists`).
- **Cleanup:** `CleanupExpiredAccountTypeAssignmentsTask` runs daily to revoke `account_type:<id>` `UserGroup` memberships for expired assignments.
