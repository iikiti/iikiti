# Changelog

All notable changes to this project are documented in this file.
The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).

> **Kilo workspace note:** every code change made by Kilo in this workspace
> appends a dated entry under the relevant section below (create the section if
> it does not exist). Keep entries brief: one line per changed behaviour, grouped
> under `Added`, `Changed`, `Removed`, `Fixed`, and `Security`.

The changelog is split into per-day files in the `changelog/` directory.
The top-level file keeps the latest 5 dated entries; older entries live in
`changelog/<date>.md`. See `AGENTS.md` for the full discipline.

## [Unreleased]

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.
- 2026-12-13: Completed Round 2 independent security audit remediation: added `FirewallAdminScopeGuard` across all 12 global/dual-scoped firewall providers and processors; enforced `SiteAccessPolicy::isGlobalAdmin()` / `canManageSite()` in `DesignTokensAdminController` (including `preview()`), `SearchActionProcessor`, `DsarAdminController`, `ConsentAdminApiController` (including global service definitions & IAB GVL sync), `AiAuthoringAdminController`, `DamEnrichmentConfigController`, `TelemetryAdminApiController`, `IconSetController` (decoupled reads from global-admin writes), and `ContentSearchReplaceController`; hardened `FastlyCdnPurger`, `SiteEdgeCacheController`, `OidcClientService`, `S3StorageConfig`/`S3AssetStorage`, and `TransportRouter::buildSmtp()` against SSRF/DNS rebinding; fixed SSO Sudo Mode proof timestamping (`auth_time` & `?reauth=1`) and SAML 2.0 Login CSRF via browser correlation cookies; replaced `CommentFormFallbackController::sanitizeRelativeRedirect()` with `UriHelper::isSafeInternalPath()`; added 90s HMAC-keyed single-use TOTP replay protection in `TotpTokenStrategy`; and added ZIP entry-count, uncompressed-size, and Unix-symlink bounds in `PluginManager::extractZip()`.
- 2026-12-13: Remediated Savant security audit findings across Phases 1–4: fixed inverted `APP_DEBUG`/`TRUSTED_HOSTS`/`APP_ENV` bootstrap in `public/index.php`; enforced fail-closed global/site admin boundaries in `PluginProcessor` (plus `storeUrl` validation), `RoleProcessor`, `PluginConfigurationProcessor`, `SiteGroupProcessor`/`SiteGroupProvider`, `ShellProcessor`, and SQL-scoped `UserProvider`; extracted `AuditLogAccessScope` to close cross-site IDOR in `AuditLogItemProvider`; tightened `config/packages/security.yaml` `^/api` catch-all to `IS_AUTHENTICATED_FULLY` with explicit public allow-list (including SCIM, internal workers, and plugin webhooks); hardened `PluginDownloader` with `UriHelper`, `NoPrivateNetworkHttpClient`, and hop-by-hop redirect allow-listing; migrated `ApiToken` to SHA-256 `api_token_hash` (`Version20261213000000` with `object_lookup` view refresh and multi-session PHP session reuse); added `ProductionSecretValidator` enforcing independent worker trigger tokens in `prod`; implemented real Stripe REST API calls with `SecretsApi` and operation-scoped idempotency keys in `StripePaymentGateway`; mirrored `SectionAccessEvaluator` and private headers in `HlsDeliveryController`; disabled CORS credentials (`nelmio_cors.yaml`); removed hardcoded `WidgetFragmentPlanner` fallback secret; hardened `public/.htaccess`, `templates/blocks/container.twig`, `assets/js/iikiti/components/base.js` (same-origin refresh guard), and `config/packages/framework.yaml` (`csrf_protection: true`, `http_method_override: false`).

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.
- 2026-12-13: Migrated 10 plugin-only PHP Composer packages (`onelogin/php-saml`, `web-token/jwt-library`, `open-telemetry/exporter-otlp`, `open-telemetry/sdk`, `scssphp/scssphp`, `web-auth/webauthn-lib`, `symfony/amazon-mailer`, `symfony/postmark-mailer`, `symfony/resend-mailer`, `tijsverkoyen/css-to-inline-styles` + unused `twig/cssinliner-extra`) and 10 plugin-only JS packages (`@codemirror/*`, `@tiptap/extension-subscript`, `@tiptap/extension-superscript`, `lucide-static`) out of root `composer.json` and `package.json` into their owning plugins' `plugin.json` (`composer_require` / `npm_require`) declarations.

### Added
- 2026-12-13: Added Native CRM, Chat & Accounting Connectors: shared core primitives (`src/Connectors/`, migration `Version20261214000000` for `connector_bindings`, `connector_entity_links`, and `connector_sync_events`, `connectors_sync` Messenger transport, `ConnectorSyncLoopGuard`, `ConnectorConflictResolver`, `ConnectorWebhookUrlValidator`, `ConnectorAdminController`, fail-closed `PublicConnectorWebhookController`, `iikiti:connectors:sync`, `ContentPublishingEvents` approval lifecycle events, and `ConnectedAccountTokenManager`/`ConnectedAccountAdminController` OAuth metadata & manual webhook URL validation) plus 6 standalone opt-in first-party plugins (`iikiti-connector-slack`, `iikiti-connector-teams`, `iikiti-connector-hubspot`, `iikiti-connector-salesforce`, `iikiti-connector-quickbooks`, `iikiti-connector-xero`) with official PHP SDK adapters, `OutboundRegistry`, `AuditRecorder`, DSAR compliance, and `docs/plugins/connectors.md`.
- 2026-12-13: Added automatic per-plugin database migration lifecycle management (`PluginMigrationManager`, `DoctrinePluginMigrationRunner` with strict namespace-filtered `up`/`down` execution against shared `doctrine_migration_versions`, `PLUGIN_MIGRATIONS_AUTO_RUN` toggle, pre-flush activation & update hooks in `PluginManager`, opt-in `--purge-data` / `purgeData: true` rollback on `remove`, `iikiti:plugin:migrate-db` CLI, and `plugin_migrations_executed`/`plugin_migrations_reverted` audit actions).
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-13: Added Privacy-Safe A/B Testing & Edge-Compatible Personalization plugin (`plugins/iikiti-experiments/`, migration `Version20261213100000` for `experiments`, `experiment_variants`, `experiment_goals`, `experiment_daily_rollups`, and `experiment_event_dedup`, `DeterministicBucketer` mirrored bit-for-bit in `assets/frontend/bucketer.ts`, `ExperimentConsentResolver` enforcing cookieless ephemeral bucketing vs. consented `iikiti_exp_id`, `PersonalizationRuleEvaluator` supporting `UserGroup`, BCP 47 `locale`, UTM, and soft-coupled e-commerce segments via `EcommerceSegmentResolver`, `FrequentistStatisticsCalculator` with z-test/Wilson CI/SRM checks, `ExperimentLifecycleService`, `PromoteWinnerService`, `iikiti:experiments:sync-schedule`, `OrderPlacedEvent` in `iikiti-ecommerce-core`/`iikiti-ecommerce-checkout`, `FormConversionSubscriber` & `OrderConversionSubscriber`, `ExperimentSlotBlockTypeProvider`, visitor-agnostic `ExperimentsPageRenderContributor`, hardened `/_iikiti/experiments/*` and `/api/admin/experiments/*` controllers, Svelte 5 `ExperimentsDashboard` Admin UI, Block Editor sidebar integration, and `docs/plugins/iikiti-experiments.md`).
- 2026-12-13: Added `composer dev:refresh` (`dump-autoload --optimize` + `cache:clear`) to replace `composer update` after local code edits, `\WeakMap`-backed per-request `ResetInterface` memoization in `ApplicationRegistry` (simplifying `LocalizedPropertyResolver` to a single `findCurrent()` call), bootstrap-TTL `_executeAndCache` caching with explicit `siteId`/`slug` context keys in `ContentTypeDefinitionRepository`, and `BuiltinPluginManifestValidationTest`; fixed invalid `"activation_mode": "default_off"` → `"opt_in"` in 4 `iikiti-forms-*` `plugin.json` manifests that prevented `Kernel::discoverPlugins()` from writing `iikiti_plugin_boot.php`; changed `public_page_inline_main_default` to `true` in `config/services.yaml` (single-call `wave1` manifest + `@main`, opt-out via `PUBLIC_PAGE_INLINE_MAIN=0`); cached anonymous `401` `/api/auth/session-token` verdicts in `ApiSessionTokenProvider` (bypassed on `_security_main` or `PHPSESSID` rotation) to eliminate redundant 20–27 ms auth subrequests for browsers holding stale session cookies; and documented the `ReflectionClassResource` dev workflow and `PUBLIC_PAGE_INLINE_MAIN=1` benchmark results in `docs/performance.md`.
- 2026-12-12: Added Visual Design Token Studio plugin (`plugins/iikiti-design-tokens/`) providing multi-brand theming scoped per `Site` or `SiteGroup` with deterministic deep-merge inheritance, live WCAG 2.1 AA/AAA contrast checking with optional publish enforcement, DAM-backed self-hosted WOFF2 `@font-face` support (`Woff2AssetMimeTypeProvider`, `DesignTokenFontUsageExtractor`), pluggable `DesignTokenTargetInterface` adapters (`CanonicalTokenTarget`, `Forma2026TokenTarget`), atomic content-hashed CSS delivery under `/build/design-tokens/site-<id>.<8hex>.css` preserving `CspHashModeProcessor` and immutable caching, W3C DTCG JSON import/export, starter presets, `SiteGroupTokenInvalidationListener`, `iikiti:design-tokens:compile` CLI, Svelte 5 `DesignTokenStudio` Admin UI, and `docs/design-tokens.md`.
- 2026-12-12: Added comprehensive SEO, Structured Data, Business/Locations & Feeds Suite: core `DynamicVariable` subsystem (`src/Web/DynamicVariable/*`) with TipTap inline atomic variable-chip UI (`DynamicVariableNode.js`, `TokenizedTextInput.svelte`, `VariablePickerTrigger.svelte` with atomic Backspace/Delete, mobile long-press delete menu, and copy/paste token round-trip), core `BlockSchemaContributorInterface` + pre-render `BlockStructuredDataCollector`, `PageRendering` `route_kind`/`route_meta`, and shared `CoreContentLinkExtractor`; new `plugins/iikiti-business-locations` (`Business` & `BusinessLocation` `DbObject` entities, validator, `Organization`/`LocalBusiness` schema builder, `{{business.*}}`/`{{location.*}}` dynamic variables, 4 custom block widgets, Admin API/UI, `docs/plugins/business-locations.md`); new `plugins/iikiti-feeds` (RSS 2.0 `/feed.xml`, Atom 1.0 `/atom.xml`, `/feeds/{slug}.xml`, Apple Podcasts + Podcasting 2.0 `/podcasts/{slug}.xml`, `<link rel="alternate">` discovery, Admin UI, `docs/plugins/feeds.md`); and expanded `plugins/iikiti-content-optimization` with compiled full Schema.org vocabulary (939 types / 1,538 properties / 82 enums via `iikiti:seo:schema:sync`) + Google Search extensions overlay, strict typed `SchemaPropertyValidator`, JSON-LD & HTML Microdata `SchemaOutputFormatter`, widget-level `Schema` Block Editor tab (`BlockSchemaControl.svelte`), `KnowledgeGraphBuilder` (Person/Company + subsetting by object type/category/tag), hierarchical `BreadcrumbTrailResolver` + `breadcrumbs` block widget, expanded Robots (`noarchive`/`noimageindex`/`nosnippet` + per-object-type & per-template-type defaults), expanded OpenGraph/Twitter cards, custom `robots.txt` & `llms.txt` text, Google News (`/news-sitemap.xml`) & Google Video (`/video-sitemap.xml`) sitemaps, `SeoAnalyzerService` (primary & secondary keywords + cannibalization), `OrphanPageDetector`, `InternalLinkBuilderService`, `SeoImportExportService` (formula-safe CSV/JSON), `SeoOperationsController`, and MCP tools (`analyze_object_seo`, `export_seo_data`, `import_seo_data`).
- 2026-12-12: Expanded `iikiti-content-optimization` with edge-cached `/llms.txt` (enabled by default) and opt-in `/llms-full.txt` curated Markdown site indexes (including public `Page` and `CustomContentEntry` grouping, `LlmsMarkdownExtractor`, `LlmsDocumentGenerator`, Consumer/API split proxy routes, intranet/noindex/opt-out/allowlist enforcement, and `PageRepository`/`CustomContentEntryRepository` keyset discovery queries) plus a declarative `StructuredDataFieldSchema` JSON-LD engine, `StructuredDataProviderInterface` (`iikiti.structured_data_provider`) + `StructuredDataProviderRegistry`, 14 built-in Schema.org providers (`Article`, `FAQPage`, `HowTo`, `Product`, `Event`, `LocalBusiness`, `Person`, `Recipe`, `Course`, `JobPosting`, `SoftwareApplication`, `VideoObject`, `Review`, `Service`), `CustomSchemaStructuredDataProvider`, an Admin **Structured Data** tab with visual Custom Schema Builder & live JSON-LD preview, and dynamic Page Editor `SchemaDataControl.svelte`.
- 2026-12-12: Added Visual Email Template Builder & Notification / Newsletter Hub (`src/Mail/*` core `EmailSenderInterface`/`EmailSenderRegistry`/`DefaultEmailSender` contract, `NoDirectMailerUsageRule` PHPStan rule, `MailComplianceTest`, multi-target `WorkflowAlertRecipientResolver` supporting users/roles/UserGroups, `BlockEditorTargetProviderInterface` core refactor, `MarketingConsentRecorderInterface`, migrated all existing core/plugin mailers + added `SendOrderEmailMessageHandler` and `SubscriptionLifecycleEvent`, and new `plugins/iikiti-communications/` plugin with `Version20261212180000`, `HubEmailSender` decorator, SES/Postmark/Resend/SMTP `TransportRouter` via `SecretsApi`, signed SNS/Postmark/Resend bounce/complaint webhooks, email blocks + table `EmailRenderer` + CSS inlining, double-opt-in subscriber lists, newsletters/drips, optional `none`/`native` tracking strategies, DSAR contributor, Svelte 5 `CommunicationsHub` Admin UI, CLI commands, and `docs/email-sending.md` + `docs/plugins/iikiti-communications.md`).
- 2026-12-12: Added Site Maintenance / Read-Only Mode & Ops Health / DLQ Console (`src/Maintenance/Mode/*`, `templates/maintenance/503.html.twig`, `iikiti:maintenance:mode` CLI, `BackgroundQueueRunner` global write-block pause, `/healthz` & `/readyz` probes with optional `OPS_HEALTH_TOKEN` / `OPS_HEALTH_ALLOWLIST_CIDRS` verbose mode, `src/Maintenance/Dlq/*` with `FailedMessageRepository::prepareForRedispatch()` and `DlqPayloadRedactor`, `src/Maintenance/Diagnostics/*` PostgreSQL partition coverage + `OpsHealthAlertProviderInterface` + 5 core expiry/rotation providers, `MaintenanceModeAdminController`, `OpsConsoleController`, Svelte 5 `OpsConsole.svelte`, and `docs/operations-and-maintenance.md`).
- 2026-12-12: Added GDPR / Privacy DSAR Orchestrator & Retention Policies: Core Privacy SPI (`src/Privacy/*`, `DataSubjectContributorInterface`, `DataSubjectContributorRegistry`, and core contributors for `User`, `AuditLogEntry`, and `FirewallIpBan`), `iikiti-privacy-dsar` plugin (`plugins/iikiti-privacy-dsar/`, `Version20261212120000` `dsar_requests`, `dsar_request_items`, `dsar_retention_policies`, `dsar_retention_runs` tables, Admin/Self-Service/Public email-verified intake APIs, `DsarEmailCipher` AEAD + key rotation, `DsarExportPackageBuilder` private ZIP with SHA-256 manifest, `RetentionPolicyRunner`, CLI commands, Svelte 5 `PrivacyDsarManager` admin UI), 16 first-party plugin data subject contributors, `PrivacyDsarComplianceTest`, and `docs/privacy-dsar.md`.
- 2026-12-12: Added SCIM 2.0 Automated User & Group Provisioning (`plugins/iikiti-sso-scim/`, `Version20261212090000` `scim_clients` and `scim_resources` tables, `/api/scim/v2/Users`, `/Groups`, `/Bulk`, `/ServiceProviderConfig`, `/ResourceTypes`, `/Schemas`, canonical-JSON ETag/`If-Match`/`If-None-Match`, per-client `roleMappings` with actor-reachable escalation checks, site-pinned Bearer auth + rate limiting, `ScimSsoProvisioningPolicy`, Admin API/CLI, and `docs/scim-provisioning.md`) and core account-lifecycle revocation (`User` status + `credentials_version`, `CredentialsVersionRefreshListener`, `UserAccountChecker` on `main`/`api` firewalls, `UserDeactivationService`, `ManagedRoleReconciler`, generalized `UserGroupMembershipService` source keys, `/api/admin/users/{id}/deactivate|reactivate|revoke-sessions`, `iikiti:user:deactivate|reactivate`, and `docs/user-account-lifecycle.md`).
- 2026-12-12: Extended Schema Evolution Guardrails (v2): added `core.application.content_types` Settings Platform schema (`schema_backup_retention_days`, `deprecation_grace_period_days`) + `SchemaEvolutionSettingsResolver`, `deprecatedAt` grace-period enforcement with audited Global Admin `bypassGracePeriod`, `valueMap` coercions + expanded coercion matrix + `onFailure: keep` (`<field>__legacy` shadow field), extensible `SchemaReferenceProviderInterface`/`SchemaReferenceRewriterInterface` (`QueryBlockReferenceProvider` + revision-aware `BlockReferenceRewriter`, `TemplateRuleReferenceProvider`, `NavigationMenuReferenceProvider`, and `iikiti-forms` `FormObjectMappingReferenceProvider`), `SchemaDriftChecker` (`GET .../schema/check` + `iikiti:content-type:schema:check`), `ContentTypeSchemaMigratedEvent` + `content_type.schema_migrated` webhook bridge, and `ContentTypes.svelte` v2 controls.
- 2026-12-12: Added Schema Evolution Guardrails for `ContentTypeDefinition` (`src/Content/SchemaEvolution/*`, `Version20261212060000` standalone `content_type_schema_migrations` and `content_type_schema_migration_values` tables): dry-run impact analysis (`SchemaImpactAnalyzer`, `EntryImpactCounter`, `QueryBlockReferenceScanner`, `BlockTreeWalker`, HMAC `ImpactTokenSigner`), fail-closed `PUT /api/admin/content-types/{id}` (`expectedSchemaVersion` + `impactToken` 409/423 gates), deprecate-before-drop, staged non-destructive migrations (`SchemaMigrationExecutor`, `SchemaMigrationBatchHandler`, `SchemaWriteLock`, `SchemaMigrationWriteGuard`), backup/restore with `modifiedSinceRun` confirmation and `SchemaBackupPruneTaskProvider`, `ContentTypeSchemaController`, 6 `iikiti:content-type:schema:*` CLI commands, MCP auto-catalog coverage, `ContentTypes.svelte`/`CustomContentEntries.svelte` Admin UI, and `docs/content-type-schema-evolution.md`.
- 2026-12-12: Added fail-closed Doctrine migration-drift enforcement in `TestDatabaseHygieneExtension`, `tools/test/reset-test-db.php`, Composer scripts (`test:db:migrate`, `test:db:check`, `test:db:reset`, `verify`), and mandatory full-suite Testing & Verification Discipline in `AGENTS.md` and `docs/testing.md`.
- 2026-12-11: Added PHPUnit 13 slow-test guard (`SlowTestGuardExtension` / `SlowTestCollector` with `composer test:ci` `--fail-on-phpunit-warning`), fail-closed `TestDatabaseHygieneExtension` (`/_test\d*$/` guard + positive-marker pruning in `TestPartitionManager`), `EnablesSearchAutoIndex` opt-in trait (`FTS_AUTO_INDEX=false` in `.env.test`), and `docs/testing.md`; refactored `LocalizedPropertyIndexListener` and `LocalizedPropertyIndexUpdater` to defer/deduplicate updates in transactional `postFlush` batches, scope rebuilds to `locales`/`application` changes, and batch per-site-context projections (`docs/localization.md`, `docs/performance.md`); fixed leaking integration test teardowns and split multi-scenario integration tests so all non-exempt tests complete in under 1 second.
- 2026-12-11: Added `iikiti-content-health` plugin (`plugins/iikiti-content-health/`, `Version20261212010000`) and core pre-publish hook points (`assets/svelte/editor/prePublishHooks.js`, `PrePublishCheckInterface`/`PrePublishCheckRunner`) providing pre-publish WCAG 2.2 AA block-editor checks (advisory/strict), scheduled SSRF-hardened broken-link scanning (`UriHelper` + Symfony Scheduler), content staleness review-cadence policies integrated with the Workflow Task Inbox (`content-staleness-review`), and a DoS/DDoS-hardened low-priority same-domain referrer 404 monitor, plus `docs/plugins/content-health.md`.
- 2026-12-10: Added Editorial Calendar & Planning Board UI (`assets/svelte/admin/routes/editorial/*` integrated into `EditorialPublishing.svelte` with Month/Week/Agenda calendar, 5-column Kanban workflow board, drag-to-reschedule, keyboard-accessible reschedule modal, and shared filters for content type, locale, and Release Bundle) backed by extended `GET /api/content/publishing/scheduled` (`ScheduledListCriteria`, site-scoped `releaseId`, batched `releaseIds[]`).
- 2026-12-10: Added transactional Bulk Content Operations (`BulkContentOperationService`, `BulkOperationContext` post-commit cache/search/Messenger buffering, `BulkContentController` `POST /api/admin/content/bulk`, `bulk_content_operation` audit action, `BulkContentActionBar.svelte` in `Pages.svelte` and `CustomContentEntries.svelte`) and core `TranslationJob` (`DbObject` STI + `Version20261210000000`, `TranslationJobService`, `TranslationJobProviderInterface`, `TranslationJobCreatedMessage`, `TranslationJobAdminController` `/api/admin/translation-jobs/*`), plus `docs/editorial-calendar.md` and `docs/bulk-content-operations.md`.
- 2026-12-08: Added Coordinated Content Releases / Campaigns (`src/Content/Release/*`, `ContentRelease` `DbObject` STI + `Version20261209000000`, `content_release_items` with exclusive active-release partial unique index, `content_release_executions`, `content_release_preview_links`, `ReleaseItemAdapterInterface` with `PublishableObjectReleaseAdapter`, `NavigationMenuReleaseAdapter`, `RedirectRuleReleaseAdapter`, and `PromotionReleaseAdapter`, `ReleaseConflictDetector`, single-transaction `ReleasePublisher` with deterministic `object_identity` locking, reverse-order `ReleaseRollbackService`, `ScheduledReleaseProcessor`, signed-cookie site-wide preview `ReleasePreviewController` + `ReleasePreviewRequestSubscriber` + `ReleasePreviewResponseSubscriber`, `ContentReleaseController` `/api/content/releases/*`, CLI commands, and `docs/coordinated-content-releases.md`).
- 2026-12-07: Added Unified Core & Plugin Settings Platform (`src/Settings/*`, `settings_state_meta`, `settings_revision_heads`, append-only `settings_revisions` with PostgreSQL immutability triggers, `SettingsSchemaProviderInterface` + `plugin.json` `settings` manifest support, `SettingsSecretFilter` secret isolation across snapshots/diffs/Yjs/audit/rollbacks, `SettingsAdminController` `/api/admin/settings/*`, `SettingsCenter.svelte`, and standardized schema providers for all 12 plugins) and brought `iikiti-forms` (`FormDefinition`) to full multi-user concurrency, Yjs real-time collaboration, exclusive lock + takeover, append-only `form_revisions` (diff/checkpoint/restore), and `AuditRecorder` parity (`docs/settings-platform.md`, `docs/plugins/forms-collaboration-and-revisions.md`).
- 2026-12-06: Implemented E-Commerce Milestone 6 (Full Production Polish & Post-MVP): added `OrderModificationController::changeAddress()` (`PATCH /api/ecommerce/v1/orders/{orderNumber}/address` with `409 Conflict` guard on higher paid totals), added Admin CRUD APIs (`ProductAdminController`, `InventoryAdminController`, `PaymentAdminController` with write-only `SecretsApi` save, `OrderAdminController`, `SubscriptionAdminController`) and wired interactive Svelte 5 Admin dashboards, added progressive-enhancement storefront JS (`plugins/iikiti-ecommerce-checkout/assets/storefront/index.ts` → `storefront.js`, zero `innerHTML`), added optional sandboxed `DompdfInvoiceRenderer` (`InvoiceRendererInterface` with `TwigHtmlInvoiceRenderer` fallback), and updated `docs/plugins/ecommerce.md`.
- 2026-12-06: Implemented E-Commerce Milestone 5: added `StorefrontCheckoutController` (`/api/ecommerce/v1/checkout/place-order` with deterministic `variantId` sort, server-side `PriceResolverInterface` recomputation, one-time `guestOrderToken`, and post-commit audit/email dispatch) and `OrderModificationController::retryPayment()`, wired all remaining 7 Svelte 5 Admin SPA screens (`ProductsPage`, `InventoryPage`, `PriceListsPage`, `ShippingPage`, `PaymentsPage`, `OrdersPage`, `SubscriptionsPage`) into `assets/build/esm-entries.json` and `plugin.json` `admin_ui` manifests, and added live PostgreSQL `EcommerceDbConcurrencyTest` (`KernelTestCase`).
- 2026-12-06: Implemented E-Commerce Milestone 4: added public Storefront & Account APIs (`StorefrontCatalogController`, `StorefrontCartController`, `OrderModificationController`, `CustomerAccountController`, `StorefrontSubscriptionController`) and Twig storefront blocks (`ecommerce_product_grid`, `ecommerce_product_detail`, `ecommerce_customer_account`), wired Svelte 5 Admin SPA bundles (`iikiti-ecommerce-core`, `iikiti-ecommerce-promotions`, `iikiti-ecommerce-tax`) into `assets/build/esm-entries.json` (built 23 plugin ESM bundles), applied all 14 pending Doctrine migrations, and added `tests/Integration/Ecommerce/EcommerceIntegrationTest.php`.
- 2026-12-06: Implemented E-Commerce Milestones 1–3 across the 10-plugin suite: added `plugins/iikiti-ecommerce-tax` (`TaxRateSourceInterface` SPI, `ManualTaxRateSource`, `UriHelper`-hardened `RemoteJsonTaxRateSource`, `LayeredJurisdictionTaxCalculator` with national/regional/local compound `rate_ppm` math and `TaxExemption`s, `TaxRateSyncService` atomic swap + `DatabaseCacheManager` invalidation, `SyncTaxRatesMessage`/`TaxRateUpdateCheckTask`, CLI commands, `/api/admin/ecommerce/tax/*`, `TaxManager.svelte`); added Advanced Coupon Restrictions (`Version20261206160000`, `CouponPatternMatcher`, `CouponRestrictionExpressionValidator`, `CouponEligibilityEvaluator` AND/OR AST, `CouponRedemptionService`, `CouponAdminController` + `/dry-run`, `CouponRestrictionBuilder.svelte`), Customer-Type Price Lists & Bulk Tiers (`PriceListResolver`, `PriceListAdminController`, `StoreSettings` `Version20261206152000`), Regional Shipping (`Version20261206160500`, `ShippingZoneResolver`, `FreeShippingCalculator`, `SubtotalTierCalculator`, `ShippingAdminController`), Inventory Reservations (`InventoryReservationService`, `InventoryAllocator`, `ReleaseExpiredReservationsTask`), Payments/Stripe HTTP runtime (`PaymentService`, `PaymentWebhookController`, `StripePaymentGateway`), Checkout runtime (`Version20261206162000`, `CartService`, `OrderModificationService`, `DigitalDownloadService`, Twig templates), and Subscriptions runtime (`SubscriptionPlan`, `SubscriptionInvoiceCycle`, `SubscriptionUsageRecord`, `SubscriptionDunningService`, `SubscriptionRenewalTask`).
- 2026-12-06: Added E-Commerce Next-Layer plugins and services: `plugins/iikiti-ecommerce-stripe` (`StripeWebhookSignatureVerifier`, `StripeCspDirectiveContributor`, `RecurringBillingGatewayInterface`, `WebhookSignatureVerifierInterface`), `plugins/iikiti-ecommerce-subscriptions` (`ecommerce_subscription` Symfony Workflow, `Subscription`, `SubscriptionProrationService`, `EcommerceSubscriptionsTableProvider`, `Version20261206151000`, `ecommerce_billing` Messenger transport), post-order self-service modification window (`StoreSettings` migration `Version20261206150000`, `OrderModificationPolicy`), and `AddressAutocompleteController` + `AddressAutocompleteProviderInterface` SPI.
- 2026-12-06: Added core transitive active-dependency enforcement (`PluginActivationChecker` scope-aware recursive dependency checks with cycle guard, `PluginManager` activation/deactivation dependency guards, `PluginDependencyException`) and the modular 7-plugin E-Commerce suite (`iikiti-ecommerce-core`, `iikiti-ecommerce-catalog`, `iikiti-ecommerce-inventory`, `iikiti-ecommerce-promotions`, `iikiti-ecommerce-payments`, `iikiti-ecommerce-shipping`, `iikiti-ecommerce-checkout`) with zero-dependency `Money` VO, `CurrencyConverter`, `Product` `DbObject` STI + `ObjectLookupViewBuilder` migration, `ProductVariant`, `Warehouse`/`InventoryItem`, promotions rule/action engine, `PaymentTransaction` + `PaymentWebhookVerifier` + `ecommerce_payment` workflow, `Shipment` + flat/weight-tier calculators + `ecommerce_shipment` workflow, `Order`/`ReturnRequest` + `GuestOrderAccessGuard` + `TwigHtmlInvoiceRenderer` + `ecommerce_order`/`ecommerce_rma` workflows, Messenger transports, rate limiters, `EcommerceSiteVoter`, `docs/plugins/ecommerce.md`, and `docs/database-objects.md` updates.
- 2026-12-06: Added Symfony Profiler `Stopwatch` timing instrumentation (`ProfilerTimer` `--no-dev`-safe wrapper, `iikiti.*` spans across Doctrine/security/proxy/render/filter hot paths, `Kernel::getPluginBootMetrics()`, and dev-only HMAC-authenticated remote API subrequest timings in `AsyncResponseDataCollector`), site-aware `iikiti:cache:warm` post-deploy warmup command, `tools/perf/benchmark.php` multi-regime benchmark runner, `Version20261206130000` `object_properties` composite indexes, `CACHE_BOOTSTRAP_TTL=3600` for stable bootstrap queries, opt-in `_iikiti_inline_main=1` single-roundtrip manifest fast path, `docs/performance.md`, and Security & Performance First-Class Standards in `AGENTS.md`.
- 2026-12-06: Optimized loading performance across PHP/Symfony, caching, and frontend: short-circuited `WebauthnPasskeyAuthenticator` & `SsoAuthenticator` before DB/activation checks with `#[AutowireServiceClosure]` lazy DI; added compiled OPcache-friendly `iikiti_plugin_boot.php` plugin discovery cache in `Kernel` with dual API/consumer invalidation in `PluginContainerRebuilder`; optimized `DynamicDiscriminatorMapListener` (`objects`-first query with `object_lookup` fallback and persistent `cache.app` caching); skipped dev `_profiler`/`_wdt` routes in `SecurityHeadersSubscriber`; memoized & fixed race-safe `DatabaseCacheManager` generations and removed unused `tags: true` on `cache.database`; cached `ConnectedAccountHeadTagContributor` (pre-claim) with batched account lookup and `ResponseHeaderResolver` per-site/per-host policy bundles; added Apache Brotli/gzip compression & immutable `/build/*` cache headers in `public/.htaccess`; code-split 30+ Admin SPA routes in `App.svelte` (`admin.*.mjs` 572 KB -> 172 KB); moved Forma-2026 `theme.css` to a fingerprinted static CSS asset and added an LFI-safe `MatthiasMullie\Minify\CSS` fallback (`inline_css_min_v3_`) in `InlineCssFilter`.
- 2026-12-06: Added enhanced form spam protection (`DefaultSpamPhrases`, `FormSpamConfigResolver`, HMAC-indexed `form_spam_identifiers` email/phone matching via `SpamIdentifierSpamLayer` & `FormSpamIdentifierService`, `FormSpamPayloadExtractor`, `FormSpamLayerDescriptorInterface`, `FormSpamFeedbackProviderInterface` + async `DispatchSpamFeedback`, exception-isolated `FormSpamPipeline`, `/api/admin/plugins/iikiti-forms/spam/*` API, and `FormsManager.svelte` Inbox/Spam Queue/Settings UI) plus bundled opt-in `plugins/iikiti-spam-akismet` (disabled by default, encrypted `SecretsApi` key storage, `verify-key`, `comment-check`, async `submit-spam`/`submit-ham`, Consent/Outbound/Audit/Table compliance, and Admin UI).
- 2026-12-06: Bumped required PHP version to 8.5
- 2026-12-06: Adopted PHP 8.5 features across core and first-party plugins: centralized `iikiti\CMS\Url\UriHelper` (`Uri\WhatWg\Url` + `Uri\Rfc3986\Uri`) replacing all `parse_url()` and `FILTER_VALIDATE_URL` calls with `NoParseUrlRule`, `NoFilterValidateUrlRule`, and `UrlComplianceTest`; `clone($this, [...])` and `#[\NoDiscard]` on immutable value objects and security sanitizers/validators; `#[\SensitiveParameter]` across secret boundaries; `array_first()`/`array_last()`, `array_any()`, `\DateTimeImmutable::createFromTimestamp()`, first-class callables, `$obj::class`/`get_debug_type()`, and non-capturing `catch`; `Locale::isRightToLeft()` RTL `dir` support and `\IntlListFormatter` (`iikiti_format_list`, `iikiti_locale_dir`, `iikiti_is_rtl`); HTTPS-gated CHIPS Partitioned Cookies (`FirewallChallengeCookie`, `PrivacyWebController`, `PartitionedSessionCookieSubscriber`); `IndexedHtmlDocument` in `ConsentLeakAuditorService` (with `<template>` recursion) and `\Dom\XMLDocument` in `SvgSanitizer`/`StoredIconSet`; repaired `ZapierFormIntegrationProvider` URL validation; added `docs/php-conventions.md`, `@PHP8x5Migration` CS Fixer ruleset, and `composer.json` `symfony/polyfill-php80..85` replacements.
- 2026-12-06: Added core Navigation Menus (`NavigationMenu` and `NavigationMenuItem` `DbObject` STI entities, `navigation_menu_slug_registry` & `navigation_menu_location_registry`, `MenuLocationRegistry`, `NavigationUrlValidator`, `NavigationMenuService`, `NavigationMenuResolver` with batch target loading, tenant/publish/section-access enforcement, bounded `page_tree`/`taxonomy_terms` expansion, and localized labels), core `navigation` block & `iikiti_menu`/`iikiti_render_menu` Twig helpers with fragment cache personalization guards, Admin API & Svelte 5 `/content/menus` UI, Headless Delivery API (`/api/delivery/v1/menus*` + GraphQL), Edge Cache invalidation, and Site Transfer support.
- 2026-12-05: Added `plugins/iikiti-comments` (opt-in per-site threaded comments with `Comment` `DbObject` STI storage, durable `comment_moderation` workflow, strict PHP 8.4 DOM `CommentHtmlSanitizer`, Tiptap rich-text composer, per-object-type & per-object overrides, login/auto-close/prior-approval policies, Svelte 5 moderation/settings/outbound Admin UI, and `OutboundRegistry`-backed email notifications, webhooks, and third-party integrations).
- 2026-12-05: Extended `iikiti-forms` with programmatic form runtime (`FormSpec`, `FormScreenResult`, `FormRuntimeService`, `ProgrammaticFormRenderer`, `iikiti_programmatic_form()`, granular `contentHeuristicsEnabled`/`linkCheckEnabled`/`keywordCheckEnabled` toggles, read-only ephemeral `DuplicateBurstSpamLayer` cache check, `data-iikiti-bootstrap-url`/`data-iikiti-form-managed="custom"`, and client-side CAPTCHA widget mounting) and updated `iikiti-captcha` with `activation_mode: "opt_in"` and consent declarations.
- 2026-12-05: Upgraded `plugins/consent-management` to v2 Consent Management Platform (CMP) with core `src/Consent/*` contracts (`ConsentGateInterface`, `ConsentDeclarationProviderInterface`, `EmbedConsentGateInterface`), `PluginManifest` `privacy` schema, `NoUndeclaredPluginCookieRule` + `ConsentComplianceTest`, standalone indexed tables (`consent_groups`, `consent_group_sites`, `consent_services`, `consent_records`, `consent_receipts`, `consent_sync_tokens`, `consent_leak_scans`, `consent_leak_findings`), country/state legal frameworks (`gdpr`, `uk_gdpr`, `fadp`, `lgpd`, `pipeda`, `ca_qc`, `us_ca`, `us_va`, `us_co`, `us_ut`, `us_ct`, `us_nat`) with mandatory `Sec-GPC` honoring, multi-site consent groups & cross-device sync (`/_privacy/*` stateful + `/api/privacy/*` stateless + `?iikiti_cs=` link-decorated tokens), canonical PHP + TypeScript IAB GPP/TCF v2.2/USP codecs with shared golden vectors, Google Consent Mode v2 (Basic/Advanced), edge-cache-safe `ConsentResponseFilter` + `ConsentCookieEnforcementSubscriber` (`-900`) + `ConsentCspDirectiveContributor`, post-cache `iikiti-embeds` consent gating, stylable Svelte 5 banner (`--iikiti-cmp-*`), and multi-layer Leak Auditor (PHP static/HTTP, opt-in runtime monitor, and `iikiti:consent:audit-leaks` CLI + optional Playwright runner).
- 2026-12-05: Upgraded `AuditRecorder` with `siteId:`, `actorType:`, `flush:`, strict `dev`/`test` action validation (`AuditActionRegistry` + `^[a-z][a-z0-9_]{1,31}$`) with `prod` warn+sanitize fallback, non-numeric `objectId` normalization, `/api/admin/audit-logs/actions` endpoint, `idx_audit_parent_action` migration, custom PHPStan audit rules (`NoDirectAuditLoggerRule`, `NoDirectAuditLogEntryWriteRule`, `AuditRecorderActionFormatRule`), `AuditComplianceTest`, and expanded core/plugin audit coverage & `AGENTS.md`/docs requirements.
- 2026-12-05: Added GA4 & GTM Connected Accounts schema diffing/syncing (`connected_account_sync_states`, `ConnectedAccountAnalyticsSyncService`), non-destructive GA4 custom dimension/metric creation and GTM workspace merge, daily drift check (`DailyConnectedAccountSyncTask`, `iikiti:connected-accounts:check-sync`), immediate new-event review alerts (`AnalyticsSchemaChangedEvent`, `AnalyticsSchemaChangeSubscriber`), guided walkthrough & manual fallback instructions, and GTM Container Import JSON (`exportFormatVersion: 2`) export (`/api/admin/connected-accounts/site-links/{linkId}/gtm-export.json`).
- 2026-12-05: Added Core Global Outbound Registry (`outbound_channel_registrations`, `outbound_channel_assignments`, `OutboundChannelRegistrar`, `OutboundChannelProviderInterface`, `iikiti:outbound:sync-registry`, `/api/admin/outbound-registry`).
- 2026-12-05: Extended `iikiti-forms` with multiple conditional confirmations (`form_confirmations`), analytics-safe redirect flushing (`waitUntil` + `sessionStorage` fallback), default fetch/AJAX submission with `ajax_enabled` opt-out, `FormConditionEvaluator`, exact 5-step progressive cooldown (`1m -> 5m -> 10m -> 1h -> 1d` -> `permanently_failed`) with loop-guarded permanent failure alerts, manual cooldown-enforced resend (`429 Retry-After`), Site Transfer `SITE_SCOPED` column declarations, and Admin Import/Export API (`/api/admin/plugins/iikiti-forms/transfer/*`).
- 2026-12-05: Added `plugins/iikiti-marketing-attribution` with consent-aware `localStorage` TTL capture, 19 non-deletable built-in + custom URL parameters, and `AttributionSourceClassifier`.
- 2026-12-05: Added Core Connected Accounts (`ConnectedAccount` global `DbObject` + `SecretsApi`, OAuth 2.0 PKCE for GA4 & GTM discovery, site `<head>` tag injection with `HeadTagRegistry` deduplication, and `connected_account_usages` "Where Used" tracking).
- 2026-12-05: Extended `iikiti-forms` with Form Definitions (`standard|poll|survey|quiz`), extensible field catalog (composite `name`, US/International `address` & `phone`, `repeater`, `consent`, `signature`), `FormObjectMapper` (`CustomContentEntryManager`), deterministic `FormInstanceCounter`, Submissions Inbox, global/local notifications, webhooks & integrations with per-form overrides, pluggable spam pipeline + Security Firewall bridge, and retention/anonymization pruning (`iikiti:forms:prune`).
- 2026-12-05: Added `iikiti-captcha` (Cloudflare Turnstile, Google reCAPTCHA v2/v3, hCaptcha), `iikiti-forms-analytics` (GA4/GTM via Connected Accounts), `iikiti-forms-partial` (stateless periodic capture + abandonment sweep), `iikiti-forms-zapier` (SSRF-safe Catch Hooks), and `iikiti-forms-constant-contact` (Constant Contact v3 OAuth Connected Account + list sync).
- 2026-12-05: Added `OutboundWebhookEvent` core bridge and `event_filters` (`form_slug`) + `targetSubscriptionId` / `excludeSubscriptionIds` support to `iikiti-webhooks`.

### Fixed
- 2026-12-13: Added a guarded `undici.interceptors.decompress` fallback in `tests/js/richTextSanitizer.test.mjs` so `jsdom` 31.3.0 works under Bun's built-in `undici` shim.
- 2026-12-13: Replaced deprecated `Symfony\Component\Security\Http\Firewall` alias reference with `Symfony\Bundle\SecurityBundle\EventListener\FirewallListener` in `ScimClientAuthListener` `#[AsEventListener]` `before` constraint (Symfony 8.2).
- 2026-12-13: Fixed PSR-4 autoloading namespaces (`iikiti\CMS\Tests\*`) in `ContentHealthIntegrationTest`, `WcagBlockTreeAnalyzerTest`, `ExternalLinkCheckerTest`, `ContentStalenessPolicyResolverTest`, `ContentLinkExtractorTest`, and `InternalNotFoundMonitorServiceTest`.
- 2026-12-12: Fixed narrow-terminal `SymfonyStyle` line-wrapping failures in `MakeCommandTest`, `SearchCommandsTest`, and `SemanticSearchCommandsTest` by pinning `COLUMNS=120` in `phpunit.xml.dist` and normalizing wrapped whitespace in console assertions.
- 2026-12-06: Fixed PSR-4 autoloading namespaces (`iikiti\CMS\Tests\Unit\*`) in `ProgrammaticSpamLayersTest`, `CommentHtmlSanitizerTest`, `CommentSettingsTest`, and `CommentSerializerTest`.
- 2026-12-05: Schema-qualified `audit_log_entries` in `migrations/Version20261206120000.php` via `ObjectLookupViewBuilder::resolveSchemaName()` so migrations succeed when using a non-default PostgreSQL schema.

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.
- 2026-12-05: Hardened Forms Platform, Connected Accounts, Global Outbound Registry, and Marketing Attribution Admin APIs with `SiteAccessPolicy` tenant/global-admin enforcement, `SudoModeGuard::requireRecentAuthentication()`, server-side OAuth `redirectUri`, `FormConfirmationResolver` runtime wiring + backslash redirect guard, ReDoS/delimiter guard in `FormConditionEvaluator`, password redaction, full PII anonymization, fail-closed HMAC key derivation, and `AuditRecorder` logging.
- 2026-12-05: Disabled API Platform GraphQL entrypoint, GraphiQL, and introspection by default (`max_query_depth: 10`, `max_query_complexity: 250`), tightened `api_platform.defaults.security` to deny-by-default (`'false'`), set `graphQlOperations: []` on all existing `#[ApiResource]` classes, and added `ApiPlatformExposureTest`.

### Fixed
- 2026-12-05: Fixed `QueryAuditListener` missing `site_id` in direct DBAL fallback, `AuditSubscriber` nested JSON sensitive-key redaction, `AuditLogProvider` & `AuditLogExporter` sub-event `EXISTS` filtering, `ConnectedAccountAdminController` >32-char action overflows, `SiteEdgeCacheController` & `SiteDeliveryTokenController` positional argument bugs, `DamEnrichmentConfigController` non-numeric `objectId`, and migrated all direct `AuditLogger` bypasses in core and plugins to `AuditRecorder`.
- 2026-12-05: Fixed `ConnectedAccountRepository` DQL property names, added `ConnectedAccountSiteLinkRepository::findBySite()`, fixed `FormsAnalyticsSchemaContributor` SQL + added `FormAnalyticsRuleAdminController`, wired 5-step `DeliveryCooldownPolicy`/`DelayStamp`/`DeliveryFailureAlertDispatcher` and `FormDeliveryAdminController::resend()` bus dispatch, wired `FormConditionEvaluator` into notification/integration/webhook dispatchers, fixed GTM `applySync()` `measurementIdOverride` & error propagation, fixed `AttributionSourceClassifier` host boundary matching, fixed late `iikiti:consent-ready` listeners, and registered all new core tables in `CoreTableProvider`.

### Added
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-05: Opt-in `iikiti-telemetry` plugin (`plugins/iikiti-telemetry/`) for production OpenTelemetry (OTLP/HTTP delta) metrics export and opt-in periodic anonymous product telemetry, backed by core `RuntimeMetrics` fan-out seam, `PluginMetricProviderInterface`, `AnonymousTelemetryContributorInterface`, `MeteredResultCachePool`, `FirewallBlockReason`, Admin UI/API (`/api/admin/telemetry/{status,settings,report-preview}`), CLI (`iikiti:telemetry:{check,report}`), and `docs/plugins/telemetry.md`.
- 2026-12-05: Read-only Headless Delivery API (`/api/delivery/v1/{site,content,assets,taxonomies}` + read-only Delivery GraphQL queries with zero mutations), site-scoped `DeliveryToken` (`dlv_*`, `DeliveryApiUser` with `ROLE_NON_MEMBER` only, `DeliveryAccessVoter`, `SiteDeliveryTokenController`), `DeliveryBlockTreeNormalizer` (`#[AsDeliveryBlockSerializer]`), `DeliveryAssetManifestBuilder`, and docs (`docs/edge-caching.md`, `docs/delivery-api.md`, `docs/plugins/cdn-purgers.md`).
- 2026-12-05: Opt-in CDN provider plugins (`iikiti-cdn-webhook`, `iikiti-cdn-cloudflare`, `iikiti-cdn-fastly`, `iikiti-cdn-varnish`) plus shared core `StandardWebhookSigner` and `PublicHttpUrlValidator`.
- 2026-12-05: Core edge/CDN caching policy, headers, and purge pipeline (`CdnPurgerInterface`, `#[AsCdnPurger]`, `CdnPurgerRegistry`, `LogCdnPurger`, `EdgeCacheSettings`, `CspHashModeProcessor`, `EdgeCacheResponseSubscriber`, `SiteEdgeCacheController` at `/api/site/{siteId}/edge-cache`, `CacheTagInvalidationResolver`, `CacheTagInvalidator`, `EdgeCacheDomainEventSubscriber`, `PurgeCacheTagsMessage` on `cdn_purge` Doctrine transport, and `PurgeCacheTagsHandler` with pre-purge fragment re-invalidation and global fan-out).
- 2026-12-05: Core cache-tag model and collection (`CacheTag`, `EdgeCacheMetadata`, `RequestCacheTagCollector`, `IIKITI_EDGE_TAG_PREFIX`), edge-metadata persistence and replay in `RenderedFragmentCache` (fail-closed for legacy entries), tag/TTL contributors across `PageRendering`, `BlockRenderer`, `AssetRenderResolver`, and `ConsentBannerFragment` (`markUncacheable`), and fail-closed `edge` metadata propagation across the Consumer/API fragment boundary (`PublicPageRenderController`, `PublicPageApiProxy`).
- 2026-12-05: Opt-in `iikiti-ai-authoring` plugin for AI Prompt Page & Block Authoring (OpenAI, Google Gemini, Anthropic Claude with forced tool-use JSON, and Ollama), grounded in active `BlockTypeRegistry` schemas, `--forma-*`/`--ik-*` theme tokens, and site-accessible Synced Reusable Blocks, with server-side validation, bounded self-repair, sandboxed preview + `BlockTreeDiffer` diff, automatic pre-apply `RevisionKind::Checkpoint`, and draft-only apply (never auto-publishing).
- 2026-12-05: Strict flat theme-token allowlist (`var(--forma-*)` / `var(--ik-*)`) in `BlockRenderer::normalizeCssValue()` and reusable `window.iikiti.editor.toolbar` + `window.iikiti.editor.document` (`applyServerDraftTree()` with Yjs convergence) front-end editor plugin hooks.

> Last updated: 2026-12-04

### Added
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-05: Added GA4 & GTM Connected Accounts schema diffing/syncing (`connected_account_sync_states`, `ConnectedAccountAnalyticsSyncService`), non-destructive GA4 custom dimension/metric creation and GTM workspace merge, daily drift check (`DailyConnectedAccountSyncTask`, `iikiti:connected-accounts:check-sync`), immediate new-event review alerts (`AnalyticsSchemaChangedEvent`, `AnalyticsSchemaChangeSubscriber`), guided walkthrough & manual fallback instructions, and GTM Container Import JSON (`exportFormatVersion: 2`) export (`/api/admin/connected-accounts/site-links/{linkId}/gtm-export.json`).
- 2026-12-05: Added Core Global Outbound Registry (`outbound_channel_registrations`, `outbound_channel_assignments`, `OutboundChannelRegistrar`, `OutboundChannelProviderInterface`, `iikiti:outbound:sync-registry`, `/api/admin/outbound-registry`).
- 2026-12-05: Extended `iikiti-forms` with multiple conditional confirmations (`form_confirmations`), analytics-safe redirect flushing (`waitUntil` + `sessionStorage` fallback), default fetch/AJAX submission with `ajax_enabled` opt-out, `FormConditionEvaluator`, exact 5-step progressive cooldown (`1m -> 5m -> 10m -> 1h -> 1d` -> `permanently_failed`) with loop-guarded permanent failure alerts, manual cooldown-enforced resend (`429 Retry-After`), Site Transfer `SITE_SCOPED` column declarations, and Admin Import/Export API (`/api/admin/plugins/iikiti-forms/transfer/*`).
- 2026-12-05: Added `plugins/iikiti-marketing-attribution` with consent-aware `localStorage` TTL capture, 19 non-deletable built-in + custom URL parameters, and `AttributionSourceClassifier`.

- 2026-12-04: Added Intranet features across core and `iikiti-sso-oidc`: normalized `user_group_memberships` with manual/SSO provenance (`Version20261206010000`, `UserGroupMembershipService`, `UserGroupMembershipController`, `PermissionChecker` fix & ACL guardrails), Site Intranet Mode (`IntranetSiteConfig`, `SiteIntranetConfigController`, server-side `allowLocalLogin` break-glass `IntranetLocalLoginListener`, hardened `TargetPathStorage`), hierarchical per-section/DAM-folder access control (`section_access_rules*`, `section_effective_access*`, `SectionAccessManager`, `SectionAccessEvaluator`, `SectionAccessController`, `iikiti:access:rebuild-effective`, `SectionAccessPageExtension`, and enforcement across page rendering, `PublicPageRenderController`, `DigitalAssetFileController`, `ObjectsQuerySource`, `PostgreSQLSearchSqlHelper`, and XML Sitemaps), `iikiti-sso-oidc` IdP group-to-`UserGroup` sync & intranet redirect (`Version20261206020000`, `SsoGroupSynchronizer`, `SsoIntranetRedirectProvider`), tenant-scoped Audit-Log filtering & streaming CSV/NDJSON export with SHA-256 manifests (`AuditLogFilter`, `AuditLogExporter`, `AuditLogExportController`, `iikiti:audit:export`), and `docs/intranet.md`.

- 2026-12-04: Added bundled `iikiti-mfa-webauthn` (Passkeys / WebAuthn MFA + passwordless discoverable sign-in with RFC 8176 proofs, clone detection, `webauthn_credentials`, self-service/admin recovery APIs, CLI, and CSP-compliant browser client) and `iikiti-sso-oidc` (Enterprise OIDC + SAML 2.0 SSO with `sso_providers`/`sso_user_identities`/`sso_replay_assertions`, `SecretsApi`-encrypted secrets, PKCE/JWKS/SSRF+intranet allowlist, `cache.app` SAML `InResponseTo` store, JIT provisioning, and reconciled group-to-role mapping) plugins, plus core `LoginOptionProviderInterface`, `MfaFactorContextContributorInterface`, and `AuthPassportAttributes` hooks, `docs/passkeys-webauthn.md`, and `docs/enterprise-sso.md`.
- 2026-12-04: Added bundled `iikiti-webhooks` plugin (Signed Outbound Webhooks) with post-commit `ContentPublishingEvents` (`iikiti.content.{published,unpublished,archived,scheduled}`) + `PostCommitWorkflowActionInterface`, extensible `WebhookEventProviderInterface`, `Version20261205020000` (`webhook_subscriptions`, `webhook_deliveries` with `claimed_until` crash-recovery lease, `webhook_delivery_attempts`), `SecretsApi`-backed dual-secret HMAC-SHA256 Standard Webhooks signing (`WebhookSecretStore`, `WebhookSigner`), SSRF-hardened delivery (`WebhookUrlValidator`, `WebhookHttpDeliverer` via `NoPrivateNetworkHttpClient` + `max_redirects: 0` + 4 KiB cap), dedicated `webhooks` Messenger transport with exponential backoff + jitter and atomic circuit breaker (`DeliverWebhookHandler`), delivery history & dead-letter replay API/UI/CLI (`iikiti:webhooks:{list,test,replay,prune}`), scheduled pruning (`WebhookDeliveryPruneTaskProvider`), `WebhooksTableProvider` (`TableExportPolicy::EXCLUDED`), and `docs/webhooks.md`.
- 2026-12-03: Extended `iikiti-redirects` with Symfony route controller-method targets (`Version20261205020000` adding `action_type`, `target_route`, `controller_params`, opt-out via `options: ['redirect_optout' => true]`, `RedirectControllerTargetRegistry`, `GET /api/admin/plugins/iikiti-redirects/controller-targets`, `ROLE_SITE_MANAGER` RBAC, main-request `_controller` dispatch with route defaults/`_format` and `\A(?:...)\z` validation, `v2` rules cache) and added the global accessible `SearchableSelect` component to `@iikiti/ui`.
- 2026-12-03: Added bundled `iikiti-redirects` plugin (URL Redirect Manager & 404 Monitor) with `PagePathsChangedEvent` core hook in `PagePathManager`, `Version20261205010000` (`redirect_rules` and `redirect_not_found_logs`), pre-page `301`/`302`/`410` exact/prefix/regex matching (`RedirectRequestSubscriber`, `RedirectMatcher`, `RedirectRuleCache`) with authenticated `ROLE_EDITOR` `?edit` bypass, ReDoS/open-redirect/loop guards, automatic 301 creation & chain flattening on Page moves (`PagePathChangedSubscriber`), bounded 404 tracking with LRU eviction and scheduled pruning (`NotFoundMonitorService`, `RedirectNotFoundPruneTaskProvider`), Site Transfer `RedirectsTableProvider`, Admin REST API (`/api/admin/plugins/iikiti-redirects/*`), Svelte 5 `RedirectsManager` UI, CLI (`iikiti:redirects:test`, `iikiti:redirects:prune-404`), and `docs/plugins/redirects.md`.
- 2026-12-03: Added compile-time `TableRegistry` (`TableProviderInterface`, `DynamicTableProviderInterface`, `TableRegistryCompilerPass`, `CoreTableProvider`, `SearchIndexTableProvider`, first-party plugin providers, `TableRegistrationAuditor`, `iikiti:query:tables:check`), strict table allowlist & automatic write audit hooks (`QueryAuditListener`, `withoutAudit()`, `withAuditSummary()`) in `QueryBuilder`, single-pass precompiled regex in `DatabaseTableNameResolver::qualifySql()`, Site Transfer export/import for registered tables (`Version20261204120000` `site_transfer_table_row_map`, `table:<name>` records, global-admin gating, tuple keyset pagination, FK remapping), richer non-`DbObject` audit logging in `AuditSubscriber` + `AuditRecorder::recordTableAction()`, generic Block Editor `RegisteredTableQuerySource` (`source: "table"`), and `iikiti:plugin:make --with=plugin-table` stub.
- 2026-12-03: Added configurable Block Editor editing modes (`collaborative` default vs. `exclusive` single-user lock) across a 3-tier hierarchy (`Application` → `Site` → `Template`/`Page`/`ReusableBlock`) via `EditingMode`, `EditingModeOverride`, `ResolvedEditingMode`, `EditingModeResolver`, `EditingModeSettingsHandler`, and `EditingModeAdminController` (`/api/admin/applications/{id}/editor-mode`, `/api/site/{id}/editor-mode`, `/api/admin/editor-mode/{type}/{id}`).
- 2026-12-03: Added atomic PostgreSQL exclusive block-editor locking (`Version20261204000000` `editor_locks` table, `EditorLockKey`, `EditorLockManager` with monotonic `fencing_token`, `EditorLockAccessPolicy`), `POST /api/editor/room/{type}/{id}/{takeover,leave}`, `423 Locked` write gates on `/api/editor/{save,publish,settings/save,settings/publish}`, and read-only lock banner with authorized takeover in `Editor.svelte`.
- 2026-12-03: Added full real-time multi-user Yjs block-tree CRDT sync (`assets/svelte/editor/yjsTree.js` with deterministic bootstrap, cycle/duplicate/`RootContainerRule` guards, field-level diffing, and `seededFragments` rich-text seeding guard), local-origin `Y.UndoManager` per-user undo/redo, debounced autosave in both modes with Yjs `meta` version broadcast & epoch-aware `409` auto-reconciliation, peer block selection outlines/badges in `BlockView.svelte`, and `selection`/`mode` hardening in `tools/collab-server/server.mjs`.

- 2026-12-01: Hardened and expanded scheduled publishing & unpublishing (`Version20261202010000` with `schedule_claimed_until` lease column and v2 `reschedule` transition on `content_publishing`/`content_publishing_direct`), atomic DBAL lease claiming & DBAL failure backoff in `ScheduledContentProcessor`, shared `ClockInterface` alignment in `ContentPublishingSchedulerGuardPolicy`, standalone `unpublishAt` & scoped `DELETE /schedule?target=all|publish|unpublish`, `POST .../schedule/retry`, `POST /api/content/publishing/bulk/{schedule,cancel-schedule}` with detached-actor recovery, `digital_asset` (`AbstractDigitalAsset`) scheduled publishing with `DigitalAssetAccessPolicy` & `DigitalAssetPublishGuardInterface` enforcement, enriched `{ items, total, filters }` queue API, `assets/svelte/shared/lib/publishingDate.ts` timezone helpers, and `PublishingPanel.svelte` / `EditorialPublishing.svelte` UI fixes & bulk/retry controls.

- 2026-12-01: Added opt-in AI DAM Enrichment Processor plugin (`iikiti-dam-enrichment`) implementing `DigitalAssetProcessorInterface` (`ai_dam_enrichment`) for localized WCAG 2.2 alt text, descriptions, normalized tags, and hybrid OCR (`pdftoppm` + `tesseract` or Vision LLM) with staged `DamEnrichmentProposal` records, durable `dam-enrichment-review` Workflow Task Inbox review, `DigitalAssetPublishGuardInterface` publish gating, `WorkflowInstanceManager` application-scope plugin support, Admin API/UI, and `docs/plugins/dam-enrichment.md`.
- 2026-12-01: Added dev/test-only Plugin Scaffolding CLI (`iikiti:plugin:make`) with `PluginScaffoldNaming`, `PluginScaffoldRequest`, `PluginScaffoldConflictDetector`, `PluginContractStubCatalog` (11 curated contracts), isolated `ScaffoldTemplateRenderer`, pure `PluginScaffoldPlanner`, atomic `ScaffoldWriter`, formatting-preserving `RootWiringUpdater`, shared `PluginManifest::SLUG_PATTERN`/`NAMESPACE_PATTERN` constants, end-to-end smoke tests, and plugin scaffolding docs.
- 2026-11-29: Added `phpstan/phpstan-strict-rules` (v2.1.2) and resolved all strict-rules violations across `src/`, `plugins/`, and `tests/` at PHPStan level 8.
- 2026-11-29: Added `brianium/paratest` (`composer test:parallel:prepare`, `composer test:parallel`), split `phpunit.xml.dist` into `unit` and `integration` suites, added `tools/test/prepare-paratest-dbs.php` and `tests/Support/TestPartitionManager.php` for per-worker DB/cache/partition isolation, and added `Version20261201070000` (site-scoped `content_type_slug_registry`, missing indexes, and registry backfills).
- 2026-11-29: Added `phpstan`, `phpstan:tests`, `psalm`, `cs:check`, and `cs:fix` scripts to `composer.json`.

- 2026-11-29: Added Custom Content Types & Field Schemas UI (`Version20261201060000` with `ContentTypeDefinition` & `CustomContentEntry` `DbObject`s, `LogicalObjectTypeInterface` `ct_<slug>`, `content_type_slug_registry`, `custom_content_route_paths`), `CustomContentEntryValidator` (15 field types, ReDoS protection, 512 KiB cap, `RichTextSanitizer`), `CustomContentTypePropertyDefinitionProvider` + lazy `ObjectPropertyDefinitionRegistry` (`ResetInterface`), `ObjectTypeRule` `ct_<slug>` matching, `PublicContentRouteResolver` custom-route support, `ContentTypeAdminController`, `CustomContentEntryAdminController`, `CustomContentAdminExtension`, `ContentTypes.svelte`, `CustomContentEntries.svelte`, and `docs/custom-content-types.md`.
- 2026-11-29: Added Admin Taxonomies (hierarchical categories & flat tags): `Version20261201050000` (`Taxonomy` & `TaxonomyTerm` `DbObject`s, `taxonomy_slug_registry`, `taxonomy_term_slug_registry`, `object_taxonomy_terms`), `TaxonomyService` (`MAX_DEPTH = 8`, cycle/uniqueness guards), `ObjectsQuerySource` `taxonomy:<slug>` filters (`in`/`descendants_of`), `TaxonomyQueryFieldFunction` (`fn:taxonomy:<slug>`), `TaxonomyTermRule`, `TaxonomyAdminController` (`/api/admin/taxonomies*`, `/api/admin/objects/{id}/terms`), `Taxonomies.svelte`, and `docs/taxonomies.md`.
- 2026-11-29: Added Admin Pages / Content Tree, multi-segment routing, and localized block variants (`Version20261201040000` with `page_parent_id`/`page_path`/`page_position` + `page_route_paths`, `PagePathManager` + `ReservedRoutePrefixRegistry` + `iikiti:pages:rebuild-paths`, `PublicContentRouteResolver` + `ObjectController` `/{path}` + `/api/public/render/by-path`, `PageRepository::findSitemapBatchForSite()` `page_path` support, end-to-end `contentLocale` plumbing in `PageRendering`/`DraftPublishWorkflow`/`EditorStateController`/`Toolbar.svelte`, `PageAdminController`, `Pages.svelte`, and `docs/pages-and-content-tree.md`), plus slash-delimited prefix matching in `PublishedFilterRequestSubscriber`.
- 2026-11-29: Upgraded Admin Templates & Layouts CRUD: `TemplateLayoutCatalog` + `TemplateValidator`, `TemplateAdminController` (`/api/admin/templates/meta`, `/clone`, Sudo-protected `DELETE` with 409/`?force=1`), site/global scoping and ownership fixes in `TemplateProcessor`, `TemplateStateProvider`, `TemplateResolver`, `ShellProcessor`, `ShellStateProvider`, `RuleBuilder.svelte`, custom `Templates.svelte` & `Layouts.svelte` admin screens, `LayoutDialog.svelte` `RuleBuilder` upgrade, and `GenericListPage.svelte` row-click navigation.
- 2026-11-29: Upgraded rich-text editing and real-time collaboration: lazy-loaded Tiptap + Yjs (`RichTextEditor.svelte`, `RichTextControl.svelte`, `collab.js`, `Toolbar.svelte` presence), `tools/collab-server/server.mjs` wired as `collab:serve` with `Sec-WebSocket-Protocol` single-use `jti` HKDF-SHA256 ticket verification (`CollabTicketSigner`), `POST /api/editor/room/{contextType}/{contextId}` + `/heartbeat` (rejecting query tokens), `CollabCspDirectiveContributor`, and dual client/server HTML5 sanitization (`DOMPurify` + `RichTextSanitizer` + `BlockTreeSanitizer` + `|iikiti_sanitize_richtext` in `templates/blocks/text.twig`).
- 2026-11-29: Added Reusable / Synced Blocks & Starter Patterns (`ReusableBlock` `DbObject`, `reusable_block_usages` inverted index + `iikiti:reusable-blocks:rebuild-usage`, `SyncedComponentResolver` & `SyncedComponentTreeValidator` with cycle/depth/expansion guards, `synced_component` block type & `reusable_block_{id}` cache tagging, `ReusableBlockRevisionTarget`, `/_editor/reusable-blocks/{id}`, `/api/editor/reusable-blocks*`, `/api/admin/reusable-blocks*`, editor Save/Insert/Detach UI, Admin `ReusableBlocks` screen, and `docs/reusable-blocks.md`).
- 2026-11-29: Added universal `DbObject` editorial approval workflows (`content_publishing` and `content_publishing_direct`), scheduled publishing/unpublishing, automatic published-state query filtering, plugin workflow recommendations, and HMAC-signed shareable draft preview links: `Version20261129120000` (`is_published`, `publish_state`, `publish_at`, `unpublish_at` on `objects` + `object_lookup`, `content_workflow_policies`, `content_publishing_states`, `content_preview_links`, `workflow_recommendation_states`), `#[PublishableObject]` + `ContentPublishingTypeProviderInterface` (`Page`, `Template`, `Shell`, `Lexeme`, `site_home`, and plugin subtypes), `PublishedContentContext` + `PublishedObjectFilter` + `ObjectRepository` overrides (`filterByPublished`, `publishedAt`, `publishStates`, `accessibleTo`), `ContentObjectAccessGuard` (404 on restricted/draft states), `ContentPublishingManager` + `ContentWorkflowPolicyManager`, `ScheduledContentProcessor` + Symfony Scheduler (`ProcessScheduledContent`) + `ScheduledContentTaskProvider`, `WorkflowRecommendationProviderInterface` + `WorkflowGraphPatcher` + `WorkflowRecommendationManager`, `PreviewLinkSigner`/`Resolver`/`Manager` + `/_preview/{tokenId}` monolith and `PublicPageApiProxy::preview()` split-mode rendering, `/api/content/publishing/*`, `/api/content/previews/*`, `/api/admin/workflows/{content-policies,recommendations}/*` APIs (MCP-exposed), 5 `iikiti:content:*` CLI commands, Block Editor `PublishingPanel` + `PreviewLinksModal`, Admin SPA `EditorialPublishing` + `WorkflowTasks`/`WorkflowDefinitions` enhancements, and `docs/editorial-workflows-and-previews.md`.
- 2026-11-29: Added immutable, append-only content revision history, structured + word-level + sandboxed side-by-side diffing, scoped restore (`both`/`blocks`/`settings`), and two-phase Search & Replace (writing new `replace` revisions, never mutating older ones): `Version20261129100000` (site/quarter-partitioned `content_revisions`, `content_revision_heads`, and PostgreSQL `BEFORE INSERT/UPDATE/DELETE` immutability triggers), `SitePartitionManager` + `SitePartitionedInterface` (generalized from `ObjectPartitionManager` with `iikiti:objects:ensure-partitions` covering both roots), `ContentTargetLock`, `RevisionRecorder` + `RecordingSaveWorkflow` + `EditorSettingsManager` recording, `RevisionTargetRegistry` (`template`, `object`, `site_home`), `RevisionSiteRelocationListener`, `RevisionAuthorRedactor`, `RevisionManager`, `BlockTreeDiffer`, `RevisionPreviewRenderer`, `SearchReplaceService` + `SearchReplaceBatchHandler`, `/api/content/*` controllers (automatically cataloged for MCP), 6 `iikiti:content:*` CLI commands + `content_revision_prune` scheduled task, editor History panel + epoch-versioned rooms (`RoomChannel`) + reload banner, admin `ContentRevisions` & `SearchReplace` screens, and `docs/content-revisions.md`.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-12-01: Updated Composer packages (`api-platform/doctrine-orm`, `api-platform/graphql`, `api-platform/symfony` and their `api-platform/*` dependencies `4.4.10` -> `5.0.9`, removing abandoned `doctrine/common`) and Bun packages (`@lucide/svelte` and `lucide-static` `1.84.0` -> `1.85.0`, `baseline-browser-mapping` `2.11.40` -> `2.11.41`).
- 2026-11-29: Removed `final` from `WorkflowInstanceRepository` for testability, updated `SearchIndexType::Admin` indexing (`PostgreSQLSearchEngine`, `IndexManager`) to include unpublished/draft objects while keeping `Frontend`/`Custom` indexes published-only, skipped DOM output filtering in `OutputParser` for Symfony debug exception responses, and raised `phpunit.xml.dist` `memory_limit` to `1G`.
- 2026-11-29: Delegated `EditorStateController` permission checks to `ContentAccessPolicy`, extracted `BlockContentKeys`, updated `SiteTransferImporter` to record an `import` revision on imported objects, and updated `FrontendConfigProvider` / `EditorRoomController` / `PresenceStore` for epoch-versioned collaboration rooms.

### Removed

- 2026-11-29: Removed Psalm (`vimeo/psalm`, `weirdan/doctrine-psalm-plugin`, `psalm/attributes`, `psalm.xml`, `psalm-baseline.xml`, `tests/Psalm/PsalmConfigCoverageTest.php`, and the `composer psalm` script) in favor of PHPStan.

### Fixed

- 2026-12-04: Resolved all 5 PHPStan level 8 strict-rules errors (`PermissionChecker` redundant `instanceof`, `TargetPathStorage` short ternary and redundant `(string)` cast, and `SsoGroupSynchronizerTest` static `self::createStub()` calls), guarded `WebhookDomainEventSubscriber::onWorkflowCompleted()` against Symfony Workflow `CompletedEvent` collisions on `'workflow.completed'`, removed undefined `csp_nonce()` calls from `templates/login.twig` and `templates/mfa_challenge.twig` (handled automatically by `ResponseHeaderApplicator`), and updated `ContentOptimizationKernelWiringTest` (`section_effective_access` SQLite fixture) and `ScheduledContentProcessorTest` (post-commit `ContentPublishingEvents::UNPUBLISHED` dispatch assertion).
- 2026-12-02: Resolved all 16 PHPStan level 8 errors (`DigitalAssetBulkActionService::execute()` `details` PHPDoc shape, `DamEnrichmentIntegrationTest` `Role` constructor, typed `self::getService()` lookups, and asset ID narrowing, `self::createStub()` calls in `DamEnrichmentReviewPolicyTest` and `EnrichmentPublishGuardTest`, `JSON_THROW_ON_ERROR` in `EnrichmentProvidersTest`, and `extractOcrText()` return type in `HybridOcrServiceTest`) and all 11 PHP CS Fixer violations across `src/`, `plugins/iikiti-dam-enrichment/`, and `tests/`.
- 2026-12-01: Resolved all PHPStan (`phpstan-phpunit` / level 8) and PHP-CS-Fixer errors across `src/` and `tests/` by correcting `SiteGroup::getSiteIds()` / `LocalizedPropertyIndexQuery::queryIds()` PHPDoc types, marking `ResponseHeaderStore::getPolicy()`/`setPolicy()` `@phpstan-impure`, replacing by-reference closure captures in tests with mutable objects/`ArrayObject`, cleaning up redundant `assertInstanceOf` checks, excluding generated `config/reference.php` in `.php-cs-fixer.dist.php`, and normalizing wrapped whitespace in `RotateApplicationKeysCommandTest`.
- 2026-11-29: Fixed strict-type PHPStan and PHPUnit errors: added `bool` to `ObjectProperty::$value`, added `@phpstan-param` and `@return $this` annotations on widened `iikiti\CMS\Query\QueryBuilder` overrides, and extracted `User::getRoleEnums()` so `User::getRoles()` satisfies `UserInterface::getRoles()` covariance.
- 2026-11-29: Guarded `InlineCssFilter::minifySource()` against PHP warnings from `jimbo2150/php-css-typed-om` on `:where()`/`:is()` complex selectors (failing closed to preserve unminified CSS) and removed deprecated `ReflectionProperty::setAccessible(true)` calls in `PageRendering` and `ReusableBlockEditorController`.
- 2026-11-29: Resolved all 538 PHPStan level 8 errors across `src/`, `plugins/`, and `tests/` without weakening `phpstan.neon` or adding a baseline: tightened entity/repository contracts (`ObjectProperty::getName()`/`getId()`, `ObjectRepository`), added explicit null/type/shape guards across plugins, API resources, state processors/providers, search, controllers, block rendering, workflows, profiler collectors, and services, and added `tests/Support/ContainerServiceTrait.php` for typed container lookups in integration tests.
- 2026-11-29: Bound inline literal parameters in `TemplateRepository::findBySiteWithProperties()`, `ObjectRepository::_applyPublishedQueryBuilderOptions()`, `PublishableObjectAccessExtension`, and `ConsentRecordRepository` to prevent `InlineValueException` 500 errors under `iikiti\CMS\ORM\QueryBuilder`.
- 2026-11-29: Remediated multi-facet code review findings across PHPUnit performance (single-process `composer test` reduced from >300s timeout to ~19s; 8-worker ParaTest ~4.3s via `XDEBUG_MODE=off`, `opcache.enable_cli=1`, `disableReboot()`, bcrypt cost 4 in `config/packages/test/security.yaml`, and orphaned partition pruning), localized `Page` editing/revision/render overlay (`PageRendering`, `DraftPublishWorkflow`, `ObjectBlocksRevisionTarget`), site-scoped `ContentTypeDefinition` slugs & `searchable`/`sortable` localized enforcement, `AssetUsageIndexer` & `ReusableBlockUsageIndexer` (`CustomContentEntry`, transactional rebuild, `ReusableBlockService::detachAllUsages()`), `TemplateProcessor` block validation & atomic `TemplateAdminController::deleteTemplate()`, `CustomContentEntryAdminController` pagination/PATCH-merge/non-publishable auto-publish, `TaxonomyService` / `ObjectsQuerySource` / `LocalizedPropertyIndexQuery` (`ne`/`not_in`, site-over-global precedence, `TaxonomyQueryFieldFunction` batch prefetch), `SiteTransferCatalog` / `SiteTransferImporter` parent-first ordering & registry restoration, `tools/collab-server/server.mjs` awareness anti-spoofing/caps/heartbeat/shutdown, Svelte editor/admin UI (`collab.js` `SyncStep2` guard & reconnect, `state.js` coalesced undo/redo & error handling, `GenericListPage`/`api.js` pagination, `RuleBuilder`, `CustomContentEntries`/`ContentTypes`), and hardened JS (`ws` + `jsdom`) and PHP test suites.
- 2026-11-29: Fixed all PHPStan, Psalm, and PHPUnit errors/notices/deprecations across `src/`, `plugins/`, and `tests/`, repaired `psalm.xml` (removed missing `Psalm\SymfonyPsalmPlugin\Plugin`, scoped paths, suppressed `MissingOverrideAttribute`, disabled `findUnusedCode`, generated `psalm-baseline.xml`), and fixed index clamping, repository/cache narrowing, `PresenceStore` types, `RepositoryCacheTest` cleanup, `McpApiRegistryWiringTest` pagination, `DefaultScheduleProviderTest`, `BlockRendererTest`, and `HybridSearchIntegrationTest`.

- 2026-11-29: Fixed Phases 1–6 migrations (`Version20261201010000`, `040000`, `050000`, `060000`) RBAC `default_permissions` keys, `down()` guards/quoting, and backfill ordering; added `LocaleAwareSaveWorkflowInterface` for localized page variants, `TemplateLayoutCatalog` Twig layout verification, transactional/cascade deletes for templates/pages/taxonomies/content types, `DraftPublishWorkflow::load()` unpublished-draft resolution, `PublicContentRouteResolver` root-vs-child fallback isolation, `ObjectsQuerySource` `ct_<slug>` filtering, and `BlockRenderer` per-render recursion accounting.
- 2026-11-29: Fixed Admin SPA `ApiClient` `/api` prefix normalization, `App.svelte` hash/event listener cleanup, `GenericListPage` pagination/row-click wiring, `RuleBuilder` validation/stale-draft reset, Svelte 5 `$state.snapshot` cloning, `CustomContentEntries` create/edit/publish + `RichTextEditor` support, Tiptap v3 Yjs cursor extension + reactive lifecycle in `RichTextEditor.svelte`, `collab.js` race/cleanup guards, and `state.js` undo/redo history alignment.

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.

- 2026-11-29: Hardened multi-site tenant isolation and XSS/DoS defenses across Phases 1–6: cross-site and fail-closed global (`site_id = 0`) guards in `ContentAccessPolicy`, `DraftPublishWorkflow`, `EditorStateController`, `EditorRoomController`, `TemplateResolver`, `PageAdminController`, `TaxonomyAdminController`, and `ReusableBlockAdminController`; MFA/session enforcement in `EditorRoomController` and `IS_AUTHENTICATED_RECENTLY` on `admin_shell_delete`; PHP 8.5 `\Dom\HTMLDocument` rewrite in `RichTextSanitizer` with `|iikiti_sanitize_richtext` restored in `templates/blocks/text.twig`; `CustomContentEntryValidator` reserved-field, localized-richtext, and ReDoS guards; and `tools/collab-server/server.mjs` `COLLAB_ALLOWED_ORIGINS`, rate/size caps, and disconnect awareness cleanup.

- 2026-11-29: Restored unauthenticated/session browser access to `api_public_site_asset_*` routes (`SiteRegistry::populate()` via `RouteContextClassifier::matchesPublicSiteAssetRoute()`, without requiring `X-AUTH-TOKEN` or honoring `X-SITE-HOST`), defaulted `notifier.admin_recipients` to `[]` in `config/packages/notifier.yaml`, hardened `ApiClient::handleReauthenticationRequired()` against `/\...` backslash redirects and origin mismatches, bounded `EntityExists(Site::class)` site IDs to `<= PHP_INT_MAX` to prevent PostgreSQL signed `BIGINT` overflow 500s, and added `semantic_search` to the signed Messenger transport docs in `docs/application-keys.md`.
- 2026-11-29: Wired Symfony 8.2 `AdminRecipientsProviderInterface` into `CheckExpiringDigitalAssetsHandler` (skipping notification dispatch when no admin recipients are configured instead of throwing via `NoRecipient`) and configured global `mailer.headers.From` via `MAILER_FROM_EMAIL` (`no-reply@localhost` fallback) in `config/packages/mailer.yaml` so Symfony Notifier email alerts reuse the global sender automatically.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-11-29: Removed redundant `processOnlyLastMissedRun(false)` call from `DefaultScheduleProvider` (already declared declaratively in `config/packages/scheduler.yaml`).

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.

- 2026-11-28: Hardened Core search & `iikiti-semantic-search` security and runtime correctness: enforced `SiteAccessPolicy` & strict column/field-name allowlists (disabling `Virtual` SQL via API) in `SearchIndexProcessor`/`SearchIndexProvider`, required HTTPS/DNS resolution + HttpClient IP pinning + model identifier validation, enforced `#[IsGranted('IS_AUTHENTICATED_RECENTLY')]` and endpoint-swap key re-entry on `SemanticSearchAdminController`, added `core:rl-public-search` anonymous rate limit, escaped `ts_headline()` XSS via `<mark>` sentinels, excluded private/expired DAM assets and sensitive objects from external embeddings (`embedPrivateAssets` opt-in), fixed Doctrine STI discriminator resolution + post-delete ID snapshotting + DBAL savepoints + `PluginManager` app-scope deactivation, and rebuilt `SemanticSearch.svelte` with `@iikiti/ui` dark-mode/WCAG AA accessibility and `ModalDialog` backfill/prune confirmations.
- 2026-11-28: Enforced global-admin gating (`ROLE_SUPER_ADMIN` / `SiteAccessPolicy`), `Application`-scoped `PluginActivationChecker`, strict HTTP endpoint SSRF validation (HTTPS required outside localhost unless `SEMANTIC_SEARCH_ALLOW_PRIVATE_ENDPOINTS=1`), `SecretsApi` encryption without echoing credentials, fail-closed multi-site isolation (`site_id = -1`, `isEffectivelyPrivate()`), public `allowedTypes`/`SENSITIVE_DENIED_TYPES` clamping, and disabled-by-default opt-in vision captioning across `iikiti-semantic-search` and Core search endpoints.
- 2026-11-28: Hardened review findings across lock isolation, Sudo Mode, logout CSRF, and input validation: isolated `FirewallRateLimiterManager` and `mcp_api` rate-limiter locks from PostgreSQL advisory locks onto `lock.rate_limiter.factory` (`flock` / `LOCK_DSN`, preserving `consumer` runtime compatibility), rotated ephemeral `ApiToken` secrets in `ApiTokenManager::getOrCreateToken()` whenever authentication proofs upgrade, preserved pending `AuthenticationToken` proofs while merging, moved controller `LockFactory` locks post-auth/post-authorization with safe acquired-only release (`SiteTransferController`, `DigitalAssetController`, `FirewallRulePackActivationProcessor`), added `SudoModeGuard`/`#[IsGranted('IS_AUTHENTICATED_RECENTLY')]` to `RoleProcessor` and `DigitalAssetController::signedUrl()`, fixed `templates/admin/layout.twig`/`assets/admin.js` logout CSRF precedence, validated root-relative `reauthUrl` across `ApiClient::request()`/`openStream()`/`uploadDigitalAssetWithProgress()` with API-origin/`siteHost` preservation, guarded `EntityExists(Site::class)` inputs (`PluginConfigurationOperation`, `SiteGroupResource`) against non-numeric PostgreSQL `BIGINT` errors, bound `FirewallAutomationSecretCipher` AEAD associated data to key ID and site context with `DatabaseCacheManager` invalidation on key rotation, added `MESSENGER_SIGNING_SECRET` with `APP_SECRET` fallback, included `externalUri` hash in `ExternalDigitalAsset` signed state tokens, hashed `X-AUTH-TOKEN` for `FirewallFeedbackSubscriber` rate-limit keys, matched `api_public_site_asset_*` in `RouteContextClassifier`, mirrored `Assert\Audio` in `DigitalAssetVersionManager::replace()`, and added `CDN-Cache-Control`/`Vary: X-Forwarded-Proto` in `PublicPageApiProxy::proxyDiscoveryDocument()`.
- 2026-11-28: Hardened stateful authentication and API security for Symfony 8.2: consolidated six pattern-based firewalls into route-level `firewall: 'main'` attributes (`AuthenticationController`, `MfaChallengeController`, `SessionApiTokenController`, `PublicAssetController`, `MultiStepFormController`), enforced CSRF-protected `POST /api/auth/logout` (`target: null` with `LogoutResponseSubscriber` returning `/` redirects for HTML and `204` for JSON), withheld RFC 8176 `AuthenticationMethod` proofs on `AuthenticationToken` until MFA completion and persisted them on `ApiToken` (`api_token_auth_proofs`, `Version20261128050000`), enforced Sudo Mode (`IS_AUTHENTICATED_RECENTLY` via `SudoModeGuard` and `#[IsGranted]`, with `AccessHandler` returning `403 reauthentication_required` for stale API calls and Admin SPA re-authentication redirects), and recorded missing `X-AUTH-TOKEN` reasons via `UnsupportedReasons` in `ApiTokenAuthenticator`.
- 2026-11-28: Migrated `AssetSignedUrlService` to Symfony 8.2's `UriSigner` with comma-separated rotating secrets in `ASSET_SIGNING_SECRET`, `_expiration`/`_hash` query parameters, and checksum/version state binding (loading `$asset` before signature verification in `DigitalAssetFileController::signed()`), and added `FirewallAutomationKeyring` (`XChaCha20-Poly1305` wrapping for HMAC automation secrets with `FirewallAutomationKeyRotator` support in `iikiti:security:keys:rotate`).
- 2026-11-28: Shared the per-request Content Security Policy nonce with `error_handler.error_renderer.html` via `CspNonceProvider` wired in `Kernel::process()` and `ResponseHeaderApplicator`.
- 2026-11-28: Hardened `iikiti-storage-s3` endpoint validation with `ASSET_S3_ALLOW_PRIVATE_ENDPOINTS` (`false` default) blocking loopback, private, link-local, CGNAT, IPv4-mapped IPv6, and private-DNS/virtual-hosted bucket targets against SSRF; restricted `StorageS3AdminController` to global administrators with application-level `PluginActivationChecker` enforcement; enforced `AssetMimeTypeRegistry::isInlineDeliverable()` strictly in `AssetStreamResponseFactory::resolveDisposition()` (downgrading non-inline signed URLs to `attachment`); and enforced `isEffectivelyPrivate()` across `DigitalAssetFileController`, `PublicAssetController`, `HlsDeliveryController`, `AssetRenderResolver`, and `SeoMetadataResolver`.
- 2026-11-28: Added HMAC-SHA256 short-lived signed DAM asset URLs (`AssetSignedUrlService`, `/assets/signed/{publicToken}/{variant}`, `POST /api/admin/assets/{id}/signed-url`), stripped EXIF GPS coordinates by default in `ImageMetadataProcessor`, and excluded HLS `.m3u8`/`.ts` from user uploads in `AvMimeTypeProvider`.
- 2026-11-23: Hardened plugin asset serving (`PublicPluginAssetController`, `PluginAssetController`, `PublicAssetApiProxy`) with strict relative path segment validation and a static asset extension/MIME allowlist.
- 2026-11-23: Hardened `iikiti-embeds` (`EmbedResolver`, `GenericVideoProvider`, `video_embed.twig`, and editor preview components) against non-`http(s)` URL schemes, host suffix spoofing, and unbounded synchronous oEmbed responses.
- 2026-11-23: Bounded and sanitized untrusted inputs in `CspReportController` (16 KB payload limit and field clamping), `SecurityHeaderPolicy::applyCspContributors()`, `UnknownDbObjectClassGenerator`, `DynamicDiscriminatorMapListener`, `CustomCssCompiler`/`PlainCssCompiler`, `PublicPageApiProxy::renderStyles()`, and `PrivacyConfigController` (paired with `#[RequiresPlugin('consent-management')]` and elevated `RequiresPluginSubscriber` priority).

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-11-28: Generalized `PluginManager` (`application`/`both` scopes), `PluginActivationChecker::isActiveForApplication()`, and `DigitalAssetWorkflowManager` (`allSites`) for application-scoped plugins; updated `SearchIndexListener` to track non-secret `ObjectProperty` changes; added `SearchParams` (`mode`, `includeScoreDetails`, `allowedTypes`, `includeAllSites`), `SearchResult` degradation flags, `IndexLifecycleEvent` (`OBJECT_REINDEXED`, `OBJECT_REMOVED`), `SearchService::searchAdminBySlug()`, `ContextAwareAutocompleteInterface`, and `PostgreSQLSearchSqlHelper` shared query/ACL filters; and updated `docs/full-text-search.md`, `docs/core-vs-plugins.md`, and `docs/database-objects.md`.
- 2026-11-28: Migrated package configurations to Symfony 8.2 One Bundle per Component root keys (`asset`, `cache`, `mailer`, `messenger`, `notifier`, `property_info`, `rate_limiter`, `router`, `scheduler`, `translation`, `validation`, `workflow`, `lock`, `http_client`), removed redundant environment overrides, enabled `framework.session.isolate_attributes`, configured `http_client.default_options.max_connect_duration: 3.0`, and added `lint:yaml` (via `opis/json-schema`) and `lint:expressions` composer scripts.
- 2026-11-28: Hardened Messenger configuration (`identity_stamps: true`, `sign: true` on async and `failed` transports using `APP_SECRET`, `cooldown_strategy`, transport priorities, and `messenger.middleware.logging`), adopted `BatchDispatcher` in `BatchManager`, replaced raw PostgreSQL advisory SQL in `BackgroundQueueRunner` with `symfony/lock` (`LockFactory` with DBAL advisory locks), and guarded concurrent asset/transfer/rule-pack mutations with `#[Lock]` and `LockFactory` (`409 Conflict` recovery).
- 2026-11-28: Refactored `FirewallRateLimiterManager` to Symfony 8.2's `RateLimiterBuilder`, converted core event subscribers and serializer normalizers to relative `before:`/`after:` ordering, converted the five Twig helper classes to lazy `#[AsTwigFunction]`/`#[AsTwigFilter]` attribute extensions, added RFC 9213 `CDN-Cache-Control` via `Response::cacheControl('CDN')` on public asset and discovery responses (`AssetStreamResponseFactory`, `PublicDiscoveryController`, `PublicAssetApiProxy`), and updated documentation (`docs/plugin-development.md` "Defining Custom `DbObject` Subtypes", `docs/database-objects.md`, `docs/core-vs-plugins.md`, `docs/mfa-workflow.md`, `docs/application-keys.md`, `docs/security-firewall.md`, and `docs/digital-asset-manager.md`).
- 2026-11-28: Set `minimum-stability` to `stable` in `composer.json` now that Symfony 8.2 (`v8.2.0`) is released.
- 2026-11-28: Upgraded `jimbo2150/css-indexed-dom` to `^2.0` (`2.0.0`) and adopted `IndexedElement`, `ParentNode` element-scoped queries (`PublicPageApiProxy`), variadic `IndexedElement::replaceWith()` fragment splicing (`HtmlFragmentComposer`), nullable `textContent` handling (`InlineCssFilter`, `InlineJavaScriptFilter`), and updated filter/composition tests and docs.
- 2026-11-28: Unified `ASSET_EXPIRY_WARNING_DAYS` across expiration alerts, `licenseStatus=expiring_soon|expiring_or_expired` filters/facets, `license.isExpiringSoon`, and Admin UI badges (exposed as `expiryWarningDays` on `GET /api/admin/assets/sites`), and updated `MigrateAssetStorageCommand` to use `AssetMimeTypeRegistry::isAllowedForInternalStream()` so migrated HLS `.m3u8`/`.ts` variants retain their `Content-Type` on S3-compatible backends.
- 2026-11-28: Upgraded DAM HTTP delivery (`AssetStreamResponseFactory`, `DigitalAssetFileController`, `PublicAssetController`, `PublicAssetApiProxy`) with strong SHA-256 ETags/`304`, immutable `?v=` caching, RFC 9110 `Range`/`206`/`416` and `HEAD` support, and `ASSET_DELIVERY_MODE=proxy|redirect` (CDN/presigned redirects), while delegating `AssetStorage` through pluggable `AssetStorageInterface` backends.
- 2026-11-28: Upgraded `ImageThumbnailProcessor` and `templates/blocks/image.twig` (`AssetRenderResolver`) to generate AVIF/WebP responsive width ladders (`[320, 640, 960, 1280, 1920]`) with focal-point smart cropping and ICC profile preservation (`+profile '!icc,*'`), batch-prefetch block tree assets, and bind `og:image`/`twitter:image` SEO settings to public DAM assets.
- 2026-11-27: Switched the HTML output filter pipeline (`AbstractFilter`, `HtmlFilter`) and HTML response composition (`HtmlFragmentComposer`, `DomHtmlResponse`, `ResponseFragment`, `ControllerResponseComposer`, `PageRendering`, `PublicPageApiProxy`) to share a lazily-indexed `jimbo2150/css-indexed-dom` `IndexedHtmlDocument` wrapper end-to-end, accept `IndexedDocumentFragment` inputs, and parse fragment strings directly via context `innerHTML`.
- 2026-11-26: Primed pending `CurlHttpClient` requests non-blockingly before executing local work in `FiberTaskRunner::runDuring()`, and replaced fixed Wave 2 batch barriers in `PublicPageApiProxy` with a bounded sliding-window Fiber worker pool that starts unblocked `dependsOn` providers eagerly and cancels still-pending siblings immediately on failure.
- 2026-11-23: Switched workflow and Content Optimization activation checks (`DigitalAssetWorkflowManager`, `MfaWorkflowDefinitionResolver`, `WorkflowInteractiveDefinitionResolver`, `WorkflowInstanceManager`, `AnalyticsConnectorRegistry`, `AnalyticsDescriptorResolver`, `ContentOptimizationSettingsController`, `PublicDiscoveryDocumentGenerator`) to `PluginActivationChecker`; moved `HomepageSeoAccessPolicy` into `plugins/iikiti-content-optimization/`.
- 2026-11-23: Returned the generic `icon` block type, `templates/blocks/icon.twig`, and `IconPreview.svelte` to Core while keeping Lucide icon/webfont assets in `plugins/iikiti-icons-lucide/`, made `BlockTypeRegistry` lazy and resettable (`ResetInterface`), and replaced the hardcoded `'forma-2026'` check in `TemplateRenderer::resolveLayoutTemplate()` with dynamic plugin-namespace matching.
- 2026-11-23: Documented in `AGENTS.md` that `vendor/bin/phpunit` and DB-connecting Doctrine commands must be executed outside the sandbox (`BypassSandbox: true`) so integration tests can reach local PostgreSQL (`127.0.0.1:5432`).

### Fixed

- 2026-11-28: Fixed re-review blockers across Admin UI, firewall rate limiting, and semantic search runtime: fixed `SemanticSearch.svelte` `ApiClient.request()` call signatures and double `/api` prefix, conditionalized `<ModalDialog>` mounting, fixed `lockedOn` hybrid index checkbox state, corrected `<PageHeader description=...>`, added inline validation ARIA linkage and scoped `aria-live="polite"`; added missing `'pathRegex' => null` and `HEAD` method coverage on `core:rl-public-search` in `CoreProtectionPolicyDefaults` (with `FirewallRateLimiterManager` null-coalescing guard); prevented `SQLSTATE[HY093]` in `HybridSearchExecutor` (`MODE_SEMANTIC`) by binding `:query` only when `headline` uses `:query`; wrapped `PostgreSQLSearchEngine::reindexObject()` in a savepoint with lazy table-existence DDL; rejected trailing-dot FQDNs in `SemanticSearchConfig::validateAndResolveEndpointUrl()` and scoped env API key fallback/endpoint-swap protection to matching env defaults.
- 2026-11-28: Fixed `PostgreSQLSearchEngine` invalid `o.deleted_at` filtering, DBAL 4 `from()` alias quoting, `COALESCE((%s)::text, '')` on `BIGINT`/`TIMESTAMP` columns, missing-table `TableNotFoundException` handling, and window `total_count` calculation, plus `SiteRegistry::hasCurrent()` initialization guards in `PluginActivationChecker`.
- 2026-11-28: Excluded Symfony Web Profiler and Web Debug Toolbar requests (`/_profiler*`, `/_wdt*`) from `OutputParser` and capped `InlineJavaScriptFilter` source size at 128 KiB (`MAX_MINIFIABLE_BYTES`), preventing fatal memory exhaustion in Peast when opening profiler panels that inline Mermaid (`security` and `workflow`).
- 2026-11-28: Derived browser Svelte runtime subpaths dynamically from `svelte/package.json` exports in `assets/build/build-esm.mjs` (fixing missing `svelte/internal/init-operations` in `public/build/esm/importmap.json`) and added post-build/test verification that every bare specifier in host and plugin ESM bundles is mapped.
- 2026-11-28: Added `AddType text/javascript .mjs` inside `<IfModule mod_mime.c>` in `public/.htaccess` so Apache serves ES module bundles (`public/build/esm/*.mjs`) with a valid JavaScript MIME type.
- 2026-11-28: Fixed `LogicException: Cannot get roles without a site context.` during post-login redirects and site-independent requests (`PUBLIC_PAGE_RENDER_VIA_API=1`, `/admin`, `/login`, `/api/auth/logout`, and dev profiler collection) by guarding `RequestLocaleSubscriber`, exempting API-proxied/site-independent routes in `RouteContextClassifier`/`Initializer`, delegating `HomeController`/`ObjectController` before security lookup when proxied, falling back to default + global roles in `User::getRoles()` without site context, and verifying login-site roles on `CheckRefreshedUserEvent` in `UserSiteContextSubscriber`.
- 2026-11-26: Replaced the PSR-6-reserved `:` character in `ObjectsQuerySource` cache keys (`iikiti_query_*`) so `query` blocks cache and render database results without throwing `InvalidArgumentException`, and resumed settled Promises + re-evaluated `$stopWhen` inside `FiberTaskRunner::executeGroup()` error paths.
- 2026-11-23: Fixed the PostgreSQL `CREATE SEQUENCE` / `nextval()` syntax in `migrations/Version20261114120000.php`.
- 2026-11-23: Tightened `ContentOptimizationPageRenderContributor` consent detection so unrelated `body_before` fragments do not imply `consent-management` banner availability.
- 2026-11-23: Preserved block `widgetClass` and `elementId` on `checkbox`/`radio` previews in `FormFieldPreview.svelte`, moved `cssFormat.test.js` to `tests/js/cssFormat.test.mjs`, added `Version20261123010000.php` to `phpstan.neon`, and updated `docs/core-vs-plugins.md`, `docs/database-objects.md`, and `docs/mfa-workflow.md`.
- 2026-11-23: Wrapped speculative discriminator queries in `DynamicDiscriminatorMapListener` and `PluginManager::syncDiscriminators()` in database savepoints (and parameterized the `slug` lookup) so pre-migration schemas never abort active PostgreSQL transactions (`SQLSTATE[25P02]`).
- 2026-11-23: Updated `McpApiRegistryWiringTest` to assert form endpoints under `iikiti.plugin.iikiti-forms.read_forms.*` after moving `MultiStepFormController` into `plugins/iikiti-forms/`.

### Added
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-05: Added GA4 & GTM Connected Accounts schema diffing/syncing (`connected_account_sync_states`, `ConnectedAccountAnalyticsSyncService`), non-destructive GA4 custom dimension/metric creation and GTM workspace merge, daily drift check (`DailyConnectedAccountSyncTask`, `iikiti:connected-accounts:check-sync`), immediate new-event review alerts (`AnalyticsSchemaChangedEvent`, `AnalyticsSchemaChangeSubscriber`), guided walkthrough & manual fallback instructions, and GTM Container Import JSON (`exportFormatVersion: 2`) export (`/api/admin/connected-accounts/site-links/{linkId}/gtm-export.json`).
- 2026-12-05: Added Core Global Outbound Registry (`outbound_channel_registrations`, `outbound_channel_assignments`, `OutboundChannelRegistrar`, `OutboundChannelProviderInterface`, `iikiti:outbound:sync-registry`, `/api/admin/outbound-registry`).
- 2026-12-05: Extended `iikiti-forms` with multiple conditional confirmations (`form_confirmations`), analytics-safe redirect flushing (`waitUntil` + `sessionStorage` fallback), default fetch/AJAX submission with `ajax_enabled` opt-out, `FormConditionEvaluator`, exact 5-step progressive cooldown (`1m -> 5m -> 10m -> 1h -> 1d` -> `permanently_failed`) with loop-guarded permanent failure alerts, manual cooldown-enforced resend (`429 Retry-After`), Site Transfer `SITE_SCOPED` column declarations, and Admin Import/Export API (`/api/admin/plugins/iikiti-forms/transfer/*`).
- 2026-12-05: Added `plugins/iikiti-marketing-attribution` with consent-aware `localStorage` TTL capture, 19 non-deletable built-in + custom URL parameters, and `AttributionSourceClassifier`.

- 2026-12-04: Added Intranet features across core and `iikiti-sso-oidc`: normalized `user_group_memberships` with manual/SSO provenance (`Version20261206010000`, `UserGroupMembershipService`, `UserGroupMembershipController`, `PermissionChecker` fix & ACL guardrails), Site Intranet Mode (`IntranetSiteConfig`, `SiteIntranetConfigController`, server-side `allowLocalLogin` break-glass `IntranetLocalLoginListener`, hardened `TargetPathStorage`), hierarchical per-section/DAM-folder access control (`section_access_rules*`, `section_effective_access*`, `SectionAccessManager`, `SectionAccessEvaluator`, `SectionAccessController`, `iikiti:access:rebuild-effective`, `SectionAccessPageExtension`, and enforcement across page rendering, `PublicPageRenderController`, `DigitalAssetFileController`, `ObjectsQuerySource`, `PostgreSQLSearchSqlHelper`, and XML Sitemaps), `iikiti-sso-oidc` IdP group-to-`UserGroup` sync & intranet redirect (`Version20261206020000`, `SsoGroupSynchronizer`, `SsoIntranetRedirectProvider`), tenant-scoped Audit-Log filtering & streaming CSV/NDJSON export with SHA-256 manifests (`AuditLogFilter`, `AuditLogExporter`, `AuditLogExportController`, `iikiti:audit:export`), and `docs/intranet.md`.

- 2026-11-28: Added the optional first-party `iikiti-semantic-search` plugin (`plugins/iikiti-semantic-search/`) combining `pgvector` embeddings and PostgreSQL `tsvector` FTS via Reciprocal Rank Fusion (`postgresql_hybrid` engine and `HybridSearchSubscriber` overlay for `admin`), pluggable HTTP embedding providers (`openai`, `ollama`, `gemini`), `QueryEmbeddingCache`, async `semantic_search` Messenger workers (`TextChunker`, `SearchDocumentExtractor`, `EmbedSearchObjectHandler`, `BackfillSearchEmbeddingsHandler`), opt-in `semantic_image_caption` workflow, Core search HTTP API (`/api/search`, `/api/search/autocomplete`, `/api/admin/search/query`), Admin API + CLI commands (`iikiti:search:embeddings:*`) + Svelte 5 `SemanticSearch` settings UI, unit/integration tests, and `docs/semantic-search.md`.
- 2026-11-28: Installed `symfony/lock` (`^8.2`) and `opis/json-schema` (`^2.4`), applied Symfony 8.2 validation constraints (`#[Assert\Cron]` on `BatchSchedule`, `Assert\Audio` on uploaded audio assets, and `#[EntityExists]` on `PluginConfigurationOperation` and `SiteGroupResource`), and added unit and integration coverage using `MessengerAssertionsTrait`, `configure_container`, and `loginUser()` (`Constraints82ValidationTest`, `MessengerBatchDispatchTest`, `SudoModeAndLogoutTest`).
- 2026-11-28: Added consumer-mode HLS API proxying (`PublicAssetApiProxy::hls()` -> `GET|HEAD /api/public/assets/{publicToken}/hls/{segment}`, `api_public_asset_media_av_hls` with `MediaAvRouteContextContributor`), the combined `GET /api/admin/assets/organization` endpoint, and the `expiring_or_expired` license status filter.
- 2026-11-28: Added pluggable DAM storage and MIME contracts (`AssetStorageInterface`, `AssetStorageProviderInterface`, `AssetMimeTypeProviderInterface`, `ObjectLookupViewBuilder`), the first-party `iikiti-storage-s3` plugin (AWS S3, Cloudflare R2, MinIO, GCS S3-interop, `SecretsApi` config API, `FlysystemBridgeStorage`, and `iikiti:asset:migrate-storage`), and the `iikiti-media-av` plugin (FFmpeg/ffprobe metadata, video posters, audio waveforms, and optional HLS transcoding via `media_transcoding`).
- 2026-11-28: Added `ImageMetadataProcessor` (EXIF/IPTC/XMP extraction, dominant color, `BlurHashEncoder`), BCP 47 localized `default_alt`/`default_caption`/`description` properties, the site-scoped Editor Media API (`/api/editor/assets`), and the reusable `type: 'media'` `MediaPickerControl`/`MediaPickerModal` across the Block Editor and admin forms.
- 2026-11-28: Added DAM organization `DbObject` subtypes (`DigitalAssetFolder`, `DigitalAssetCollection`, `DigitalAssetTag` via `/api/admin/assets/{folders,collections,tags}`), faceted search (`DigitalAssetFilterCriteria`), bulk operations (`POST /api/admin/assets/bulk`), and the overhauled Grid/List DAM workspace UI with drag-and-drop multi-file uploads.
- 2026-11-28: Added asset versioning and replace-in-place (`DigitalAssetVersion`, `DigitalAssetVersionManager`, `/replace`, `/versions`, `/rollback`, `/download`), "Where Used" tracking (`DigitalAssetUsage`, `AssetUsageIndexer`, `AssetUsageExtractorInterface`, `iikiti:asset:usage:rebuild`, 409 deletion conflict guard with `?force=1`), SHA-256 duplicate detection (`check-duplicate` and `duplicatePolicy`), and hourly scheduled rights expiration (`CheckExpiringDigitalAssets`, `ASSET_EXPIRY_WARNING_DAYS`).
- 2026-11-28: Documented all 5 DAM enhancement phases in `docs/digital-asset-manager.md`, `docs/database-objects.md`, `docs/plugin-development.md`, `docs/plugins/storage-s3.md`, and `docs/plugins/media-av.md`.
- 2026-11-26: Added three-layer asynchronous rendering pipeline concurrency tests (`ControllableHttpClient`, `LocalBarrierHttpServer`, `ApiWorkerServer`, deterministic interleaving unit tests in `FiberTaskRunnerTest`, `TemplateRendererTest`, `PublicPageApiProxyTest`, and `ControllerResponseComposerTest`, loopback TCP and multi-worker PostgreSQL integration tests in `AsyncHttpConcurrencyIntegrationTest` and `AsyncDatabaseConcurrencyIntegrationTest`, and browser progressive fragment concurrency tests in `tests/js/fragments.test.mjs`).
- 2026-11-22: Documented the Core-vs-Plugins boundary, extension point matrix, activation modes/scopes, and ESM import map architecture in `docs/core-vs-plugins.md`.
- 2026-11-22: Added plugin extensibility contracts across persistence (`#[DbObjectDiscriminator]`, `DbObjectSubtypeProviderInterface`, `UnknownDbObject` proxy fallback), lifecycle (`activation_mode`, `scope`, `#[RequiresPlugin]`, `PluginActivationChecker`, `PluginOwnedAdminExtensionInterface`), routing (`RouteContextContributorInterface`), security/crypto (`SiteAccessPolicy`, `ApplicationKeyRotatorInterface`, `CspDirectiveContributorInterface`, `AuditActionProviderInterface`), rendering/editor (`PageRenderContributorInterface`, `EditorSettingsContextContributorInterface`, `EditorSettingsHandlerInterface`, `FrontendConfigContributorInterface`, `TemplateRenderPrefetchInterface`, `BlockTreeValidatorInterface`, `ResponseFilterInterface`, `CommonBlockFields`, `registerBlockPreview`), icons/CSS (`FontIconSetInterface`, `IconFontStylesheetProviderInterface`, `PluginCustomCssCompilerInterface`, `DelegatingCustomCssCompiler`, `PlainCssCompiler`), and workflows (`FlowProviderInterface`).
- 2026-11-22: Added native ES module Svelte 5 import map builds (`assets/build/build-esm.mjs`, `ImportMapTwigExtension`) and public plugin asset serving (`PublicPluginAssetController` at `/plugin-assets/{slug}/{path}` with Consumer API proxy support).
- 2026-11-22: Extracted first-party monorepo plugins under `plugins/` for CSP reporting (`iikiti-csp-reporting`), MFA factors (`iikiti-mfa-totp`, `iikiti-mfa-email`, `iikiti-mfa-backup-codes`), Lucide icons (`iikiti-icons-lucide`), media/social embeds (`iikiti-embeds`), custom CSS/SCSS (`iikiti-custom-css`), and form blocks/workflows (`iikiti-forms`).
- 2026-11-22: Added `RouteContextClassifier` to centralize route-classification rules shared by `Initializer` and `SiteRegistry`, and `HomepageSeoAccessPolicy` to unify homepage SEO authorization between `PageRendering` and `EditorStateController`.
- 2026-11-22: Added `PageRepository::findSitemapBatchForSite()` keyset-paginated DBAL query and `cache.rendered_fragments` caching for `robots.txt` and `sitemap.xml`, plus `HEAD` support and `Cache-Control: public, max-age=300`.
- 2026-11-22: Added kernel wiring, discovery controller, consent banner, and content optimization editor unit/integration tests.

- 2026-11-15: Link built-in and registered analytics connectors to their validated provider dashboards.
- 2026-11-15: Generate Site-scoped `robots.txt` and `sitemap.xml` with AI crawler directives, canonical hosts, and noindex/X-Robots filtering; proxy them through Consumer mode.
- 2026-11-15: Add a consent-gated browser loader for GA4, Clarity, and registered plugin adapters with validated script descriptors and revocation callbacks.
- 2026-11-15: Emit an inert analytics configuration block for enabled GA4, Clarity, and registered connector strategies only when Consent Management is active.
- 2026-11-15: Render the active Consent Management banner inside the page body for consent-gated integrations, without inline hiding styles.
- 2026-11-15: Default-enabled Content Optimization for existing and new site configurations, with a per-site opt-out.
- 2026-11-15: Added the plugin-extensible analytics connector registry with fixed analytics consent, schema/config validation, safe client descriptors, and validated CSP requirements.
- 2026-11-15: Added an application/site Content Optimization admin screen with inheritance controls, indexing defaults, analytics consent messaging, and CSP guidance.
- 2026-11-15: Added site-scoped Content Optimization activation controls while leaving settings available for reconfiguration when disabled.
- 2026-11-15: Added a deterministic SEO metadata resolver for application, site, and page overrides, including canonical, robots, Open Graph, Twitter, and WebSite/Organization/Breadcrumb structured data.
- 2026-11-15: Added application-default and site-override Content Optimization settings APIs with scoped authorization, inheritance, and strict validation.
- 2026-11-15: Added the bundled iikiti Content Optimization plugin manifest and Symfony bundle.
- 2026-11-15: Added Page and Site-home SEO, robots, Open Graph, and X/Twitter settings with inherited defaults, character guidance, and live search/social previews.
- 2026-11-15: Added backend normalization and validation for page SEO settings, including bounded text fields and safe canonical/social image URLs.
- 2026-11-14: Added the `FIREWALL_ENABLED` environment variable (`firewall_enabled` container parameter, default `true`) to enable or disable the entire application-level request firewall; when `false`, Stage 1, Stage 2 WAF, and feedback subscribers are bypassed, no firewall events are dispatched, the profiler reports the firewall as disabled, and `iikiti:firewall:status` prints the disabled state.
- 2026-11-14: Added an always-visible `Firewall status` (`Enabled` / `Disabled`) metric to `templates/profiler/firewall_section.html.twig` across disabled, not-evaluated, and evaluated request states.
- 2026-11-14: Added the `cache.firewall_ratelimit` cache pool (86400s default lifetime) for rate-limit counters, DoS anomaly counters, and strike counters.
- 2026-11-14: Added the `firewall_ip_bans` operational table and `FirewallIpBan` entity/repository for temporary auto and manual IP/CIDR bans, with `FirewallIpBanProvider` feeding active bans into the compiled IP matcher at priority -1000.
- 2026-11-14: Added the firewall protection policy package (`CoreProtectionPolicyDefaults`, `FirewallProtectionPolicyValidator`, `FirewallProtectionPolicyResolver`, `FirewallProtectionPolicyStore`) for Application and Site rate-limit, L7 DoS, and bot/AI policies with `required`/`default` inheritance.
- 2026-11-14: Added `FirewallRouteClassifier` and `FirewallRateLimiterManager` (sliding window, fixed window, token bucket, subnet/IP/user/token keying, pre-auth and post-auth phases, dry-run simulation) with `FirewallRateLimitDecision` emitting `X-RateLimit-*` and `Retry-After` headers.
- 2026-11-14: Added `FirewallDosGuard` early L7 structural limits (headers, URI, query params, cookies, route-group body caps, unexpected GET/HEAD bodies), `FirewallAnomalyDetector` 4xx storm detection and bounded expensive-route concurrency slots, and `FirewallAutoBanManager` strike accumulation with backoff bans and unban.
- 2026-11-14: Added the `security.firewall.maintenance` scheduled task purging expired bans and IP rules, and the `iikiti:firewall:unban` and `iikiti:firewall:status` commands.
- 2026-11-14: Added `FirewallIpBan` / `FirewallIpBanRepository` / `FirewallIpBanProvider` documentation exception in `docs/database-objects.md` (see migration `Version20261114180000`).
- 2026-11-14: Added the bot/AI catalog (`FirewallBotCatalog`, `FirewallBotDefinition`) covering search engines, AI training and agent crawlers, monitoring, social previews, and malicious scanners.
- 2026-11-14: Added signed bot CIDR feed storage (`FirewallBotCidrFeedStore`, `FirewallBotCidrProviderInterface`) under `var/firewall/bot-cidrs/`, cached in `cache.firewall`.
- 2026-11-14: Added bounded, cached opt-in FCrDNS verification (`FirewallFcrdnsVerifier`, `NativeDnsLookup`) with 3600s positive and 900s negative TTLs in `cache.firewall_ratelimit`.
- 2026-11-14: Added the `FirewallTrustedAutomation` entity and repository for CIDR, header-secret, HMAC, and Ed25519 HTTP-signature automations, with `FirewallAutomationSecretCipher` encrypting HMAC secrets at rest.
- 2026-11-14: Added `FirewallBotVerifier` and `FirewallBotDetector` for spoof-resistant bot identity, impersonation detection, honeypot traps, category and per-bot postures, and `/api/*` challenge-to-block downgrade.
- 2026-11-14: Added the `FirewallChallengeProviderInterface` hook, `FirewallChallengeManager`, and the built-in `CoreProofOfWorkChallengeProvider` interstitial with an IP- and UA-bound `iikiti_fw_clearance` cookie.
- 2026-11-14: Added `POST /_firewall/challenge/verify` (`FirewallChallengeController`) validating signed PoW challenges, expiry, IP and UA binding, and local-only return paths.
- 2026-11-14: Added the Firewall admin screen (`/security/firewall`, `CoreAdminExtension` menu, screen, and `firewall-ip-rules` resource) with a 7-tab Svelte UI (overview & simulator, IP rules, active bans, rate limits, L7 DoS, bots/AI/automations, WAF rules & packs) and global/site scope selection.
- 2026-11-14: Added firewall `ApiClient` methods in `assets/svelte/shared/lib/api.js` covering application/site protection policies, IP rules and import, bans, bot catalog and automations, events, simulation, and WAF policy and rule packs, with `X-SITE-HOST` scoping for site requests, plus `FirewallSiteProtection`/`FirewallIpRule` typings in `assets/svelte/shared/types/index.ts`.

- 2026-11-14: Added IPv4/IPv6 CIDR firewall IP rules (`FirewallIpRule`, `FirewallIpRuleRepository`, `FirewallIpMatcher`) with global required > site > global default precedence, a cached `FirewallIpRuleStore`, the `ip.cidr` WAF condition, SecLang `@ipMatch` on `REMOTE_ADDR`, and the `iikiti:firewall:ip-allow`, `ip-block`, and `ip-list` commands.
- 2026-11-14: Added a data migration from legacy site security header policies to response header rules, retaining legacy settings and replace-all behavior.
- 2026-11-14: Added Bun frontend unit coverage for consent, fragments, readiness, plugins, tours, notifications, events, and layout utilities, with a `bun run test` script.
- 2026-11-14: Added the Consent Management plugin (`plugins/consent-management`) with a Svelte consent banner (necessary/analytics/marketing), consent API (`POST`/`GET /api/privacy/consent`), consent records keyed by user/session in `object_properties`, frontend script blocking until consent, GPC/Do-Not-Track signal auto-selection, geo-targeted legal frameworks, proof-of-consent capture, and `AuditRecorder` audit logging.
- 2026-11-14: Added admin consent log (`/api/admin/privacy/consent-log`) and banner configuration (`/api/admin/privacy/config`) screens behind `ROLE_ADMIN`.
- 2026-11-14: Added `consent-manager` and `consent-banner` webpack entries and the `consent-management.banner` public fragment.
- 2026-11-14: Added documentation under docs/consent-management.md.
- 2026-11-14: Added the two-stage firewall pipeline: `FirewallRequestSubscriber` Stage 1 (IP rules, bot classification, structural DoS, pre-auth rate limits, expensive-route concurrency) runs before body parsing, and Stage 2 WAF evaluation runs unless a verified trusted automation bypasses it.
- 2026-11-14: Added `FirewallFeedbackSubscriber` for post-auth rate limits, `X-RateLimit-*` response headers, 4xx error-storm auto-ban strikes, and concurrency-slot release on terminate.
- 2026-11-14: Added consumer-mode firewall policy resolution: `RemoteFirewallProtectionResolver` and the HMAC-signed `POST /api/internal/firewall/resolve` endpoint (`FirewallResolveController`), selected by `FirewallProtectionPolicyResolverSelector` in consumer runtimes.
- 2026-11-14: Added `FirewallConcurrencySlotResult` so expensive-route slot acquisition distinguishes a cap breach (`exceeded`) from an unavailable counter store (fail-open).
- 2026-11-14: Added bounded Stage-1 outcome metadata (`FirewallSecurityEvent::$stageMetadata`) and a Stage 1 summary table in the firewall profiler panel; raw headers, cookies, and bodies are never captured.
- 2026-11-14: Added the firewall security audit subscriber (`FirewallSecurityAuditSubscriber`) recording `firewall_blocked` / `firewall_throttled` entries for denials and report findings only; clean requests are never recorded and identical (IP, rule, action) events are rate-guarded to one per 60 seconds via `cache.firewall_ratelimit`.
- 2026-11-14: Added Milestone 4a API surface: application (`/api/admin/applications/{applicationId}/firewall/policy`) and site (`/api/site/{siteId}/security/firewall/protection`) protection policy resources, IP rule CRUD with atomic bulk import (`admin_firewall_ip_rules_import`, max 500), active ban list/create/delete, trusted automation CRUD with write-only secrets (`hasSecret` output), bot catalog, bounded firewall events feed, and dry-run simulator endpoints.
- 2026-11-14: Added `FirewallSimulator` dry-run evaluation across IP rules, bot classification, DoS guard, non-consuming rate-limit peek, and WAF rules; simulation never records strikes, bans, audit rows, or security events.
- 2026-11-14: Added `FirewallSiteScope` guard so every `/api/site/{siteId}/...` firewall endpoint rejects a site id that does not match the request-host site with not-found.
- 2026-11-14: Added `firewall_blocked`, `firewall_throttled`, and firewall management audit actions to `AuditLogEntry::ACTIONS`.

### Fixed

- 2026-11-22: Fixed `FiberTaskRunner` infinite loop on unresolved pending Promises, HTTP 4xx/5xx sibling-Fiber cancellation, chained-request starvation in `stream()`, and `FiberHttpClient` deadline clamping (including zero-timeout override).
- 2026-11-22: Fixed missing request `locale` in `TemplateRenderer::renderRevision()` and `RenderedFragmentCache` keys, self-closing `<img ... />` corruption in `PublicPageApiProxy::rewriteAssetUrls()`, context-sensitive HTML5 fragment parsing for table/select parents in `HtmlFragmentComposer`, process-static core filter leakage in `Initializer`/`OutputParser`, and default CSP nonce substitution in `SecurityHeaderPolicy::renderHeaders()`.
- 2026-11-22: Replaced `ts-loader` (incompatible with TypeScript 7's native compiler) with a zero-dependency TypeScript stripping webpack loader (`assets/build/strip-ts-loader.cjs`) and fixed Svelte 5 `state_referenced_locally` warnings in `Tabs.svelte`.
- 2026-11-22: Fixed `Initializer` returning 404 on `/api/admin/applications/{applicationId}/content-optimization/settings` by aligning site-independent route classification with `SiteRegistry`.
- 2026-11-22: Fixed `ContentOptimizationSettings::stripInvalidStoredConnectors()` converting persisted connector maps to arrays (breaking reload) and mishandling partial/corrupt overrides, and fixed `ReferenceError: connectorHasConfiguration is not defined` and hidden `loadError` banner in `ContentOptimization.svelte`.
- 2026-11-22: Fixed Svelte 5 `unmount()` lifecycle crash in `consent-banner.js`, `consent-manager.js` `applyConsent()`/`initialize()` race condition and concurrent banner mount/retry bugs, `ConsentService::getState()` authenticated user lookup, and `ConsentRecordRepository` explicit site filtering.
- 2026-11-22: Fixed WCAG 2.2 AA accessibility issues in `ContentOptimization.svelte`, `SeoPreviewControl.svelte`, `FormField.svelte`, `ToggleInput.svelte`, `ToggleControl.svelte`, `SelectInput.svelte`, `TextControl.svelte`, `TextareaControl.svelte`, and `SettingsSidebar.svelte`.
- 2026-11-22: Fixed `resolveTitleTemplate()` regex replacement token corruption (`$&`/`$1`), 3-part `og:locale` normalization (e.g. `zh-Hans-CN` -> `zh_CN`), optional `PageRendering` Content Optimization constructor parameters, and off-canonical URL exclusion from `sitemap.xml`.
- 2026-11-15: Restrict analytics CSP sources against directive injection, unsafe double-slash paths, broad wildcards, and invalid ports.
- 2026-11-15: Fix consent repository wiring/counting and authenticated user IDs so the active banner fragment renders with Site-aware data.
- 2026-11-15: Fail closed to noindex/nofollow when legacy page SEO settings fail validation instead of breaking public rendering.
- 2026-11-15: Ignore stale/uninstalled connector settings without resetting unrelated SEO, crawler, or sitemap policies.
- 2026-11-15: Keep public page-render, asset, and crawler payload routes out of the MCP API catalog.
- 2026-11-15: Keep editor previews noindex/nofollow even when Content Optimization is disabled for the Site.
- 2026-11-15: Make Consent Management `isAllowed` fail closed until state synchronization completes and only allow categories explicitly granted in current consent.
- 2026-11-15: Keep analytics and marketing scripts blocked independently until their own explicit, current consent is granted.
- 2026-11-15: Rejected secret-like analytics connector fields and host-wide script CSP sources.
- 2026-11-15: Validate Content Optimization SEO fields on editor settings saves while preserving unrelated page settings.
- 2026-11-15: Associated editor field labels with their text, select, textarea, and toggle controls for accessible names.
- 2026-11-14: Enabled `autowire: true` on `FirewallDataCollector` under `when@dev` and `when@test` in `config/services.yaml` so `#[Autowire('%firewall_enabled%')]` injects `FIREWALL_ENABLED` into the Symfony Web Profiler collector instead of falling back to the default `true`.
- 2026-11-14: Fixed `FirewallFeedbackSubscriber::onPostAuthRequest()` to inspect the firewall request context and `SiteRegistry::hasCurrent()` before hydrating the user on site-independent routes, preventing `User::getRoles()` site-context errors on stateful lazy firewalls.
- 2026-11-14: Fixed `FirewallIpRule` and `FirewallTrustedAutomation` nullable property removal in `object_properties`, API Platform `gen_id` serialization on `FirewallSimulateResource` and `FirewallIpRuleImportResource` via dedicated output DTOs, `Post`/`Delete` provider routing on IP rules/bans/automations, `AuditLogEntry` action lengths (`<= 32` chars), and `FirewallBotDetector` finding emission for non-impersonated bot actions.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-11-22: Decoupled Core (`src/`, `assets/`, `templates/`) from `forma-2026`, `consent-management`, `iikiti-content-optimization`, CSP reporting, MFA factor implementations, Lucide icons, media/social embeds, SCSS compilation/CodeMirror CSS editor UI, and form blocks/multi-step workflow UI; removed legacy webpack dependencies (`ts-loader`, `sass`, `sass-loader`, `autoprefixer`, `cash-dom`, `@hotwired/stimulus`, `purgecss-webpack-plugin`, `file-loader`) and dead `TestController`.
- 2026-11-22: Optimized async public page rendering to keep single uncached top-level widgets inline in Wave 1, omit fully-slotted region/shell stubs from manifests, inline pure-static providers (`InlineableFragmentProviderInterface`, including `forma-2026.theme-styles`), skip manifest-only state and redundant API-side DOM parsing during fragment/manifest rendering, and cache short-lived session API tokens (60s TTL, 401 refresh, logout revocation).
- 2026-11-22: Added lazy single-pass `DomHtmlResponse` serialization through `OutputParser`, `cache.app` content-hash caching for `InlineCssFilter`, `InlineJavaScriptFilter`, and `ResponseHeaderStore`, `resolveValidated()` in `ResponseHeaderResolver`, recursive DOM traversal in `HtmlFilter`, and cached eager-loaded property queries in `TemplateRepository`, `SiteRepository`, `ApplicationRepository`, and `ShellRepository`.
- 2026-11-22: Lazily load `analytics-loader.js` only on pages emitting `#iikiti-analytics-config`, upgrade Clarity consent calls to `consentv2`, and forward `X-Forwarded-Proto` from `PublicPageApiProxy` so TLS-terminating Consumer proxies preserve `https://` canonicals via `TRUSTED_PROXIES`.
- 2026-11-22: Restrict page SEO URLs to `https://` or root-relative paths, re-normalize valid legacy page SEO drafts on publish, skip and log malformed/spoofed third-party analytics connectors at boot, and route per-site Content Optimization activation toggles through `PluginLifecycleHandler` with audit recording.
- 2026-11-15: Preserve the Content Optimization settings form after validation/save errors and bind cross-site requests to the selected Site host.
- 2026-11-15: Resolve localized Page/Site titles using the render locale and emit locale-correct HTML language and Open Graph locale metadata.
- 2026-11-15: Bind Content Optimization Site settings and activation routes to the selected X-SITE-HOST while keeping Application settings site-independent.
- 2026-11-15: Include Content Optimization plugin source in PHPStan analysis.
- 2026-11-15: Surface shared Application/Site X-Robots-Tag rules and possible indexing conflicts without creating a separate header policy.
- 2026-11-15: Allow Site Managers to switch explicitly between site-scoped homepage SEO and shared Template settings in the editor.
- 2026-11-15: Store homepage SEO overrides in a Site-scoped editor settings target instead of shared Template settings.
- 2026-11-15: Load the bundled Content Optimization editor settings only on active sites and filter plugin editor UIs by site activation.
- 2026-11-14: Replaced the site security-header API with conditional Application and site response-header policies, including required Application rules and shared X-Robots-Tag support.
- 2026-11-14: Consumer header resolution now forwards only `Accept-Language`, `User-Agent`, and `X-Device`; the internal resolver accepts only hosts listed in `IIKITI_CONSUMER_HOSTS`; resolution failures keep non-success responses intact and return 503 only for successful responses.
- 2026-11-14: Extracted the consent manager into a testable factory while preserving browser initialization, component notifications, and banner-load deduplication.
- 2026-11-14: Inline CSS minification upgraded to CSS Typed OM v1.1.1 with `keepComments` and `ruleCallback`; opaque-rule newlines are stripped so minified output stays compact.
- 2026-11-14: Inline CSS minification now uses the CSS Typed OM parser and minified renderer, which are also available to plugins for stylesheet mutation.
- 2026-11-13: API-render Doctrine statements and timings feed the browser request's native query list and metrics, annotated with page, Twig layout, fragment, and provider context.
- 2026-11-13: Viewport bars use `--theme-bars-*` variables and provide visibility-aware sizing, plugin inspection/change APIs, and compositor-friendly flow collapse.
- 2026-11-13: Core and plugin API routes/functions are cataloged through one authenticated MCP endpoint behind the `api_list`, `api_describe`, and `api_request` tools.
- 2026-11-13: New/default front-end templates use the built-in Forma-2026 plugin layout while preserving saved custom layouts and the legacy generic layout alias.
- 2026-11-13: Core-shipped plugin bundles are discovered from `plugins/` alongside active installed plugins; Forma-2026 is required on every site.
- 2026-11-13: API-backed public-page failures now render themed HTML error pages while retaining the HTTP status and safe `Retry-After`/`Allow` headers.
- 2026-11-13: Consumer page composition now renders named plugin fragments in dependency-aware concurrent batches while preserving complete server-composed pages by default and enabling opt-in progressive browser delivery.
- 2026-11-11: Physical object storage now partitions by site and calendar quarter while retaining global IDs and foreign keys through an identity registry and ORM lookup view.
- 2026-11-11: Declared localized property filters and sorts now use maintained locale-specific projections and ICU indexes instead of JSON value scans.
- 2026-11-11: Expanded application-key documentation with key purposes, rotation triggers, invalidation effects, and operational risks.
- 2026-11-08: Consumer rendering now fans out direct widget fragments and explicitly async descendants, composing them parent-first within the existing batch and page limits; query blocks remain atomic.
- 2026-11-08: Excluded nested public-render API calls from duplicate dev profiles while retaining their timing in the parent request's Fiber/API sections.
- 2026-11-08: Consumer page bootstrap now fetches the API manifest and primary region concurrently, validating matching render revisions before composition.
- 2026-11-08: Added opt-in API-backed public page rendering for API-role development profiles, with transport DNS resolution configurable independently from the API hostname.
- 2026-11-08: Added optional `INTERNAL_API_RESOLVE` routing for consumer API transports in isolated PHP network namespaces while preserving the configured API hostname.
- 2026-11-07: Consumer page rendering now fetches API-issued region and shell fragments concurrently and composes them into one DOM document.
- 2026-11-07: The dynamic firewall now inspects requests before Symfony Security and evaluates site-less API requests with core and active signed rules, while keeping site policies scoped to resolved sites.
- 2026-11-07: Credential submission now uses the stateful `/api/auth/login` firewall and MFA challenge route under `/api/auth/mfa/challenge`, preserving CSRF, shared session context, and the code-enforced MFA proof gate.
- 2026-11-07: Interactive multi-step form handlers now run under stateful `/api/forms/*` routes with site-bound session context.
- 2026-11-07: Search configuration and index-maintenance commands now use user-authenticated API operations with optional site context instead of local database access.
- 2026-11-07: Headless queue ticks now use a dedicated API trigger; Messenger database handlers execute in the bounded API request context.
- 2026-11-07: Plugin CLI commands now use the admin Business API with an explicit user API token and optional site-host context; per-site configuration and legacy config migration run through scoped admin API operations.
- 2026-11-07: Front-end pages now build one DOM document and fill layout, region, shell, CSS, icon, and deferred-embed fragments before the output filter serializes it.
- 2026-11-07: Page rendering now composes rendered HTML fragments into the document DOM, while existing layout string bodies remain supported.
- 2026-11-07: Firewall request evaluation now uses cached compiled rulesets, target/name and exact-value indexes, and write-triggered cache invalidation to avoid per-request ruleset database/file reads and full-rule validation.
- 2026-10-21: Widget styles, classes, and editor metadata now decorate a single rendered root element; redundant wrappers are omitted except for text-only, multi-root, or semantic-container output. Icon display styles now apply to the icon element.
- 2026-10-21: Icon custom CSS in the editor targets the SVG root instead of the full-width preview wrapper.
- 2026-10-21: Editor widget roots mirror public type classes, custom classes, and IDs so ancestor nested selectors style descendant widgets instead of editor selection frames.
- 2026-10-21: Editor custom CSS uses owner-specific stylesheets, allowing widget, template, and page rules to update or clear without a reload.
- 2026-11-14: Routed `CspReportController` rate limiting through the shared `FirewallRateLimiterManager` (rule `core:csp-reports`, 30 requests per 60 seconds per IP) instead of a manual `cache.app` counter; the 429 now also sends `Retry-After`.
- 2026-11-14: Made `api_internal_firewall_resolve`, `firewall_challenge_verify`, and `/api/admin/applications/{id}/firewall` site-independent in `Initializer` and `SiteRegistry`.

### Fixed

- 2026-11-14: Made the consent preferences backdrop a properly labelled button, resolving its Svelte accessibility build warnings.
- 2026-11-13: Database result-cache keys avoid Symfony Cache's reserved characters so enabled repository caching does not fail page requests.
- 2026-11-13: Release the active session lock before exchanging its cookie for an API token, preventing authenticated API-backed pages from timing out with 502 responses.

- 2026-11-13: Corrected PHPStan types and redundant checks in fragment rendering, queue dispatching, and Doctrine mapping tests.
- 2026-11-13: Removed deprecated Doctrine entity namespace aliases and Symfony event-dispatcher service interface references.
- 2026-11-13: Replaced deprecated Doctrine DBAL identifier quoting and ORM association/order mapping declarations.
- 2026-11-11: Set `DB_SCHEMA` explicitly for PHPUnit so integration services use the configured application schema.
- 2026-11-11: Site locale and localized-index resolution now handles sites without an Application association instead of dereferencing a missing property.
- 2026-11-14: Fixed expensive-route concurrency slot refusals being indistinguishable from an unavailable cache; `acquireConcurrencySlot()` now returns `FirewallConcurrencySlotResult`.
- 2026-11-14: `FirewallRequestSubscriber` no longer exits early for site-less consumer public routes in `consumer` mode; Stage 1 (IP, bot, rate limit, DoS) now runs there while Stage 2 WAF stays skipped without a site.
- 2026-11-14: `FirewallResolveController` now resolves the site by request `host` and returns an authoritative `ipMatch` decision; `RemoteFirewallProtectionResolver` sends `host` and `clientIp` and Stage 1 honors a returned `ipMatch` short-circuit.

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.

- 2026-11-22: Authenticated `X-SITE-HOST` override in `SiteRegistry` using verified `ApiToken` or host-matched `GuestApiTokenManager` tokens, closing tenant-host enumeration and unauthorized public render/asset access.
- 2026-11-22: Hardened `ConsentController`/`ConsentService` with HMAC-signed `HttpOnly` anonymous session cookies (`iikiti_consent_sid`) and safe error responses, preventing consent session hijacking/overwrite and internal exception leakage.
- 2026-11-22: Hex-escaped `iikiti-config` JSON in `templates/base/layout.twig` to prevent `<!--<script>` / `</script>` breakout XSS, enforced `AnalyticsConnectorRegistry` bundle namespace ownership and JS prototype key rejection, closed `EditorStateController` `site_home` enumeration oracles, and added DOM-clobbering and IP-literal guards in `analytics-loader.js`.
- 2026-11-13: MCP is disabled by default, requires an authenticated API principal, applies per-user/site rate limits and existing endpoint permissions, and excludes authentication/internal worker routes.

### Added
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-05: Added GA4 & GTM Connected Accounts schema diffing/syncing (`connected_account_sync_states`, `ConnectedAccountAnalyticsSyncService`), non-destructive GA4 custom dimension/metric creation and GTM workspace merge, daily drift check (`DailyConnectedAccountSyncTask`, `iikiti:connected-accounts:check-sync`), immediate new-event review alerts (`AnalyticsSchemaChangedEvent`, `AnalyticsSchemaChangeSubscriber`), guided walkthrough & manual fallback instructions, and GTM Container Import JSON (`exportFormatVersion: 2`) export (`/api/admin/connected-accounts/site-links/{linkId}/gtm-export.json`).
- 2026-12-05: Added Core Global Outbound Registry (`outbound_channel_registrations`, `outbound_channel_assignments`, `OutboundChannelRegistrar`, `OutboundChannelProviderInterface`, `iikiti:outbound:sync-registry`, `/api/admin/outbound-registry`).
- 2026-12-05: Extended `iikiti-forms` with multiple conditional confirmations (`form_confirmations`), analytics-safe redirect flushing (`waitUntil` + `sessionStorage` fallback), default fetch/AJAX submission with `ajax_enabled` opt-out, `FormConditionEvaluator`, exact 5-step progressive cooldown (`1m -> 5m -> 10m -> 1h -> 1d` -> `permanently_failed`) with loop-guarded permanent failure alerts, manual cooldown-enforced resend (`429 Retry-After`), Site Transfer `SITE_SCOPED` column declarations, and Admin Import/Export API (`/api/admin/plugins/iikiti-forms/transfer/*`).
- 2026-12-05: Added `plugins/iikiti-marketing-attribution` with consent-aware `localStorage` TTL capture, 19 non-deletable built-in + custom URL parameters, and `AttributionSourceClassifier`.

- 2026-12-04: Added Intranet features across core and `iikiti-sso-oidc`: normalized `user_group_memberships` with manual/SSO provenance (`Version20261206010000`, `UserGroupMembershipService`, `UserGroupMembershipController`, `PermissionChecker` fix & ACL guardrails), Site Intranet Mode (`IntranetSiteConfig`, `SiteIntranetConfigController`, server-side `allowLocalLogin` break-glass `IntranetLocalLoginListener`, hardened `TargetPathStorage`), hierarchical per-section/DAM-folder access control (`section_access_rules*`, `section_effective_access*`, `SectionAccessManager`, `SectionAccessEvaluator`, `SectionAccessController`, `iikiti:access:rebuild-effective`, `SectionAccessPageExtension`, and enforcement across page rendering, `PublicPageRenderController`, `DigitalAssetFileController`, `ObjectsQuerySource`, `PostgreSQLSearchSqlHelper`, and XML Sitemaps), `iikiti-sso-oidc` IdP group-to-`UserGroup` sync & intranet redirect (`Version20261206020000`, `SsoGroupSynchronizer`, `SsoIntranetRedirectProvider`), tenant-scoped Audit-Log filtering & streaming CSV/NDJSON export with SHA-256 manifests (`AuditLogFilter`, `AuditLogExporter`, `AuditLogExportController`, `iikiti:audit:export`), and `docs/intranet.md`.

- 2026-11-14: Added configurable inline CSS/JavaScript response minifiers with per-site and plugin event overrides plus optional Terser compression/mangling.
- 2026-11-13: Added MCP API discovery, descriptions, pagination, bounded API dispatch, and namespaced plugin function registration.
- 2026-11-13: Added the accessible Forma-2026 built-in theme-only plugin, themed 404/500 and generic error pages, and plugin theme development guidance.
- 2026-11-13: Added secure CLI generators for strength-profiled random passwords and base64-encoded key material.
- 2026-11-13: Plugin manifests can declare semantic action claims/conflicts; plugins can query installed and site-active claims, while explicit conflicts block activation unless an audited admin override is requested.
- 2026-11-13: Plugin install/update use `--plugin-version` to avoid colliding with Symfony Console's global `--version` option.
- 2026-11-13: Added the shared named Fragment API for plugin providers, Twig/page layouts, same-origin JavaScript loading, and Svelte components with lazy client implementation loading.
- 2026-11-11: Added application/site/object/user BCP 47 locales, separate translations and mixed-language property segments, plugin language/index declarations, and regional date/number formatting.
- 2026-11-11: Added dedicated transfer-credential, guest-token, and widget-fragment keys with transactional application-key rotation for persisted ciphertext.
- 2026-11-11: Added an encrypted, site-scoped Secrets API for core and plugin code, with wrapped master-key rotation and secret-property leak protections.
- 2026-11-08: Added per-widget rendered-fragment cache scopes (`none`, site-global, or UserGroup cohort), CMS-write invalidation, a configurable TTL, and block-editor controls.
- 2026-11-07: Added Fiber HTTP and outbound Business API call details under Request / Response -> Request, with credential-sensitive query values redacted.
- 2026-11-07: Added a Web Application Firewall tab inside Symfony's Security profiler panel with bounded, value-free matched-rule diagnostics.
- 2026-11-07: Added a bounded Fiber-capable business API client, user-session token bootstrap, site-bound guest page/asset access, API-backed shell management, and scoped API triggers for schedule, batch, and asset workers; no IP allowlist or generic query endpoint.
- 2026-11-07: Added a JavaScript-style native Fiber Promise API with executor, chaining, combinators, resolver functions, and grouped execution through the existing scheduler.
- 2026-11-07: Added response-composition diagnostics under the Response tab in Symfony's Request / Response profiler panel.
- 2026-11-07: Added opt-in controller response plans for ordered HTML DOM fragments, JSON object/list pieces, and buffered text responses.
- 2026-11-07: Native Fiber task groups multiplex independent social oEmbed and plugin update metadata requests through the existing Symfony HttpClient; added deterministic HTML fragment and JSON object/list composers without new runtime dependencies.
- 2026-11-07: Dynamic request firewall with bounded nested AND/OR rules, site-scoped API policies, `iikiti.security` events, and scheduled signed rule-pack validation/conversion.
- 2026-10-21: Page, Template and widget Custom CSS is syntax-validated, scoped to its target selector, minified, and emitted as a generated page stylesheet.
- 2026-10-20: CSS editors follow the light/dark theme; widgets have responsive, block-scoped Custom CSS under Style > Advanced, with autocomplete providers receiving block context.
- 2026-10-20: General settings now include Name; Advanced includes a syntax-highlighted, formatted Custom CSS editor with plugin autocomplete providers.
- 2026-10-20: Contextual Page/Template Settings sidebar with General and Advanced tabs, plugin tab/patch API, and independently versioned draft/publish persistence.
- 2026-10-18: Durable Messenger batch processing with typed plugin handlers, dependency DAGs, bounded retries, status/events, and reusable polling/SSE progress UI.
- 2026-10-18: Symfony Scheduler as the default pluggable project scheduler, with registered site/global task providers and admin schedule management.
- 2026-10-18: Bounded maintenance runner consumes due schedules and async queues from post-response web ticks or one-shot CLI cron, with lazy opt-out, incremental missed-run catch-up, and deferred non-overlapping occurrences.
- 2026-10-18: Site export/import with type/property selection, tracked upserts, NDJSON manifests, authenticated DAM API downloads, and restricted-asset review issues.
- 2026-10-14: `composer lint:container` script and digital-asset deployment notes (container warmup + `messenger:restart-workers` after deploys; state machine transition reference in `docs/digital-asset-manager.md`).
- 2026-10-14: Symfony 8.2 attribute state machine for aggregate digital-asset processing status (`AssetProcessingStateMachine`, marking `processingStatus`).
- 2026-10-15: Shared Symfony Workflow runtime for interactive session flows and versioned DB graphs, including branching/fork-join, durable subject/context instances, optimistic locking, assigned user/site-role tasks, task inbox, generic workflow APIs, and Svelte definition/task screens.
- 2026-10-15: Site/plugin workflow definition providers, stable policy/action/assignment/subject keys, version synchronization, plugin pause/resume lifecycle, and `iikiti:workflow:sync-definitions` command.
- 2026-10-15: Admin-configurable per-site MFA graphs built from registered factor providers, with a code-enforced proof gate, per-request workflow/policy fingerprint invalidation, and parallel-factor proof-path validation.
- 2026-10-15: Versioned generic workflow definitions/instances, parallel task assignments, and instance history; migrations `Version20261015001000`–`Version20261015005000` provide schema, asset backfill, contract drop, lock defaults, and schema-qualified assignment indexes.
- 2026-10-12: Digital asset manager with protected uploads and HTTPS URI links, per-site access grants, public/private delivery, async extensible image/PDF/text workflows, search indexing and admin CRUD.
- 2026-10-10: Sidebar tabs now organize settings into ordered accordion groups, persist each block's open state per template for one week, and expose group registration plus field group/order metadata to plugins.
- 2026-10-10: Core blocks gain grouped style controls with base and responsive breakpoint editing for layout, size, spacing, typography, background, borders, effects and position.
- 2026-10-10: Added a Button block with safe button/submit types, available in any container.
- 2026-10-10: Added nine native form blocks with accessible rendering and validated form/fieldset hierarchy.
- 2026-10-10: Header "Add block" respects the selection: with a container selected it offers that container's child types, with a non-container selected it inserts a sibling after it, and with nothing selected it targets the region root (`addBlockTarget` in `blockClipboard.js`).
- 2026-10-10: Layers right-click menu (Copy, Paste, Delete) built on a new generic `ContextMenu` component (`assets/svelte/shared/components/ContextMenu.svelte`) that holds no block logic and can be reused elsewhere. Paste works with or without a selection; Delete and Copy apply to the right-clicked block.
- 2026-10-10: Pressing Delete removes the selected block; Backspace is not bound, and the key is ignored while typing in a field or while a dialog is open.
- 2026-10-10: `window.iikiti.editor.blockActions` plugin API (`registerBlockAction`, `unregisterBlockAction`, `patchBlockActions`, `resolveBlockActions`) adds per-block-type or general actions to the Layers right-click menu; core Copy, Paste and Delete use the same registry (`assets/svelte/editor/blockActions.js`, `coreBlockActions.js`). Documented in `docs/js-api.md`.
- 2026-10-10: Rendered blocks carry a per-block class `iikiti-block-id--<id>` derived from the block id, so styles can target one block; ids with unsafe characters get a short hash suffix so distinct ids stay distinct (`BlockRenderer::blockIdClass()`).
- 2026-10-10: Layers rows warn with an icon and tooltip when a user-defined block id is used by more than one block; generated ids never warn.
- 2026-10-10: Pasted copies keep user-defined ids; generated ids are replaced with fresh ones (`assets/svelte/editor/blockClipboard.js`).
- 2026-10-10: Icon block (`icon`): renders one icon on the public site and the editor canvas, with the renderer chosen per block (`svg` inline SVG, or `font` using the Lucide icon font from `lucide-static`, ISC). Markup and glyphs come from the shared icon resolver (`iikiti\CMS\Web\Icon`); unknown names render nothing. Icon is allowed in the default header, main, sidebar, footer and dialog regions.
- 2026-10-10: Lucide icon font is shipped with the build (`build/vendor/lucide-font`) and linked only on pages that use a font icon, or on editor/admin pages. Public loading can be disabled with `ICON_PUBLIC_FONT=false`.
- 2026-10-10: Admin-managed icon sets: `icon_sets` and `icons` tables (migration `Version20261010120000`), an `/api/admin/icon-sets` API (write needs Template write), and icons referenced as `set/name`. Every upload passes a strict allowlist SVG sanitiser (`SvgSanitizer`) that rejects, rather than repairs, unsafe files; rejected uploads are never stored.
- 2026-10-10: Fixed icon names that did not exist in the installed `@lucide/svelte` (`history`, `filter`, `trash-2`) so they render their intended icons instead of the search fallback.
- 2026-10-10: Layers tree collapses and expands: rows whose block type accepts children show a disclosure arrow, a single click toggles children, double-click toggles the whole subtree, and the header icon expands or collapses all containers. Expansion persists per browser.
- 2026-10-10: `Dialog` opt-in state persistence (`persistState`, `getState`, `setState`, `notifyStateChanged`) and a `headerActions` snippet; enabled for the Layers dialog.
- 2026-10-10: Layers menu supports drag-and-drop reordering: drop above/below a row to reorder within its parent, or onto a container's middle band to nest it. Validation reuses the canvas rules (`assets/svelte/editor/layerDrop.js`).
- 2026-10-09: `docs/workflow-examples.md` with interactive flow examples; updated 2026-10-15 for Symfony graph providers, bounded admin form graphs, session markings, and branch/fork/join transitions.
- 2026-10-09: `window.iikiti.loader.loadStyle(url, { strategy })` accepts `async` (low priority, `media="print"` until loaded, does not block layout), `onload` (after DOM ready) and `interaction` (after first pointer or key event); default `complete` is unchanged. Plugins can set `cssStrategy`.
- 2026-10-09: `window.iikiti.whenReady(name)` readiness API (`assets/js/iikiti/ready.js`): resolves for each component (`components`, `bars`, `theme`, `notifications`, `plugins`, `tour`, `editor.sidebar`) including when it became ready earlier; `whenReady('iikiti:ready')` resolves once all base components are ready. Unregistered names stay pending with no built-in timeout.
- 2026-10-09: `docs/js-api.md` reference for every public `window.iikiti` member, with stability tags and the verified `#iikiti-config` keys; linked from `plugin-development.md` and `front-end-ui-standard.md`.
- 2026-10-08: `iikiti\CMS\Value\TimeZone` value object: validated IANA identifier that yields an `IntlTimeZone` when `intl` is loaded, otherwise a `DateTimeZone`. Stored as text; reusable for any zone, not only users.
- 2026-10-08: Users can save an IANA time zone (`POST /api/user/timezone`, stored in preferences as `timezone`, validated by `User::setTimeZone()`). The admin bootstrap (`data-time-zone`) and front-end config (`timezone`) carry it, and `userTimeZone()` uses it before the browser's zone.
- 2026-10-08: `DateTime` admin component and `formatDateTime()` (`assets/js/iikiti/time/temporal.js`) show ISO instants in the user's time zone with a definer-chosen `kind` (`date`/`time`/`datetime`) and `style`; `@js-temporal/polyfill` is loaded on demand only when native `Temporal` is missing.
- 2026-10-08: `iikiti.loader.loadIf(probe, { url, read, strategy? })` resolves to the native value when `probe()` returns one, otherwise loads the polyfill once and resolves to `read()`; concurrent callers share one load.
- 2026-10-08: `PluginAuditRecorder` and `PluginEvent::recordChange()` so plugin lifecycle listeners attribute audit changes to the plugin slug and version; plugin install/enable/disable/update/remove transitions are recorded automatically (`PluginLifecycleHandler`).
- 2026-10-08: Audit log now records human-readable top-level events (`summary`) with technical sub-events (`parent_id`); one event per request or CLI command, stored only when it changed something (`AuditContext`, `AuditRequestListener`, migration `Version20261008130000`).
- 2026-10-08: `AuditRecorder` public API for plugins and core code; every recorded change requires a non-empty summary (`docs/plugin-api.md`).
- 2026-10-08: Login and logout are audited as their own top-level events; API token creation during login is a sub-event (`SecurityAuditSubscriber`).
- 2026-10-08: Audit entries store the initiator's `username_snapshot`; the viewer resolves the live username and falls back to the snapshot.
- 2026-10-08: Audit Log admin screen rows show the human summary and user; clicking a row opens a detail dialog with the initiator (id and username), time, action and all sub-event steps.
- 2026-10-08: Session-authenticated shell endpoints `/admin/layouts/shells` (`LayoutController`,
  CSRF on writes) for the editor Layout dialog. The token-only `/api/admin/shells` stays for
  external management.
- 2026-10-08: Global layout shells as a new `Shell` object type (`src/Entity/Object/Shell.php`),
  with admin API `/api/admin/shells` (`ShellResource`, `ShellProcessor`, `ShellStateProvider`)
  and a Layouts admin screen. Shells are validated on save by `ShellValidator` (container-only
  root blocks, registered display rules, known role).
- 2026-10-08: Editor Layout toolbar button and `LayoutDialog` to list shells by role and add,
  edit, enable or delete them.
- 2026-10-08: Editor UI text is at least 1rem (16px): sub-16px `font-size` rules in editor components raised, and `editor.css` sets a `max(1rem, 1em)` floor on editor roots and text-bearing controls.
- 2026-10-08: Editor controls enlarged for easier use (toolbar 40px, canvas add/context buttons 36px, sidebar rows 36px). On coarse pointers or no-hover devices, interactive editor controls use a 48px minimum touch target (`editor.css`).
- 2026-10-08: Before/after insert plus buttons on hovered blocks are centred horizontally (`left: 50%`) and sit fully outside the block: "before" above the top edge, "after" below the bottom edge. Invisible 40px hover zones above and below each block keep the buttons reachable when the pointer moves onto them.
- 2026-10-08: Child-accepting blocks (container, query, heading) render a dashed "Add child" slot in
  the editor canvas so children can be added without the hidden block context menu.

### Fixed

- 2026-11-07: Prevented the database-owning API runtime from self-HTTP proxying homepage and asset requests, avoiding single-worker gateway failures while consumers remain remote.
- 2026-11-07: Fixed PHPStan iterable types, narrowed response handling, unused site-registry constructor dependencies, and private static initialization access in the API boundary.
- 2026-11-07: Fixed PHPStan findings in editor settings target checks and their tests.
- 2026-10-21: Publishing saves dirty block trees first and synchronizes the editor draft version, preventing the next save from conflicting.
- 2026-10-21: Settings publish removes the draft property instead of writing a prohibited null value.
- 2026-10-21: Widget Custom CSS now scopes to stable block-id selectors during editor hydration, so saved CSS reapplies after reload.
- 2026-10-21: The Custom CSS editor toolbar and frame now follow the active light/dark panel palette.
- 2026-10-20: Selecting a block from the canvas or Layers menu returns the sidebar from Page/Template Settings to that block's settings.

- 2026-10-17: JSON property containment casts stored JSON and search values to PostgreSQL JSONB before applying `@>`.
- 2026-10-17: Made legacy schema migrations tolerate an existing objects primary key and use valid empty JSON defaults for roles.
- 2026-10-15: DB session workflow templates posted branch transitions to the wrong route/session for `/forms/db/{workflow}` flows; the controller now passes its route name/key into the rendered form (Twig + Svelte overlay).
- 2026-10-15: Digital-asset processing failures no longer lose the aggregate failed status on detached entities: the workflow failure path reloads the instance/asset before bookkeeping after a rollback.
- 2026-10-15: The workflow API reports stale concurrent updates as documented 409 responses (`Doctrine\ORM\OptimisticLockException`) instead of 500.
- 2026-10-14: Admin SPA parses JSON-LD API responses: the shared `ApiClient` now detects any `…json` content type (e.g. `application/ld+json` for `/api/admin/menu` and `/api/admin/screens`), so the sidebar and registered screens load again instead of showing "Page Not Found" (`assets/svelte/shared/lib/api.js`).
- 2026-10-10: Symfony `cache:clear` raises the CLI memory limit to 512M during cache rebuilds.
- 2026-10-10: Layers drop zones inside containers work: the nesting check treats an empty `allowedChildTypes` as "any child" (matching the canvas and the server schema), so dropping a block into a container's middle band is accepted (`layerDrop.js` `parentAllowsType`).
- 2026-10-10: Leaf rows in the Layers panel split just below the midline (60%), so dropping on a row's label reorders upwards instead of landing on a no-op "below" zone (`layerDrop.js` `resolveDropZone`).
- 2026-10-10: The Layers panel reopens in the state it was left in: its open state is persisted to `localStorage` (`iikiti.editor.layers.open`) (`state.js`).
- 2026-10-10: Layers rows can be dragged: the row label is no longer a `<button>`, since a press on a button is a click and never starts a native drag (`LayerMenu.svelte`).
- 2026-10-10: Layers drag-and-drop reorders and nests blocks reliably: the drop indicator no longer clears when the pointer moves into a nested child row (`LayerMenu.svelte`), and `insertNode` no longer mutates the source tree, so undo history snapshots stay intact.
- 2026-10-08: Block query with a non-empty object type no longer fails in DQL: the filter uses `INSTANCE OF` on the discriminator instead of the unmapped `o.type` field.
- 2026-10-08: PHPStan reports no errors: removed redundant `array_values`/`is_array` checks, added missing iterable generics, dropped a stale ignore pattern, and widened the `SaveWorkflowInterface::save()` return type to include the validation-failure shape.
- 2026-10-08: PHPUnit suite no longer exhausts memory: the PostgreSQL search engine test uses a real platform instance instead of a doubled class; the always-true TimeZone assertion now checks the concrete zone class for the runtime; `phpunit.xml.dist` sets `memory_limit` to 512M to remove intermittent fatals.
- 2026-10-08: Caching strategies and cache manager accept `AbstractQuery` instead of the concrete `Query`, so tests can double the abstract type.
- 2026-10-08: Audit log no longer records plain navigation: GET/HEAD/OPTIONS requests open no event; state-changing requests and login/logout are unchanged.
- 2026-10-08: Audit entry detail page has padding and renders the timestamp through `DateTime`.
- 2026-10-08: Logout raised "A new entity was found through the relationship AuditLogEntry#parent": sub-events are now persisted only after their parent, and the parent is persisted first on close.
- 2026-10-08: Login/logout recorded a generic `request` parent with the named event nested inside it; the named event now replaces the generic request event, keeping buffered changes.
- 2026-10-08: Audit entries recorded without a summary log a warning naming the responsible caller and use a generated fallback; create/update entries from the Doctrine subscriber now carry real summaries.
- 2026-10-08: Audit log entries were no longer written as `created`/`deleted` rows without context for ObjectProperty deletions; deletions now include the property name and value.
- 2026-10-08: `Tooltip.svelte` renders its tip through a `document.body` portal so editor header tooltips no longer appear beneath the settings sidebar.
- 2026-10-08: `Tooltip.svelte` accepts a `zIndex` prop (default `--iikiti-z-tooltip`) so the stacking order can be overridden per instance.
- 2026-10-08: `FullTextSearch::postPersist` now accepts `(entity, args)` as Doctrine calls it; every
  `DbObject` persist previously threw a TypeError.
- 2026-10-08: `DbObject` gains `setSite`, `setCreatorId` and `setCreatedDate`; new objects set their
  NOT NULL owner and creation date.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-10-21: Invalid Custom CSS is omitted from rendered stylesheets and the editor warns with a CSS syntax documentation link.

- 2026-10-20: The Page/Template Advanced settings accordion is labeled Style instead of General.

- 2026-10-17: DbObject stores global/no-site scope as scalar `site_id = 0`; API tokens and managed icons now use the `objects` hierarchy, with standalone entity/repository exceptions documented in `docs/database-objects.md`.
- 2026-10-14: Interactive workflows now apply Symfony Workflow graph transitions with session-persisted multi-place markings; legacy linear step providers remain compatible, graph providers add branching/fork/join with bounded automatic joins, and forward step jumps are refused. Dynamic form definitions now use bounded field/type/option allowlists.
- 2026-10-15: Digital-asset processor rules and per-asset runs now use generic versioned workflow definitions/instances; the aggregate `asset_processing` attribute machine remains. Backfill preserves processor keys/options/conditions, order, marking, attempts and errors; asset detail responses expose `workflowInstances`.
- 2026-10-15: Generic workflow task forms validate server-side through Symfony Forms; globally unique transition names prevent parallel requests from accidentally applying multiple arcs, and only system-marked automatic transitions can auto-join.
- 2026-10-15: Admin navigation/screens are permission-filtered so site managers can access the workflow studio/inbox without exposing global-admin screens; site-owned definitions are scoped, while shared/plugin definitions must be forked to edit.
- 2026-10-10: Pointer-target tracking switches the active hover to the block under the pointer and schedules the owning ancestor when leaving a descendant for its content.
- 2026-10-10: Editor canvas block rendering is split into focused components; hover activates after 140ms only when no descendant is hovered, hovered ancestors get subdued dashed clearance, and before/after buttons translate by -100%/+100%.
- 2026-10-10: Editor canvas hides selection chrome and child-add slots while idle, reveals controls only for the active block, uses one insertion control per sibling gap, and keeps region add controls hidden until hovered or focused.
- 2026-10-10: Block reordering is drag-and-drop only: the Move up and Move down actions were removed with the hover toolbar, and reordering uses the Layers drop targets.
- 2026-10-08: `loadIf` now takes a probe and polyfill spec and resolves to the value (native or polyfill reference) instead of a boolean; the boolean/expression-string condition form and `resolveCondition` are removed. `ensureTemporal()` uses it.
- 2026-10-08: Shared Svelte components, lib and types moved from `assets/svelte/admin/` to `assets/svelte/shared/` (`components`, `lib`, `types`) so the admin, editor and front-end use one set; aliases `$components`, `$lib`, `$types`, `$iikiti` and `@iikiti/ui` (formerly `@iikiti/admin`, kept as an alias) point there. `$routes` stays admin-only.
- 2026-10-08: `AuditLogger` writes sub-events under the open request event; `AuditSubscriber` records ObjectProperty deletions with name/value and readable summaries.
- 2026-10-08: `ApiTokenManager` records only real API token creation and expired-token removal as audit sub-events (not every page load).
- 2026-10-08: Z-index standard: the `--iikiti-z-*` scale in `ui.css` is now banded (content 0-99, editor 100-499, shell 500-999, chrome 1000-1999, overlay 2000-4999; debug 9000+ reserved). Editor, shell, tour and admin components use tokens instead of raw integers, and `assets/js/iikiti/chrome/layers.js` exposes `layerValue()` for JS. The editor settings side panel moves from the chrome band to the editor-panel band.
- 2026-10-08: Header, footer, sidebars and dialogs are now shells (`Template::getShells`)
  rendered per role only when a shell's display rules match (`ShellResolver`, reusing the
  `iikiti.cms.template_rule` registry). Empty shell roles emit no markup. Only `main` is a
  fixed region.
- 2026-10-08: Empty main content region shows a dashed box with a centered "+" that opens
  the add-block dialog; empty non-main regions no longer show placeholder text.
- 2026-10-08: Only `container` blocks may sit at the root of a region. Enforced on
  save (`RootContainerRule` → `DraftPublishWorkflow::save` returns a violation
  error), public rendering (`BlockRenderer::renderTree` skips root non-containers),
  and the editor (`addBlock`/`moveBlock` in `state.js` and the Add block dialog
  offer only Container at root).

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.

- 2026-11-07: Session API tokens are issued only for fully authenticated sessions, pending MFA proxy tokens are denied, legacy unversioned API tokens are revoked, and auth responses no longer serialize submitted passwords.
- 2026-10-15: MFA graph form places may no longer declare field names colliding with security-reserved context keys (`user_id`, `mfa_*`, `*_verified`, `*_used`, or any registered factor proof key) — a checked form field can no longer satisfy the proof gate without factor verification; enforced in the graph compiler at publish and runtime.
- 2026-10-15: MFA graph topology cannot authenticate by itself: required proof keys are validated against the current user policy at every terminal path and again before token authentication; factor availability, version and policy changes invalidate in-flight challenges; backup codes are consumed only after an accepted transition.
- 2026-10-15: DB workflow definitions accept only bounded JSON graph/form data and registered policy/action/subject/assignment/factor keys; no DB text is evaluated as PHP or arbitrary FormType/service classes. Workflow transitions are guarded by site scope and optimistic locking.
- 2026-10-12: Uploaded asset files are stored outside the public root and delivered only after site-grant and visibility checks; private assets require authentication, and administrators may manage only grants for sites they administer.
- 2026-10-10: Block style properties and values are validated before public inline/media CSS output, preventing saved style data from injecting declarations or markup.

### Removed

- 2026-10-15: Removed `/api/admin/asset-workflows`, the `workflowRuns` asset-detail response, Doctrine `AssetWorkflowDefinition`/`AssetWorkflowRun` entities/repository, and `AssetRunStateMachine`; the generic workflow APIs/instances replace them. `AssetWorkflowDefinition` remains only as a non-persisted processor-plugin context DTO to preserve the processor extension signature.
- 2026-10-15: Removed raw `steps` query-JSON workflow definitions and `DynamicFormStepProvider`; persisted `mode: session` graph definitions now run at `/forms/db/{workflowKey}` with a user/site/version-bound session marking.
- 2026-10-10: Block hover toolbar removed from the editor canvas: the ✏ "Select block" and ⋮ "More actions" buttons and their menu (Add child, Move up, Move down, Delete). Insert "+" buttons and the dashed child slot remain; Delete and reordering moved to the Layers menu and the Delete key.
- 2026-10-08: Migration `Version20261008120000` converts existing non-main region blocks into
  global shells (sites/creators are copied from the template; templates lacking them are skipped).
- 2026-10-08: Cleared all stored block trees (`blocks`, `blocks_draft`) via
  migration `Version20261008000000` so regions render empty.

### Added
- 2026-12-13: Added per-plugin PHP (Composer) and JS (Bun/npm) dependency management: `composer_require` & `npm_require` in `PluginManifest`, strict package/semver/trust validation in `PluginValidator`, isolated `PluginComposerManager` (`cms/extensions/vendor/` with root `installed.json` `replace` reconciliation) and `PluginNpmManager` (`cms/extensions/node_modules/` with pinned `registry.npmjs.org` + `--ignore-scripts`) with pre-flush activation projection, multi-site reference counting, automatic pruning on deactivation/removal, `Kernel` warm-boot autoloading, `assets/build/build-esm.mjs` resolution, `iikiti:plugin:sync-packages` CLI, `.gitignore` updates, and migration of `paypal/paypal-server-sdk`, `adyen/php-api-library`, and `square/square` out of root `composer.json` into their respective gateway plugins.
- 2026-12-13: Added E-Commerce Retention & Payment Suite: shared extension points (`CheckoutTenderInterface`, `ProductJsonLdContributorInterface`, `StockAvailabilityChangedEvent`, `InventoryAdjustmentService`, `PaymentGatewayRegistry`, `WebhookEventNormalizerInterface`/`NormalizedWebhookBatch`, `GatewayCredentialResolver`, `ProductJsonLdBuilder`, and `CheckoutOrchestrator` + tender pipeline wiring in `StorefrontCheckoutController::placeOrder()` / `OrderModificationService::selfCancel()`) plus 7 modular companion plugins: `iikiti-ecommerce-abandoned-cart` (consent-gated Messenger reminder sequences, single-use coupons, scanner-safe RFC 8058 unsubscribe), `iikiti-ecommerce-gift-cards` (advisory-locked ledger-backed gift cards & store credit tenders), `iikiti-ecommerce-reviews` (`iikiti-comments` moderation + `OrderOwnershipVerifier` + `AggregateRating` JSON-LD), `iikiti-ecommerce-wishlists` (wishlists + restock alerts on `StockAvailabilityChangedEvent`), `iikiti-ecommerce-paypal` (`paypal/paypal-server-sdk`), `iikiti-ecommerce-adyen` (`adyen/php-api-library`), and `iikiti-ecommerce-square` (`square/square`).
- 2026-12-05: Added GA4 & GTM Connected Accounts schema diffing/syncing (`connected_account_sync_states`, `ConnectedAccountAnalyticsSyncService`), non-destructive GA4 custom dimension/metric creation and GTM workspace merge, daily drift check (`DailyConnectedAccountSyncTask`, `iikiti:connected-accounts:check-sync`), immediate new-event review alerts (`AnalyticsSchemaChangedEvent`, `AnalyticsSchemaChangeSubscriber`), guided walkthrough & manual fallback instructions, and GTM Container Import JSON (`exportFormatVersion: 2`) export (`/api/admin/connected-accounts/site-links/{linkId}/gtm-export.json`).
- 2026-12-05: Added Core Global Outbound Registry (`outbound_channel_registrations`, `outbound_channel_assignments`, `OutboundChannelRegistrar`, `OutboundChannelProviderInterface`, `iikiti:outbound:sync-registry`, `/api/admin/outbound-registry`).
- 2026-12-05: Extended `iikiti-forms` with multiple conditional confirmations (`form_confirmations`), analytics-safe redirect flushing (`waitUntil` + `sessionStorage` fallback), default fetch/AJAX submission with `ajax_enabled` opt-out, `FormConditionEvaluator`, exact 5-step progressive cooldown (`1m -> 5m -> 10m -> 1h -> 1d` -> `permanently_failed`) with loop-guarded permanent failure alerts, manual cooldown-enforced resend (`429 Retry-After`), Site Transfer `SITE_SCOPED` column declarations, and Admin Import/Export API (`/api/admin/plugins/iikiti-forms/transfer/*`).
- 2026-12-05: Added `plugins/iikiti-marketing-attribution` with consent-aware `localStorage` TTL capture, 19 non-deletable built-in + custom URL parameters, and `AttributionSourceClassifier`.

- 2026-12-04: Added Intranet features across core and `iikiti-sso-oidc`: normalized `user_group_memberships` with manual/SSO provenance (`Version20261206010000`, `UserGroupMembershipService`, `UserGroupMembershipController`, `PermissionChecker` fix & ACL guardrails), Site Intranet Mode (`IntranetSiteConfig`, `SiteIntranetConfigController`, server-side `allowLocalLogin` break-glass `IntranetLocalLoginListener`, hardened `TargetPathStorage`), hierarchical per-section/DAM-folder access control (`section_access_rules*`, `section_effective_access*`, `SectionAccessManager`, `SectionAccessEvaluator`, `SectionAccessController`, `iikiti:access:rebuild-effective`, `SectionAccessPageExtension`, and enforcement across page rendering, `PublicPageRenderController`, `DigitalAssetFileController`, `ObjectsQuerySource`, `PostgreSQLSearchSqlHelper`, and XML Sitemaps), `iikiti-sso-oidc` IdP group-to-`UserGroup` sync & intranet redirect (`Version20261206020000`, `SsoGroupSynchronizer`, `SsoIntranetRedirectProvider`), tenant-scoped Audit-Log filtering & streaming CSV/NDJSON export with SHA-256 manifests (`AuditLogFilter`, `AuditLogExporter`, `AuditLogExportController`, `iikiti:audit:export`), and `docs/intranet.md`.

- 2026-10-07: Circular "+" insertion buttons before and after every block in
  the editor canvas (revealed on hover/tap, compact variant inside headings);
  each opens the shared Add block dialog at that exact gap.
- 2026-10-07: Shared modal "Add block" dialog (`AddBlockDialog.svelte`) with
  search and category grouping, replacing the anchored `BlockPalette` popover
  for every entry point: canvas pluses, the new toolbar "+" (appends to the
  active region end), the region-level add button, and "Add child…" (now shown
  for any block whose type accepts children, filtered to its allowed child
  types). Inserting selects the new block.
- 2026-10-07: `inline_text` core block type — a basic text node optionally
  wrapped in a non-block element (`span|em|strong|b|u|i|small|code|mark`,
  allowlist-enforced server-side) — and the `heading` block reworked into a
  header container that accepts only `inline_text` children (no wysiwyg).
  `BlockType` gained a `wrapperTag` (inline types render as `span` so markup
  stays valid inside `<h2>`…).
- 2026-10-07: Query blocks are per-result templates: the renderer executes the
  query and renders the stored child list once per result row, exposing the row
  to templates as `item`; `query.twig` falls back to running the query itself
  for standalone renders. The canvas preview shows children once with a
  "repeats per result" hint.
- 2026-10-07: Dynamic field bindings: each block carries optional `bindings`
  (`<fieldKey> → <spec>`, hydrated via `data-block-bindings`), resolved per
  query result by `QueryFieldCatalog` (whitelisted columns, whitelisted/
  arbitrary object properties, related-entity scalar fields, plugin functions);
  resolved values are markup-stripped before templates escape them.
- 2026-10-07: Sidebar field decorator API
  (`window.iikiti.editor.sidebar.registerFieldDecorator`) with a core
  "query binding" decorator: a database icon in the corner of any sidebar field
  (hover reveal, long-press on touch) opening a picker of mappable fields
  served by the new `GET /api/editor/query-fields` endpoint.
- 2026-10-07: `QueryFieldFunctionInterface` (`iikiti.cms.query_field` tag) for
  plugins to register dynamically generated query result fields.
- 2026-10-03: Editor settings sidebar (docked via the viewport bars standard,
  default left, flippable left/right/top/bottom, resizable) rendering
  Content / Element / Style tabs for the selected block.
- 2026-10-03: Plugin-extensible editor sidebar API
  (`window.iikiti.editor.sidebar`): ordered sections (tabs), field-control
  registry (`field.type` → Svelte control), section patch transforms, and
  programmatic tab switching; the core Content/Element/Style tabs and built-in
  field controls register through the same API. Plugin `editor_ui` entries
  (`config.plugins`) are now loaded by the editor and can call it.
- 2026-10-03: `elementFields` schema on `BlockType` (baseline `id` +
  `cssClass` for core types, `data-block-element` hydration attribute) with a
  built-in "Attributes" group/repeater whose `{name,value}` rows render as
  wrapper HTML attributes through an allowlist (deny `on*`/`style` and
  `javascript:`/`data:` values).
- 2026-10-03: Block-widget dashboard foundation: block types carry a `source`
  provider slug; `GET /api/admin/block-widgets` enumerates registered widgets
  and `GET /api/admin/block-widgets/usage` returns per-type counts +
  `usedBy` template/object references via the on-demand
  `BlockUsageIndexInterface` (`BlockUsageIndexer`).
- 2026-10-03: Shared tour/spotlight framework (`assets/js/iikiti/tour.js`,
  `window.iikiti.tour`): tour registry, step popovers above/beside the target,
  spotlight highlighting via stable `data-tour` anchors, step actions, and a
  `TourPopover` component mounted in both the editor and admin SPA. The editor
  contributes `sidebar.tab` / `sidebar.side` / `open` actions.
- 2026-10-03: Editor chrome regions (`header`/`dialog`/`footer`/`sidebar`,
  incl. a new `dialog` region role) render locked/read-only: clicking one
  switches the active region (with "Back to content"); the Layers dialog and
  canvas edit only the active region (default `main` content).
- 2026-10-03: Structure popover (`StructureMenu.svelte`, repurposed from the
  old content/style inspector popover): breadcrumb path + move up/down for
  quickly reordering the selected block among siblings.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-10-03: Editor sidebar restyled to match the top bar (same translucent
  panel background + blur, token colours, button metrics) and the top bar now
  spans the full viewport width with the docked sidebar rail below it (top/
  bottom stack bars cancel the rail reserve instead of letting the body
  padding inset them).
- 2026-10-03: `FloatingPanel` renamed to `Dialog` and rebuilt on the native
  `<dialog>` element (non-modal `show()`, draggable/resizeable, persisted
  position); `ModalDialog` added (`showModal()` + `::backdrop`, covers the
  site). `FloatingPanel` remains as a deprecated alias export; the old
  Tailwind `Dialog.svelte` was superseded.

### Removed

- 2026-10-07: `BlockPalette.svelte` anchored palette popover (superseded by the
  shared modal Add block dialog used by every add-block entry point).
- 2026-10-03: Structure popover on the selected block (move up/down buttons):
  redundant with the Layers-panel drag handle and canvas drag/drop.

### Fixed

- 2026-10-07: Review fixes for dynamic field bindings: sensitive accessors
  (password/secret/token/credential/MFA/identifier-style getters) are no longer
  resolvable or offered in the binding picker; only text-like content fields
  accept bound values (select fields such as heading `level` are never
  overlaid); the sidebar binding decorator applies to content fields only.
- 2026-10-07: Query blocks render safely under failure and nesting: a failing
  query degrades to the empty state instead of failing the page, nested query
  blocks fall back to legacy rendering, and self-referencing trees render a
  placeholder. The insert dialog no longer offers a query inside a query.
- 2026-10-07: Editor drafts saved while a query block has no rows keep their
  child template (editor-only hydration marker); heading level is clamped to
  H2–H6; the inline-tag allowlist is single-sourced from
  `CoreBlockTypeProvider::INLINE_TAGS`.
- 2026-10-07: Editor save always returned 409 (conflict) after the first save:
  the bootstrap config did not carry the template's current `draft_version`,
  so every save sent a stale `If-Match`; `FrontendConfigProvider::build()` now
  includes the version (passed from `PageRendering`).
- 2026-10-07: Editor hydration lost/duplicated nested children across saves:
  the parser deep-scanned `[data-block-children]`, so a `query` block absorbed
  a nested container's children wrapper and blocks with inline children
  (`heading` → `inline_text`) dropped them; hydration now uses a dedicated
  first-item marker (`data-block-item-children`) for query templates, and the
  heading template emits its own `data-block-children`.
- 2026-10-03: Editor save/publish endpoints returned 403 for page editors:
  `/api/editor/save` now requires the `write` permission (instead of a
  non-existent `save` action) and `Template`/`Page` write is accepted in
  template context, mirroring the editor bootstrap gate.
- 2026-10-03: Block selection via canvas click/✏ threw
  `TypeError: ...set is not a function` (derived store used as writable);
  selection goes through the exported `select()`.

- 2026-09-26: Shared layout component library on the iikiti front-end framework
  (`assets/js/iikiti/components/`): banner/header/footer/sidebar/panel with
  `StickyController` (static / sticky / absolute positioning; scroll, edge,
  hover-target and button triggers) and dynamic content via `setContent()` /
  `refresh()` / `iikiti.components` pub-sub. Wired onto `window.iikiti`.
- 2026-09-26: Admin dark theme with sun/moon toggle in the header
  (localStorage-persisted, OS-preference default, no FOUC via inline
  `layout.twig` script) using the 2027 color palette
  (Common Ground / Deep Rooted / Cottage Door / Grounded).
- 2026-09-26: `Icon` Svelte component (`@lucide/svelte`) exported from the
  `@iikiti/admin` barrel; menu icons now render as SVGs instead of raw text.
- 2026-09-26: Admin user menu with logout link and responsive mobile sidebar
  drawer (overlay + `aria-expanded` toggle) in `AdminLayout`.
- 2026-09-26: Admin defaults to the Dashboard route (`/` redirects to the
  first menu entry) and the Dashboard sorts first in the sidebar.
- 2026-09-26: `TemplateProcessor` (create/update) state processor backing the
  admin Templates POST/PUT operations on `TemplateResource`.
- 2026-09-26: Admin Templates `form` screen descriptors (edit + new) and
  list→edit row navigation wired in the admin SPA (`App.svelte`,
  `lib/router.js`).
- 2026-09-26: Generic admin form component now round-trips edited values
  (`Form.svelte` exposes `onsubmit(data)` + children slot) and loads the
  existing record on edit with `json`-typed field encode/decode
   (`GenericFormPage.svelte`, `Form.svelte`).
- 2026-09-29: Front-end block editor add-block UI — `BlockPalette.svelte` component
  that shows available block types (filtered by region/container `allowed_types`)
  and inserts a default block node into the tree. `Region.svelte` renders an
  “Add block” button (hover/tap to reveal); `BlockView.svelte` adds an “Add child”
  context-menu option for container blocks.
- 2026-09-29: Editor `state.js` tree operations — `addBlock`, `deleteBlock`,
  `moveBlock`, `searchNode`, `allowedChildTypes`, `defaultContentFor` exports;
  `window.__iikitiSearch` wired in `init()` so `Inspector.svelte` can resolve
  the selected node.
- 2026-09-29: `editor.css` webpack style entry — edit-trigger hover/touch reveal,
  block hover/active outlines, context-menu and block-palette styles.
- 2026-09-29: Touch device detection in `iikiti/index.js` — adds a `iikiti-touch`
  body class so CSS can show edit icons persistently (no hover dependency).
- 2026-10-03: Viewport-bars stacking standard (`iikiti.bars`, 
  `assets/js/iikiti/chrome/bars.js`): declarative `data-iikiti-bar` markup +
  `iikiti.bars.register()/unregister()/getOffset()/onChange()` on every page;
  top/bottom bars stack in flow with cumulative sticky offsets, left/right
  rails are fixed spans reserving body padding, `fixed`/`absolute` overlay
  exemption, optional drag-to-resize with localStorage persistence
  (`dragResize.js`), per-side totals as `--iikiti-bars-*` CSS vars.
  Available to the editor, themes and plugins — see
  `docs/front-end-ui-standard.md`.
- 2026-10-03: Shared z-index layer scale + UI primitives stylesheet
  (`assets/styles/ui.css`, imported by both `app.css` and `admin.css`):
  `--iikiti-z-chrome/popover/floating/modal/tooltip/toast` tokens, bar/resize
  handles, popover/toast/notification-center styling for front-end pages,
  tooltip + floating-panel primitives.
- 2026-10-03: `Tooltip` (hover/focus, viewport-flipping, keyboard-safe) and
  `FloatingPanel` (generic draggable + resizable dialog with bring-to-front
  and position persistence) Svelte components, exported from
  `@iikiti/admin`.
- 2026-10-03: Editor "Layers" menu (`LayerMenu.svelte`) — floating draggable
  block-tree navigator: regions → nested blocks with counts, click selects a
  block + scrolls the canvas to it, selection highlighted, opened from the
  toolbar, position/size persisted per browser.
- 2026-10-03: New icons in the shared `Icon` map: `undo-2`, `redo-2`,
  `rocket`, `external-link`, `box`, `heading`, `image`, `video`, `link`.
- 2026-10-03: Dark/light theme on the editor bar: sun/moon toggle wired to
  the front-end theme API (`iikiti.theme.toggle()`, localStorage-persisted).
  Front-end dark mode is now class-based like the admin's — the FOUC theme
  bootstrap script moved into `templates/base/layout.twig` `head_styles`
  (stored preference, else OS preference; admin inherits via `parent()`),
  Tailwind `dark:` utilities follow `.dark` (`@custom-variant dark` in
  `app.css`) and `app-dark.css` extras are `.dark`-scoped.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-09-26: Admin restyled with Tailwind CSS v4 (`@import "tailwindcss"` +
  `@theme` palette tokens + `@custom-variant dark`); all `admin-*` component
  classes are now defined in `assets/styles/admin.css` (`@layer components`)
  and every admin component/route uses semantic palette tokens.
- 2026-09-26: `AdminMenuItem` Dashboard priority raised to 1000 so it sorts
   first under the registry's descending-priority ordering.
- 2026-09-29: `PageRendering::render()` builds the editor config whenever the user
  `canEdit` (not only when `?edit`); `BlockTwigExtension::region()` emits
  `data-component`/region attrs on `canEdit`; `layout.twig` loads `editor.css` and
  emits `iikiti-can-edit`; config included for any authorised editor, not just
  `?edit`; `editorMode` still gates `data-block-*` metadata.
- 2026-09-29: `iikiti/index.js` edit-trigger click navigates to `?edit` (full editor
  mode); touch device detection adds `iikiti-touch` body class.
- 2026-10-03: Editor top bar is now a bars-standard top bar (order -100,
  always pinned, not resizable): sticky at the viewport edge while pushing
  the page content down via document flow instead of covering it; Undo/Redo/
  Save draft/Publish replaced with Lucide icon buttons + hover tooltips
  (`Toolbar.svelte`), undo/redo disabled at the history floor and save shows
  an unsaved-changes dot (`canUndo`/`canRedo`/`dirty` store exports).
- 2026-10-03: Layout components participate in the bars standard: banner
  (top, order 0), header (top, order 1) and footer (bottom) register
  automatically; sidebar registers as a left/right rail only when the markup
  opts in with `data-iikiti-bar` (in-flow/flex sidebars like the admin SPA
  keep their own positioning).

### Fixed

- 2026-09-26: Admin SPA never loaded — `templates/base/layout.twig` had no
  `head_js` block, so the admin entry scripts were silently dropped.
- 2026-09-26: Admin API responses returned only `@id`/`@type` because
  `normalizationContext: ['groups' => …]` was set without matching serializer
  groups on resource properties (`UserResource`, `RoleResource`,
  `AuditLogResource`, `TemplateResource`, `SearchActionResource`); lists now
  serialize their fields.
- 2026-09-26: Admin API client missed API Platform 4's `member` collection key
  (`ApiClient::parsePaged()`/`extractItems()`), which rendered empty tables.
- 2026-09-26: Editor toolbar/sidebar `a11y` lint warnings (replaced the
  non-interactive `<nav role="toolbar">` with a `<div role="toolbar">`, gave the
  block preview `<div>` a keyboard toggle + `aria-label`, added an iframe
  `title`, and removed the unused `.iikti-editor__canvas` selector).
- 2026-09-26: Sidebar title strip used the light `admin-header` class against a
  light sidebar text color — moved to a dedicated `admin-sidebar-header`
  (kept on `var(--sidebar)`) so the title is readable in both themes.
- 2026-09-26: Removed the `edge` (mouse-proximity) hide trigger from the
  sidebar so it no longer collapses when the cursor leaves the left edge;
  sidebar now hides only on scroll-down and reveals on scroll-up / toggle.
- 2026-09-23: Front-end block editor backend: `BlockType` registry + core blocks
  (container, dynamic, heading/text, image, video_embed, social_embed, query),
  `BlockRenderer` (Twig, editor-metadata gating), embed resolver (YouTube/Vimeo +
  oEmbed social providers) and a safe, parameterized query executor
  (`src/Web/BlockEditor/`).
- 2026-09-23: `Template` entity + `TemplateRuleInterface` (object/objectType/site rules)
  + `TemplateResolver` + `TemplateRenderer` (region validation — a `main` content
  region is required or an error is shown) + `PageRendering` live-page pipeline;
  `HomeController` and `/{slug}` object-page route render through the pipeline.
- 2026-09-23: Editor API (`/api/editor/context`, `save`, `publish`, `render-block`)
  and a WebSocket room-admission gate; draft/publish save workflow with ETag
  concurrency; cache-backed presence store.
- 2026-09-23: `iikiti` JS framework entry (dependency+version-aware loader with
  `domReady`/`onLoad` promises, notifications, plugin auto-loading) and the
  `editor` Svelte 5 (runes) entry that mounts on `?edit` for authorised editors.
- 2026-09-23: Plugin manifest `editor_ui`/`site_ui` keys +
  `PluginRegistry::getManifests()`.
- 2026-09-23: `base/layout.twig` loads the `iikiti` framework on all pages and
  the editor chunk only in edit mode; editor bootstrap config is injected via
  `FrontendConfigProvider` only when the user can edit.
- 2026-09-23: Front-end workflow engine: `WorkflowSchemaExtractor` (FormType →
  JSON field schema), `/flow/{flow}/step` step-schema API, and a dynamic
  `Workflow.svelte` component loaded by iikiti when a `data-flow` marker is
  present (progressive enhancement of MFA / multi-step forms).
- 2026-09-22: Wildcard role hierarchy patterns (`ROLE_*`, `ROLE_PLUGIN_*`,
  `ROLE_SITE_*`, `ROLE_CONTENT_*`, `ROLE_MOD_*`, `ROLE_BLOG_*`, `ROLE_*_MODERATOR`,
  and tier-scoped variants) in `config/packages/security.yaml`, resolved by
  Symfony 8.2's native `RoleHierarchy` at runtime.
- 2026-09-22: `DynamicRoleHierarchy` structured config class
  (`src/Security/DynamicRoleHierarchy.php`) encapsulating the static role chain
  and wildcard pattern definitions as PHP constants with expansion and validation
  methods.
- 2026-09-22: `DynamicRoleHierarchyPass` compiler pass
  (`src/DependencyInjection/Compiler/DynamicRoleHierarchyPass.php`) that merges
  static + wildcard hierarchy with enum-registered roles into the
  `security.role_hierarchy.roles` container parameter at compile time.
- 2026-09-22: `has()` and `hasName()` query methods on
  `DynamicEnumInterface` and `DynamicBackedEnumInterface` for checking role
  registration by value or name.
- 2026-09-22: `validateValue()` hook in `DynamicBackedEnumerator` with
  `ROLE_[A-Z0-9_]+` naming enforcement in `UserRoleEnum`.
- 2026-09-19: Full-text search feature with PostgreSQL `tsvector` + GIN index engine
  as the default, abstracted behind `SearchEngineInterface` + `SearchEngineRegistry`
  for future Elasticsearch support (`src/Search/Strategy/`).
- 2026-09-19: Search index configuration entities (`SearchIndex`, `SearchIndexField`,
  `SearchAnalyzerLayer`, `SearchFilter`, `SearchConfigGroup`, `SiteGroup`) with
  Doctrine ORM mappings, repositories, and migrations (schema-qualified).
- 2026-09-19: Default frontend and admin search index configurations seeded via
  migration: frontend (deletable), admin (system-locked, non-deletable, fields
  editable), plus a default analyzer with lowercase/stop/stemmer layers.
- 2026-09-19: Lucene/ElasticSearch-inspired analyzer layers (tokenizer, charfilter,
  tokenfilter, ngram, edgengram, lowercase, uppercase, stop, stemmer, synonym,
  normalizer) with type enum and JSON options column.
- 2026-09-19: Index field source types: `column` (objects table), `property`
  (ObjectProperty store), `virtual` (custom SQL), and `alias` (field mapping).
- 2026-09-19: Custom search filters with visibility controls (public frontend,
  admin-only, role-restricted) and mode (query-time/index-time). Filter
  implementations via `SearchFilterInterface` + `iikiti.search_filter` DI tag.
- 2026-09-19: Site grouping: `SiteGroup` and `SearchConfigGroup` entities allow
  assigning search configurations to sites or site groups as a unit.
- 2026-09-19: Admin UI API Platform resources: CRUD on search indexes, fields,
  layers, filters, config groups, and site groups. System-locked protection
  enforced on delete and engine changes. Index operations (create/drop/rebuild)
  exposed as custom operations.
- 2026-09-19: CLI commands: `iikiti:search:config:init`, `iikiti:search:config:list`,
  `iikiti:search:index:create`, `iikiti:search:index:drop`, `iikiti:search:index:rebuild`,
  `iikiti:search:rebuild-all`, `iikiti:search:engines`.
- 2026-09-19: `SearchIndexListener` Doctrine lifecycle listener (onFlush/postFlush)
  keeps search index tables in sync when `DbObject` entities are persisted, updated
  or removed. Failures are logged, never thrown.
- 2026-09-19: `SearchService` orchestrates search: resolves site-scoped configs,
  applies filters by visibility/role, dispatches lifecycle events for plugin hooks.
- 2026-09-19: `IndexManager` manages index lifecycle (create/drop/rebuild/sync).
- 2026-09-19: PostgreSQL function catalog extended: `TO_TSVECTOR`, `TS_RANK`,
  `TS_RANK_CD`, `TS_HEADLINE`, `SETWEIGHT` added to the platform strategy.
- 2026-09-19: `SearchExpressionBuilder` for building tsvector expressions, ranking,
  and highlighting via the query builder API.
- 2026-09-19: Search events: `iikiti.search.search`, `iikiti.search.autocomplete`,
  `iikiti.search.filter_resolve`, `iikiti.search.filter_apply`,
  `iikiti.search.index_created`, `iikiti.search.index_dropped`,
  `iikiti.search.index_rebuilt`.
- 2026-09-19: `SearchableRepositoryInterface::search()` updated with `$options`
  parameter and `SearchResult` return type; `ObjectRepository::search()` delegates
  to `SearchService`.
- 2026-09-19: Documentation: `docs/full-text-search.md` (developer guide) and
  `docs/search-admin.md` (admin guide).
- 2026-09-19: Administration UI: Svelte 5 (runes mode) SPA at `/admin/*` with
  client-side routing, sidebar navigation from `/api/admin/menu`, and list/detail
  views for users, user groups, roles, applications, sites, site groups.
- 2026-09-19: Default roles seeded via migration: System, Admin, Site Manager,
  Manager, Editor, Author, Member, Non-Member — each with immutable default
  permissions and non-deletable. Editor and Author can be hidden by admins.
  New roles are registered in `UserRoleEnum` and the role hierarchy in `security.yaml`
  extends from `ROLE_NON_MEMBER` up to `ROLE_SYSTEM`.
- 2026-09-19: ACL (Access Control List) system: `PermissionChecker` service
  resolves permissions by checking user roles (via Role entities) and user group
  memberships (via UserGroup ACL permissions). Object-type-level granularity
  with wildcards (`*` for any object type or any action).
- 2026-09-19: `Role` entity with `default_permissions` (immutable) and
  `custom_permissions` (editable). `UserGroup` and `SiteGroup` DbObject entities
  added for the `objects` table (types `user_group` and `site_group`) with
  repositories.
- 2026-09-19: Audit logging: `AuditLogEntry` entity + `AuditLogger` service +
  `AuditSubscriber` Doctrine listener that automatically records all entity
  inserts, updates, and deletes with before/after state. Extended context in
  debug mode (stack traces, request details).
- 2026-09-19: `AdminExtensionInterface`, `AdminMenuRegistry`, `CoreAdminExtension`,
  `AdminMenuItem`, `AdminApiResource` — plugin extensibility framework for the
  admin UI. Plugins contribute menu items and API resources via the
  `iikiti.admin.extension` DI tag.
- 2026-09-19: Admin API resources under `/api/admin/*`: user-group CRUD,
  site-group CRUD, role read/write (custom permissions only), audit log listing,
  admin menu aggregation.
- 2026-09-19: `ApiTokenManager` service for ephemeral API tokens, enabling the
  admin SPA to call stateless `/api` endpoints while authenticated via session.
- 2026-09-19: Documentation: `docs/admin-ui.md`, `docs/roles-and-acls.md`,
  `docs/audit-logging.md`, `docs/admin-extensibility.md`.
- 2026-09-19: Core admin component library with typed reusable Svelte 5 components
  (`AdminLayout`, `DataTable`, `PageHeader`, `LoadingState`, `ErrorBoundary`, `EmptyState`,
  `Button`, `Badge`, `Tabs`, `Breadcrumb`, `Pagination`, `SearchForm`, `Dialog`,
  `DetailView`, `Card`, `Form`, `FormField`, `TextInput`, `TextareaInput`,
  `SelectInput`, `CheckboxInput`, `ToggleInput`) with barrel exports under
  `@iikiti/admin` import alias.
- 2026-09-19: Dynamic screen registry — `AdminExtensionInterface::getAdminScreens()`
  lets plugins declare admin screens; SPA fetches `/api/admin/screens` to build
  its route table instead of using a hardcoded map.
- 2026-09-19: Generic list/detail/form page components (`GenericListPage`,
  `GenericDetailPage`, `GenericFormPage`) rendered from screen metadata (columns,
  fields, API path) so plugins can add fully functional admin pages without
  writing custom Svelte.
- 2026-09-19: Plugin UI bundle support — plugins can ship compiled Svelte bundles
  served via `PluginAssetController` at `/admin-plugins/{slug}/...` and loaded
  on demand by the SPA via dynamic `import()`, using core components from
  `@iikiti/admin`.
- 2026-09-19: `AdminExtensionTrait` providing an empty default
  `getAdminScreens()` implementation for plugins that only contribute menu items.
- 2026-10-03: Front-end editor never launched in production builds —
  `launchEditor()` awaited a hardcoded unversioned `/build/editor.css` (404
  with hashed filenames), aborting before mounting; the stylesheet is already
  injected server-side by `layout.twig`, so the dynamic load was removed.
- 2026-10-03: Selecting any block crashed the editor with
  `ReferenceError: Popover is not defined` — `Inspector.svelte` used
  `<Popover>` without importing it.
- 2026-10-03: Inspector rendered with the wrong `FormField` API (`label` prop
  instead of `field`), crashing on `field.required`; both usages now pass the
  schema `field` object.
- 2026-10-03: Inspector closed itself when selecting blocks from anywhere but
  the anchored block (e.g. the Layers panel) — `closeOnOutside` disabled for
  the anchored inspector popover.
- 2026-10-03: Popover/toast/notification-center CSS only existed in the admin
  bundle, leaving front-end editor popovers unstyled — shared primitives moved
  to `assets/styles/ui.css` loaded by both themes.
- 2026-10-03: Component registry logged `unknown component
  "BlockEditorComponent"` warnings on every editor page — the editor's DOM
  hook is now skipped explicitly by the layout-component auto-wire.
- 2026-10-03: Editor chrome rendered light-only — nothing applied the
  `.dark` class on front-end pages (the old toolbar hard-coded its own
  `prefers-color-scheme` block); theme application is now shared via the
  layout bootstrap and all editor chrome themes through the `--ik-*` tokens.
- 2026-10-03: Tooltips and popovers were never actually CSS-positioned —
  Svelte 5 dropped object support for the `style={…}` attribute, so
  `Tooltip`/`Popover` rendered at their static position. Both now position
  via `style:` directives; tooltips anchor below the mouse cursor (clear of
  the hovered element, mirrored/clamped at viewport edges, below the trigger
  for keyboard focus) and the inspector popover repositions correctly.
- 2026-10-03: Review fixes on the new editor chrome: the inspector popover
  now repositions when the selection (anchor) changes; corner drag-resize
  respects per-axis maxima (85vh/95vw for panels instead of a width-based
  height cap); persisted sizes restore for all resizable bars, not just
  rails; re-layout skips redundant bar DOM moves and `onResize` forced
  reflows; the editor unregisters its toolbar bar on teardown; the
  notification overflow-scroll rule was restored; the front-end status
  palette is declared once in `app.css`; and the dead `.iikiti-btn--success`
  rule was removed.
- 2026-10-03: Viewport-bars standard now accommodates the Symfony web profiler
  toolbar: its wrapper is kept at the end of the document flow so the static
  "clearer" reserves space at the page bottom (it previously sat mid-flow and
  pushed the editor canvas down at the top), and its height is counted into
  `--iikiti-bars-bottom` so bottom bars, rails and notifications stack above
  it; collapse/expand is observed and recomputed. Our chrome stays below the
  profiler's z-index (99999), so it never covers the profiler bar.

### Changed
- 2026-12-13: Fixed gift card & store credit advisory-lock / Identity-Map refresh concurrency (`GiftCardLedgerService`, `StoreCreditLedgerService`, `GiftCardCheckoutTender` deterministic `instrumentId ASC` refund ordering, plus `Version20261213120000` composite index `idx_ecom_credit_ledger_ref`); switched `PaymentWebhookController::ingest()` and `StorefrontWishlistController::addItem()` to DBAL `INSERT ... ON CONFLICT DO NOTHING` so duplicates never close Doctrine's `EntityManager`; completed `PayPalSdkAdapter` (`capture` partial amount, `chargeVaultToken` vault paymentSource, `refund` builder) and `AdyenSdkAdapter::chargeStoredMethod()`; fixed `SendAbandonedCartReminderHandler` retry ordering (send before advancing `lastStepSent`), `AbandonedCartService` re-capture token rotation & unsubscribed guard, and `user_id` DSAR coverage; eliminated N+1 variant queries, populated `PriceableCartSnapshot` line items, and wired `ecommerce_order` workflow transitions in `StorefrontCheckoutController::placeOrder()`; hoisted `PluginManager` package sync/migration out of per-site loops, added `SCOPE_APPLICATION` support (`PluginManager`, `MigrateDbCommand`), fixed `PluginComposerManager`/`PluginNpmManager` lock-leak/rollback/OPcache/root `replace: "*"`/offline semver checks, reused `DependencyFactory` in `DoctrinePluginMigrationRunner`, and added missing `npm_require` warnings in `assets/build/build-esm.mjs`.

- 2026-09-26: Database query-cache profiler diagnostics moved out of the
  standalone "Database cache" panel and into Symfony's built-in Cache panel.
  `DatabaseCacheDataCollector` is now a tabless data collector (no `template`
  tag) rendered via an overridden `@WebProfiler/Collector/cache.html.twig` that
  appends strategy/generation/registered-strategy info; Symfony's pool stats are
  no longer duplicated. `DatabaseCacheManager::getPool()`/`getPoolStats()` were
  removed as redundant with the profiler's per-request `TraceableAdapter` stats.
- 2026-09-26: Changelog split into per-day files under `changelog/`; the top-level
  `CHANGELOG.md` now retains only the latest 5 dated sections, older sections are
  archived in `changelog/<date>.md`.
- 2026-09-26: Documentation for wildcard role hierarchy, `debug:roles` command,
  and dynamic role naming conventions added to `docs/roles-and-acls.md`.
- 2026-09-22: Symfony dependency baseline upgraded from 8.1 to 8.2
  (`composer.json` and all `symfony/*` constraints).
- 2026-09-22: `PermissionChecker` now injects `RoleHierarchyInterface` and
  expands user roles via `getReachableRoleNames()` before permission resolution,
  ensuring inherited and wildcard-matched roles are checked consistently.
- 2026-09-22: `RoleProcessor::delete()` now schedules a container rebuild via
  `PluginContainerRebuilder` after removing a custom `Role` entity, so the
  compiled role hierarchy stays in sync with DB state.
- 2026-09-19: `AdminExtensionInterface` now requires `getAdminScreens()`; existing
  implementations should use `AdminExtensionTrait` to avoid a breaking change.
- 2026-09-19: `AdminLayout` accepts `currentPath` as a prop, fixing a duplicate-state
  race condition between the layout and the root `App.svelte`.
- 2026-09-19: `App.svelte` route resolution is now driven by the `/api/admin/screens`
  manifest fetched at runtime; static route imports are fallback-resolved via a
  `CORE_COMPONENTS` registry.
- 2026-09-19: `AdminMenuRegistry::getScreens()` aggregates and sorts screen
  descriptors from all registered extensions.
- 2026-09-19: `PluginRegistry` now exposes `getPath(string $slug): ?string` to
  resolve an active plugin's filesystem path for asset serving.
- 2026-09-19: `webpack.config.mjs` adds `@iikiti/admin` alias pointing to the
  component barrel export; `tsconfig.json` gains matching path mappings.
- 2026-09-19: `ObjectRepository` constructor now accepts an optional `SearchService`
  dependency; all 6 concrete repositories updated to pass it through.
- 2026-09-19: `FullTextSearch` service stub deprecated; replaced by
  `SearchIndexListener` in `src/Search/Listener/`.

### Deprecated

- 2026-09-19: `AdminExtensionInterface::getResources()` — use `getAdminScreens()`
  instead, which provides richer screen descriptors including component type, API
  path, and column/field config.

### Fixed

- 2026-09-26: Logout via direct navigation to `/logout` no longer rejects with a
  "no CSRF token" error — CSRF protection disabled on the logout endpoint in
  `config/packages/security.yaml`; the firewall's `LogoutListener` no longer
  requires a `_token` query parameter.
- 2026-09-26: Template rendering fixed — root cause was duplicate object IDs in
  the `objects` table.
- 2026-09-26: `DbObject::getId()` returns null instead of throwing on a
  transient (non-persisted) entity.
- 2026-09-26: `DynamicDiscriminatorMapListener` phpstan level-6 errors
  (redundant `ClassMetadata` guard, generic type annotation, `EntityManager`
  cast before `getConfiguration()`).
- 2026-09-26: Front-end crash `l is not a function` on the live page — the
  `iikiti` framework exposed `domReady`/`onLoad` as promises, but
  `index.js` invoked `domReady()` as a function; fixed to `domReady.then()`.
- 2026-09-26: `Variable "iikiti_editor_mode" does not exist` on `/login` and
  any page rendered outside `PageRendering` — `iikiti_editor_mode`/`iikiti_config`
  are now registered as Twig globals (defaulting to `false`/`null`) and set
  per-request by `PageRendering`/`TemplateRenderer`.
- 2026-09-26: The seeded "Edit this page with `?edit`" demo text block no longer
  leaks to public visitors — `BlockRenderer` suppresses that placeholder block
  outside editor mode (it remains visible to editors so they can replace it).
- 2026-09-26: Editor mode never activated for non-`ROLE_SYSTEM` admins (the
  "Edit this page" hint stayed hidden) — `Role::can()`/`UserGroup::can()` now
  match permission keys case-insensitively: keys are stored lowercase (`page`)
  but callers pass the entity type capitalised (`Page`/`Template`).
- 2026-09-26: `login.twig` no longer returns HTTP 500 on a failed login — the
  `error` variable is a string message (set as `AuthenticationException::getMessage()`),
  rendered directly instead of via `error.messageKey`.
- 2026-09-26: Editor presence probe no longer 404s — `Editor.svelte` now builds the
  room URL from `contextType`/`contextId` (`/api/editor/room/template/26`) instead of
  reusing the `config.room` WebSocket channel name (`room/template:26`), which produced
  `/api/editor/room/room/template:26`.
- 2026-09-26: Editor toolbar banner now has readable button text (`#111827` on the
  light-gray button) and a dark theme (dark background, light text) via
  `prefers-color-scheme`/`.dark`.
- 2026-09-23: `TemplateResolverTest` now stubs `EntityManagerInterface` (returning
  an `EntityRepository` stub) instead of passing an `ObjectRepository` directly,
  fixing 4 `TypeError` errors when constructing `TemplateResolver`.
- 2026-09-23: Removed deprecated `ReflectionProperty::setAccessible(true)` calls
  in `DraftPublishWorkflowTest`, `TemplateRendererTest`, and
  `TemplateResolverTest` (no-op since PHP 8.1, deprecated in PHP 8.5).
- 2026-09-23: `PluginBundleInterface` now extends
  `Symfony\Component\DependencyInjection\Kernel\BundleInterface` instead of
  the deprecated `Symfony\Component\HttpKernel\Bundle\BundleInterface`.
- 2026-09-23: `SearchService` now type-hints
  `Symfony\Contracts\EventDispatcher\EventDispatcherInterface` instead of the
  deprecated `Symfony\Component\EventDispatcher\EventDispatcherInterface` alias.
- 2026-09-23: Removed `DbObject::setProperties()` override that called `setProperty()` for each
  property during collection iteration, causing `ArrayCollection::set()` to leave stale entries
  at wrong indices (properties from other objects appearing at Template property keys like
  "assignments", "blocks", "draft_version"). The override also reassigned `ObjectProperty.object`
  via `setObject()` without syncing the `object_id` column. Doctrine's own back-reference
  hydration (`PersistentCollection::hydrateSet`) handles this correctly.
- 2026-09-23: Added `DynamicDiscriminatorMapListener` (`src/Event/Listener/`) that dynamically
  registers all `DbObject` STI subclasses (Template, Site, User, Page, Application, Lexeme,
  SiteGroup, UserGroup, and plugin-defined subclasses) into the discriminator map at metadata
  load time. Without an explicit `DiscriminatorMap`, Doctrine's auto-discovery could produce a
  stale or incomplete map, causing STI collection hydration to load properties from unrelated
  objects (e.g. Site/User properties leaking into a Template's `properties` collection).
- 2026-09-23: Migration `Version20260923054500` fixes duplicate IDs in the `object_properties`
  table (the `id` column lacked a primary key constraint, allowing the same `id` to be
  shared across properties belonging to different objects). Duplicate rows are reassigned
  to fresh identity-generated IDs and a `PRIMARY KEY (id)` constraint is added, preventing
  the identity-map collisions that caused `ObjectProperty` entities from the wrong owner
  to be returned when loading a Template's properties.
- 2026-09-23: `SelectInput` Svelte 5 incompatibility (dynamic `multiple` with
  `bind:value`) — now uses static-`multiple` branches.
- 2026-09-20: `ApiTokenRepository` no longer applies the default `site` filter
  on queries, fixing a DQL parse error (`has no field or association named site`)
  when accessing `/admin`. `ApiToken` does not extend `DbObject` and has no
  `site` association, so `filterBySite` now defaults to `false` for its repository.
  Also changed `RepositoryOptionCheckTrait::_checkOption` to use `static::`
  (late static binding) instead of `self::` so repository subclasses can override
  `_defaultOption`.
- 2026-09-20: `migration Version20260920074000` creates the `api_tokens` table
  for the `ApiToken` entity (token, expires_at, user_id) with FK to `objects(id)`.
  Also adds the missing primary key on the `objects` table that `DbObject`
  declares via `@Id`.
- 2026-09-20: `migration Version20260920075000` creates the `audit_log_entries`
  table for the `AuditLogEntry` entity (with indexes on object_type/object_id,
  user_id, created_at, and FK to `objects.id`).
- 2026-09-20: Fixed `migration Version20260919140000` — added schema qualification
  (missing when the migration was previously broken) and corrected PostgreSQL
  boolean binding (`'true'`/`'false'` strings instead of PHP booleans that
  arrived as empty strings).
- 2026-09-20: `AuditSubscriber::onFlush()` now calls `$unitOfWork->computeChangeSets()`
  after persisting audit entries, ensuring changesets for newly-persisted
  `AuditLogEntry` entities are computed before the outer `flush()` executes INSERTs.
  Without this, Doctrine's `prepareInsertData()` produced empty parameter arrays
  ("bind message supplies 0 parameters").
- 2026-09-20: `AuditLogger::log()` no longer calls `flush()` when invoked from
  `AuditSubscriber::onFlush()`, fixing an infinite recursion (onFlush → log →
  flush → onFlush) triggered by the first `ApiToken` insert on `/admin`.
  Added a `$flush` parameter (default `true`) to `log()` and `logSystemAction()`;
  the subscriber passes `false` so the outer flush persists audit entries
  alongside the original entities.
- 2026-09-20: Removed `normalizationContext` groups from `AdminMenuResource` and
  `AdminScreenResource` so their `items` property is included in API responses.
  The groups (`menu:read`, `screens:read`) had no matching `#[Groups]` annotations
  on the properties, causing the entire payload to be serialized as `{}`.
- 2026-09-20: Frontend `ApiClient.extractItems()` now handles API Platform's Hydra
  collection wrapping (`hydra:member`) for `getMenu()`, `getScreens()`, and
  `getResources()`, fixing "items is not iterable" and "find is not a function"
  runtime errors in the admin SPA.
- 2026-09-20: Admin SPA now renders a fixed full-screen loading overlay ("Loading
  administration…") until menu and screen data is fetched, replacing the previous
  behaviour where the server-rendered spinner persisted alongside the mounted app.
  `admin.js` also clears the target element before `mount()` since Svelte 5
  appends rather than replaces.

### Security
- 2026-12-13: Remediated multi-faceted code review findings across the E-Commerce Retention & Payment Suite, Per-Plugin Composer/JS Dependency Management, and Per-Plugin Database Migrations: replaced PayPal webhook HMAC with asymmetric RSA-SHA256 X.509 certificate verification (`PayPalCertFetcherInterface` + `HttpPayPalCertFetcher` via `NoPrivateNetworkHttpClient`), added `live_url_prefix` SSRF validation and boolean `success` / replay-window checks to Adyen and replay-window + canonical URL support to Square, removed client-supplied `cartId` IDOR and added rate limiters / cross-site token enforcement / RFC 8058 `List-Unsubscribe` headers to `iikiti-ecommerce-abandoned-cart`, filtered `StorefrontReviewController::list()` to `approved` comments only and removed unverified guest-email `verifiedBuyer` spoofing, added cross-site product/variant validation + guest token fixation protection + rate limiting to `iikiti-ecommerce-wishlists`, hardened `PluginMigrationManager::resolveValidatedMigrationsDir()` with recursive symlink/subdirectory rejection and `PhpToken::tokenize()` single-namespace verification, tightened `PluginValidator` Composer/npm semver allowlists and `ProcessPluginNpmRunner` registry/env pinning, and made `SudoModeGuard` required in `PluginProcessor` with `removed_plugin` audit logging.

- (none in this entry window)

---

Entries dated before 2026-09-19 are archived in `changelog/2026-09-13.md`.
