# iikiti E-Commerce Plugin Suite

The iikiti E-Commerce suite is packaged as **9 modular, opt-in, site-scoped first-party plugins** with strict acyclic dependency enforcement (`PluginActivationChecker` + `PluginManager`):

1. **`iikiti-ecommerce-core`** — Zero-dependency immutable `Money` VO (`int64` minor units + ISO-4217 via `symfony/intl`), `CurrencyConverter`, `StoreSettings` (including post-order modification window settings)/`Currency`/`ExchangeRate`, shared acyclic SPI contracts (`PriceableCartInterface`, `CustomerOrderHistoryProviderInterface`, `TaxCalculatorInterface`, `PriceResolverInterface`, `InvoiceRendererInterface`, `InventorySyncAdapterInterface`, `AddressAutocompleteProviderInterface`), `EcommerceSiteVoter`, RBAC roles (`ROLE_ECOMMERCE_MANAGER`, `ROLE_ECOMMERCE_FULFILLMENT`, `ROLE_ECOMMERCE_SUPPORT`), and audit/webhook/consent/outbound providers.
2. **`iikiti-ecommerce-catalog`** *(requires `core`)* — `Product` `DbObject` subtype (`#[DbObjectDiscriminator('product')]`) reusing core `Taxonomy`/`TaxonomyTerm`, `PublishedObjectFilter`, and `AssetSignedUrlService`, plus `ProductVariant` SKUs and overridable Twig templates.
3. **`iikiti-ecommerce-inventory`** *(requires `core`, `catalog`)* — Multi-warehouse `Warehouse`, `InventoryItem`, append-only ledger, and advisory-locked stock reservations.
4. **`iikiti-ecommerce-promotions`** *(requires `core`, `catalog`)* — Tagged `PromotionRuleCheckerInterface` / `PromotionActionApplicatorInterface` engine, `UserGroup` price lists, and concurrency-safe coupons.
5. **`iikiti-ecommerce-payments`** *(requires `core`)* — `PaymentTransaction` (scalar `order_id`), `ecommerce_payment` Symfony Workflow, `WebhookSignatureVerifierInterface`, `RecurringBillingGatewayInterface`, and `PaymentWebhookVerifier` (constant-time `hash_equals()` HMAC-SHA256 + ±5m replay window).
6. **`iikiti-ecommerce-shipping`** *(requires `core`, `catalog`, `inventory`)* — `Shipment` (scalar `order_id`), `ecommerce_shipment` Symfony Workflow, and tagged `ShippingRateCalculatorInterface` (`FlatRateCalculator`, `WeightTierCalculator`).
7. **`iikiti-ecommerce-checkout`** *(requires all 6 above)* — `Order` & `ReturnRequest` with `ecommerce_order` & `ecommerce_rma` Symfony Workflows, `GuestOrderAccessGuard` (hashed guest order token against IDOR), `OrderModificationPolicy`, `AddressAutocompleteController`, `TwigHtmlInvoiceRenderer`, and `iikiti_cart` necessary cookie privacy declaration.
8. **`iikiti-ecommerce-stripe`** *(requires `core`, `payments`)* — First-party Stripe companion plugin with `StripeWebhookSignatureVerifier` (dual-secret `Stripe-Signature` HMAC + ±5m window), `StripeCspDirectiveContributor` (active-site-only exact origins), and declared Stripe.js fraud-prevention cookies (`__stripe_mid`, `__stripe_sid`).
9. **`iikiti-ecommerce-subscriptions`** *(requires `core`, `catalog`, `payments`, `checkout`)* — Recurring billing & subscriptions with `ecommerce_subscription` Symfony Workflow, idempotent renewal cycles & metered usage records, exact minor-unit `SubscriptionProrationService`, and `UserGroup`/`DigitalEntitlement` access sync.

## Activation Order
Enable plugins per site in dependency order (enforced automatically by `PluginManager` and `PluginActivationChecker`):
`iikiti-ecommerce-core` → `iikiti-ecommerce-catalog` / `iikiti-ecommerce-payments` → `iikiti-ecommerce-stripe` / `iikiti-ecommerce-inventory` / `iikiti-ecommerce-promotions` → `iikiti-ecommerce-shipping` → `iikiti-ecommerce-checkout` → `iikiti-ecommerce-subscriptions`.

## Async Processing & Rate Limiting
- **Messenger Transports (`config/packages/messenger.yaml`):** `ecommerce_notifications`, `ecommerce_documents`, `ecommerce_webhooks`, `ecommerce_integrations`, `ecommerce_indexing`, `ecommerce_billing` (all signed Doctrine transports with retry backoff and `failed` dead-letter transport).
- **Rate Limiters (`config/packages/rate_limiter.yaml`):** `ecommerce_cart_write`, `ecommerce_coupon_apply`, `ecommerce_checkout_submit`, `ecommerce_payment_webhook`, `ecommerce_download_mint`, `ecommerce_guest_order_lookup`, `ecommerce_order_modify`, `ecommerce_address_autocomplete`, `ecommerce_subscription_manage`, `ecommerce_usage_report`.
