# `iikiti-ecommerce-bundles` — Product Bundles, Kitting & Cart Cross-Sells / Upsells

Opt-in, site-scoped first-party plugin supporting fixed virtual kits (`Product::KIND_BUNDLE`), configurable mix-and-match bundles linked to `iikiti-ecommerce-inventory` component ledgers, and rule-based cart, checkout, and post-purchase cross-sell/upsell storefront blocks.

## Installation & Activation

1. Enable dependencies for the site: `iikiti-ecommerce-core`, `iikiti-ecommerce-catalog`, `iikiti-ecommerce-inventory`, `iikiti-ecommerce-checkout`.
2. Enable `iikiti-ecommerce-bundles` via Admin UI or CLI:
   ```bash
   php bin/console iikiti:plugin:enable iikiti-ecommerce-bundles --site=<site-id>
   ```
3. Run database migrations and rebuild frontend bundles (`bun run build`).
4. Configure bundles and merchandising rules under **Admin → Bundles & Upsells** (`#/ecommerce/bundles`).

## Bundle Types & Pricing Split

- **Fixed Virtual Kits (`fixed_kit`):** Parent `Product::KIND_BUNDLE` SKU mapped to fixed component variant quantities. Virtual available quantity is `min(floor(available_i / required_i))` across tracked non-backorder components.
- **Configurable Mix-and-Match (`mix_and_match`):** Slot groups (`ecommerce_bundle_slots`) with `min_select`/`max_select` rules and candidate component variants (`ecommerce_bundle_components`). Nested bundle components are rejected to keep a strict 1-level DAG.
- **Pricing separation:**
  - `BundlePriceResolver` (`PriceResolverInterface`, priority `110`) handles **fixed-kit / static base prices only** (`fixed_price`, `component_sum_percent_off`, `component_sum_fixed_off`).
  - `BundleCartDiscountEvaluator` (`CartDiscountEvaluatorInterface`) handles **cart-specific mix-and-match discounts** (from `ecommerce_cart_bundle_selections`) and accepted `UpsellOfferToken` discounts so fixed-kit discounts are never double-applied.

## Deadlock-Free Atomic Component Inventory

- `BundleOrderPlacementHook` runs inside `StorefrontCheckoutController::placeOrder()`'s enclosing transaction via `OrderPlacementHookInterface`.
- `BundleInventoryService::reserveComponentsInTransaction()` aggregates total required quantities per `component_variant_id`, **sorts `component_variant_id` strictly ascending**, and calls `InventoryReservationService::reserveInCurrentTransaction()` (no nested `wrapInTransaction()` or premature `flush()`).
- Component shortage throws `\DomainException`, rolling back the entire order atomically.
- `StockAvailabilityChangedEvent` transitions are dispatched **post-commit**.
- `PaymentStateChangedEvent` (`captured`) commits reservations; `OrderModifiedEvent` (`self_cancel`) and `PaymentStateChangedEvent` (`refunded`/`voided`) restock idempotently via `OrderBundleSnapshot::inventoryState`.

## Cross-Sells, Upsells & Storefront Blocks

- **Merchandising Rules (`ecommerce_merchandising_rules`):** Support `cart`, `checkout`, and `post_purchase` placements with `triggerProductIds`, `triggerVariantIds`, `triggerTermIds`, `minSubtotalMinor`, `maxSubtotalMinor`, `customerGroupIds`, and `excludeInCart`. Short-lived (15 min) HMAC-SHA256 `UpsellOfferToken`s prevent discount forgery.
- **Post-purchase fulfillment:** Standard confirmation flow — accepting a post-purchase offer either appends to an eligible uncaptured/modifiable order or creates a pre-filled discounted express add-on cart requiring normal checkout confirmation (no unprompted off-session charges).
- **Blocks (`BundleBlockTypeProvider`):**
  - `ecommerce_bundle_builder`
  - `ecommerce_cart_cross_sells`
  - `ecommerce_checkout_upsells`
  - `ecommerce_post_purchase_upsell`

## API Endpoints

- **Storefront (`/api/ecommerce/v1/bundles`, `/api/ecommerce/v1/upsells`):**
  - `GET /api/ecommerce/v1/bundles/{id}`
  - `POST /api/ecommerce/v1/bundles/{id}/add-to-cart` (`ecommerce_bundle_cart_write`)
  - `GET /api/ecommerce/v1/upsells/recommendations?placement=cart|checkout|post_purchase&orderNumber=...`
  - `POST /api/ecommerce/v1/upsells/accept` (`ecommerce_upsell_accept`)
  - `POST /api/ecommerce/v1/upsells/post-purchase/accept` (`ecommerce_upsell_accept`)
- **Admin (`/api/admin/ecommerce/bundles`, `/api/admin/ecommerce/merchandising-rules`):**
  - Full CRUD + virtual stock preview / rule dry-run preview (`ECOMMERCE_MANAGE`).

## Visual Pipelines, Webhooks & Audit

- **Audit actions:** `ecom_bundle_saved`, `ecom_bundle_deleted`, `ecom_bundle_deducted`, `ecom_bundle_restocked`, `ecom_upsell_rule_saved`, `ecom_upsell_accepted`.
- **Webhooks & Pipelines:** `ecommerce.bundle.order_kitted`, `ecommerce.upsell.accepted`; context links for `ecommerce_bundle` and `ecommerce_merchandising_rule`.

## Cross-Entity Dependency & Impact Graph

Registers `BundleReferenceContributor` and `BundleEntityDescriptorResolver` (`product_bundle`, `merchandising_rule`) to track `ProductBundle.product_id`, `BundleComponent.component_variant_id`, and `MerchandisingRule.target_variant_ids_json` dependencies targeting `product`. See `docs/dependency-impact-graph.md`.
