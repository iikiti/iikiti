# iikiti E-Commerce Plugin Suite

The iikiti E-Commerce suite is packaged as **10 modular, opt-in, site-scoped first-party plugins** with strict acyclic dependency enforcement (`PluginActivationChecker` + `PluginManager`):

1. **`iikiti-ecommerce-core`** — Zero-dependency immutable `Money` VO (`int64` minor units + ISO-4217 via `symfony/intl`), `CurrencyConverter`, `StoreSettings` (including post-order modification window settings)/`Currency`/`ExchangeRate`, shared acyclic SPI contracts (`PriceableCartInterface`, `CustomerOrderHistoryProviderInterface`, `TaxCalculatorInterface`, `PriceResolverInterface`, `InvoiceRendererInterface`, `InventorySyncAdapterInterface`, `AddressAutocompleteProviderInterface`), `EcommerceSiteVoter`, RBAC roles (`ROLE_ECOMMERCE_MANAGER`, `ROLE_ECOMMERCE_FULFILLMENT`, `ROLE_ECOMMERCE_SUPPORT`), and audit/webhook/consent/outbound providers.
2. **`iikiti-ecommerce-catalog`** *(requires `core`)* — `Product` `DbObject` subtype (`#[DbObjectDiscriminator('product')]`) reusing core `Taxonomy`/`TaxonomyTerm`, `PublishedObjectFilter`, and `AssetSignedUrlService`, plus `ProductVariant` SKUs and overridable Twig templates.
3. **`iikiti-ecommerce-inventory`** *(requires `core`, `catalog`)* — Multi-warehouse `Warehouse`, `InventoryItem`, append-only ledger, and advisory-locked stock reservations.
4. **`iikiti-ecommerce-promotions`** *(requires `core`, `catalog`)* — Tagged `PromotionRuleCheckerInterface` / `PromotionActionApplicatorInterface` engine, `UserGroup` price lists, and concurrency-safe coupons.
5. **`iikiti-ecommerce-payments`** *(requires `core`)* — `PaymentTransaction` (scalar `order_id`), `ecommerce_payment` Symfony Workflow, `WebhookSignatureVerifierInterface`, `RecurringBillingGatewayInterface`, and `PaymentWebhookVerifier` (constant-time `hash_equals()` HMAC-SHA256 + ±5m replay window).
6. **`iikiti-ecommerce-shipping`** *(requires `core`, `catalog`, `inventory`)* — `Shipment` (scalar `order_id`), `ecommerce_shipment` Symfony Workflow, and tagged `ShippingRateCalculatorInterface` (`FlatRateCalculator`, `WeightTierCalculator`).
7. **`iikiti-ecommerce-checkout`** *(requires all 6 above)* — `Order` & `ReturnRequest` with `ecommerce_order` & `ecommerce_rma` Symfony Workflows, `GuestOrderAccessGuard` (hashed guest order token against IDOR), `OrderModificationPolicy`, `AddressAutocompleteController`, `TwigHtmlInvoiceRenderer`, and `iikiti_cart` necessary cookie privacy declaration.
8. **`iikiti-ecommerce-stripe`** *(requires `core`, `payments`)* — First-party Stripe companion plugin with `StripeWebhookSignatureVerifier` (dual-secret `Stripe-Signature` HMAC + ±5m window), `StripePaymentMethodUpdater` (`mode=setup` Checkout hosted card updates with lazy customer creation & server-side verification), `decline_code` passthrough, `StripeCspDirectiveContributor` (active-site-only exact origins), and declared Stripe.js fraud-prevention cookies (`__stripe_mid`, `__stripe_sid`).
9. **`iikiti-ecommerce-subscriptions`** *(requires `core`, `catalog`, `payments`, `checkout`)* — Recurring billing & subscriptions with `ecommerce_subscription` Symfony Workflow (including `suspend` for `past_due -> paused` and payment-gated `recover_payment`), idempotent renewal cycles (`ProcessSubscriptionRenewalHandler`) & metered usage records, exact minor-unit `SubscriptionProrationService`, configurable dunning schedules (`DunningSchedule` / `DunningScheduleStep`, site default + per-plan override), advisory-locked retry ledger (`SubscriptionDunningAttempt`), smart UTC retry scheduling with deterministic jitter (`SmartRetryScheduler`), soft/hard decline handling (`DeclineClassifier`), grace-period `UserGroup`/`DigitalEntitlement` access preservation (`SubscriptionEntitlementService`), branded transactional dunning emails via `iikiti-communications` (zero tokenized link tracking), authenticated HMAC-hashed card-updater tokens & hosted session verification (`PaymentMethodUpdaterInterface`, `SubscriptionCardUpdateTokenService`), outbound channel registration, and Visual Pipelines triggers/actions (`ecommerce.subscription.payment_failed`, `ecommerce.subscription.dunning_exhausted`, `ecommerce.subscription.recovered`, `ecommerce.subscription.payment_method_updated`, `ecommerce.subscription.retry_dunning`, `ecommerce.subscription.extend_grace`).

## Activation Order
Enable plugins per site in dependency order (enforced automatically by `PluginManager` and `PluginActivationChecker`):
`iikiti-ecommerce-core` → `iikiti-ecommerce-catalog` / `iikiti-ecommerce-payments` / `iikiti-ecommerce-tax` → `iikiti-ecommerce-stripe` / `iikiti-ecommerce-inventory` / `iikiti-ecommerce-promotions` → `iikiti-ecommerce-shipping` → `iikiti-ecommerce-checkout` → `iikiti-ecommerce-subscriptions`.

## Async Processing & Rate Limiting
- **Messenger Transports (`config/packages/messenger.yaml`):** `ecommerce_notifications`, `ecommerce_documents`, `ecommerce_webhooks`, `ecommerce_integrations`, `ecommerce_indexing`, `ecommerce_billing` (all signed Doctrine transports with retry backoff and `failed` dead-letter transport).
- **Rate Limiters (`config/packages/rate_limiter.yaml`):** `ecommerce_cart_write`, `ecommerce_coupon_apply`, `ecommerce_checkout_submit`, `ecommerce_payment_webhook`, `ecommerce_download_mint`, `ecommerce_guest_order_lookup`, `ecommerce_order_modify`, `ecommerce_address_autocomplete`, `ecommerce_subscription_manage`, `ecommerce_usage_report`.


## 10th Plugin: Pluggable Tax Engine (`iikiti-ecommerce-tax`)

- **Activation:** `opt_in`, `scope: site`, depends only on `iikiti-ecommerce-core`.
- **Dual Extensibility SPIs:**
  - Live external tax engines implement `TaxCalculatorInterface` (`iikiti.ecommerce.tax_calculator`).
  - Downloadable/cacheable tax rate providers implement `TaxRateSourceInterface` (`iikiti.ecommerce.tax_rate_source`).
- **Built-in Sources:** `ManualTaxRateSource` and `RemoteJsonTaxRateSource` (`UriHelper` HTTPS/DNS/SSRF IP pinning + 10 MB streaming cap).
- **Calculation & Sync:** `LayeredJurisdictionTaxCalculator` (national + regional + local/postal longest-prefix, additive & compound `rate_ppm` math, `tax_inclusive`/`tax_exclusive`, verified site-scoped `TaxExemption`s), `TaxRateSyncService` (atomic swap + `DatabaseCacheManager` invalidation), CLI (`iikiti:ecommerce:tax:check-updates`, `iikiti:ecommerce:tax:sync`), `/api/admin/ecommerce/tax/*`, and `TaxManager.svelte`.

## Advanced Coupons, Customer Types & Regional Shipping

- **Coupons:** Nested `AND`/`OR` JSONB AST (`MAX_DEPTH=4`, `MAX_NODES=50`), zero-ReDoS `CouponPatternMatcher` (email exact/domain boundary, E.164 phone exact/prefix/suffix), `CouponRedemptionService` (dual sorted advisory locks + conditional `UPDATE`), `/api/admin/ecommerce/coupons/dry-run`, and `CouponRestrictionBuilder.svelte`.
- **Customer Types & Bulk Tiers:** `PriceListResolver` (`lowest` | `highest_priority`), `UserGroup` memberships (`site_id`-scoped), quantity ranges & subtotal thresholds, 3-tier coupon stacking (`coupon ?? site ?? false`).
## Regional Shipping
- **Regional Shipping:** `ShippingZoneResolver` (`postal > state > country > fallback`), `FreeShippingCalculator`, `FlatRateCalculator`, `WeightTierCalculator`, `SubtotalTierCalculator`, and `CarrierApiCalculatorInterface`.

## Retention & Additional Payment Gateway Suite (Companion Plugins)

Seven modular companion plugins extend the core e-commerce suite:

1. **`iikiti-ecommerce-abandoned-cart`** *(requires `core`, `checkout`)* — Consent-gated (`ConsentCategory::MARKETING` + `MarketingConsentRecorderInterface`) reminder sequences via Symfony Scheduler (`DetectAbandonedCartsTask`) + Messenger (`ecommerce_notifications`), optional single-use coupon minting, `OrderPlacedEvent` recovery stop, and scanner-safe RFC 8058 `POST`-only unsubscribe (`GET` renders confirmation form).
2. **`iikiti-ecommerce-gift-cards`** *(requires `core`, `checkout`)* — Ledger-backed `GiftCard` (HMAC-SHA256 code hashes, plaintext returned once on issue) and `StoreCreditAccount` with PostgreSQL transaction-scoped advisory locks (`pg_advisory_xact_lock`), implementing `CheckoutTenderInterface` for atomic split-tender checkout and automatic cancellation reversal.
3. **`iikiti-ecommerce-reviews`** *(requires `core`, `catalog`, `checkout`, `iikiti-comments`)* — Extends `iikiti-comments` `Comment` moderation with `OrderOwnershipVerifier` (`verified_buyer`), denormalized `ecommerce_product_rating_summary` synced via `workflow.comment_moderation.completed`, and `AggregateRatingJsonLdContributor` (`ProductJsonLdContributorInterface`).
4. **`iikiti-ecommerce-wishlists`** *(requires `core`, `catalog`, `inventory`)* — Saved customer/guest wishlists (functional-consent-gated `iikiti_wishlist` cookie) plus automated chunked back-in-stock alerts triggered by post-commit `StockAvailabilityChangedEvent` (`0 -> >0`).
5. **`iikiti-ecommerce-paypal`** *(requires `core`, `payments`, `paypal/paypal-server-sdk`)* — PayPal REST Orders v2 + Payments v2 + Payment Tokens v3 Vault gateway, `PayPalPaymentMethodUpdater` (Vault v3 setup/payment-token exchange with deterministic `PayPal-Request-Id`), anti-SSRF `PAYPAL-CERT-URL` verification (`UriHelper`), and active-site CSP directives.
6. **`iikiti-ecommerce-adyen`** *(requires `core`, `payments`, `adyen/php-api-library`)* — Adyen Checkout & Modifications gateway, `AdyenPaymentMethodUpdater` (`mode: 'hosted'` zero-auth Checkout Sessions + deterministic `shopperReference`), fail-closed per-item `HmacSignature` batch verification (`NormalizedWebhookBatch` with `[accepted]` HTTP `200` ack), and active-site CSP directives.
7. **`iikiti-ecommerce-square`** *(requires `core`, `payments`, `square/square`)* — Square Payments & Refunds gateway, `SquarePaymentMethodUpdater` (`NonceCardUpdaterInterface` Web Payments SDK nonce-to-`CreateCard` flow + sandbox CSP origins), `WebhooksHelper::verifySignature()` dual-secret verification, and active-site CSP directives.
