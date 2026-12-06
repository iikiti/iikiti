# iikiti E-Commerce Plugin Suite

The iikiti E-Commerce suite is packaged as **7 modular, opt-in, site-scoped first-party plugins** with strict acyclic dependency enforcement (`PluginActivationChecker` + `PluginManager`):

1. **`iikiti-ecommerce-core`** — Zero-dependency immutable `Money` VO (`int64` minor units + ISO-4217 via `symfony/intl`), `CurrencyConverter`, `StoreSettings`/`Currency`/`ExchangeRate`, shared acyclic SPI contracts (`PriceableCartInterface`, `CustomerOrderHistoryProviderInterface`, `TaxCalculatorInterface`, `PriceResolverInterface`, `InvoiceRendererInterface`, `InventorySyncAdapterInterface`), `EcommerceSiteVoter`, RBAC roles (`ROLE_ECOMMERCE_MANAGER`, `ROLE_ECOMMERCE_FULFILLMENT`, `ROLE_ECOMMERCE_SUPPORT`), and audit/webhook/consent/outbound providers.
2. **`iikiti-ecommerce-catalog`** *(requires `core`)* — `Product` `DbObject` subtype (`#[DbObjectDiscriminator('product')]`) reusing core `Taxonomy`/`TaxonomyTerm`, `PublishedObjectFilter`, and `AssetSignedUrlService`, plus `ProductVariant` SKUs and overridable Twig templates.
3. **`iikiti-ecommerce-inventory`** *(requires `core`, `catalog`)* — Multi-warehouse `Warehouse`, `InventoryItem`, append-only ledger, and advisory-locked stock reservations.
4. **`iikiti-ecommerce-promotions`** *(requires `core`, `catalog`)* — Tagged `PromotionRuleCheckerInterface` / `PromotionActionApplicatorInterface` engine, `UserGroup` price lists, and concurrency-safe coupons.
5. **`iikiti-ecommerce-payments`** *(requires `core`)* — `PaymentTransaction` (scalar `order_id`), `ecommerce_payment` Symfony Workflow, and `PaymentWebhookVerifier` (constant-time `hash_equals()` HMAC-SHA256 + ±5m replay window).
6. **`iikiti-ecommerce-shipping`** *(requires `core`, `catalog`, `inventory`)* — `Shipment` (scalar `order_id`), `ecommerce_shipment` Symfony Workflow, and tagged `ShippingRateCalculatorInterface` (`FlatRateCalculator`, `WeightTierCalculator`).
7. **`iikiti-ecommerce-checkout`** *(requires all 6 above)* — `Order` & `ReturnRequest` with `ecommerce_order` & `ecommerce_rma` Symfony Workflows, `GuestOrderAccessGuard` (hashed guest order access token against IDOR), `TwigHtmlInvoiceRenderer`, and `iikiti_cart` necessary cookie privacy declaration.

## Activation Order
Enable plugins per site in dependency order (enforced automatically by `PluginManager` and `PluginActivationChecker`):
`iikiti-ecommerce-core` → `iikiti-ecommerce-catalog` / `iikiti-ecommerce-payments` → `iikiti-ecommerce-inventory` / `iikiti-ecommerce-promotions` → `iikiti-ecommerce-shipping` → `iikiti-ecommerce-checkout`.

## Async Processing & Rate Limiting
- **Messenger Transports (`config/packages/messenger.yaml`):** `ecommerce_notifications`, `ecommerce_documents`, `ecommerce_webhooks`, `ecommerce_integrations`, `ecommerce_indexing` (all signed Doctrine transports with retry backoff and `failed` dead-letter transport).
- **Rate Limiters (`config/packages/rate_limiter.yaml`):** `ecommerce_cart_write`, `ecommerce_coupon_apply`, `ecommerce_checkout_submit`, `ecommerce_payment_webhook`, `ecommerce_download_mint`.
