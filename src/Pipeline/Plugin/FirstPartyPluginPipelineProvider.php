<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Plugin;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineSocketTypeProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Event\PipelineActionDispatchedEvent;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeKind;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\CMS\Pipeline\Socket\PipelineSocketTypeDescriptor;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Registers activation-gated triggers, actions, and domain socket types for all
 * 60 active first-party plugins across Tiers 1–5 (4 pure-presentation/asset plugins
 * have no runtime triggers/actions).
 *
 * Every descriptor carries its exact `pluginSlug` so `PipelineTriggerRegistry` and
 * `PipelineActionRegistry` automatically gate visibility and execution via
 * `PluginActivationChecker::isActive($pluginSlug)`.
 */
final readonly class FirstPartyPluginPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineSocketTypeProviderInterface
{
	public function __construct(
		private ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}
	/**
	 * @return list<PipelineSocketTypeDescriptor>
	 */
	public function getSocketTypes(): array
	{
		return [
			new PipelineSocketTypeDescriptor('ecommerce.order', 'E-Commerce Order', 'orange', pluginSlug: 'iikiti-ecommerce-core'),
			new PipelineSocketTypeDescriptor('ecommerce.cart', 'Shopping Cart', 'amber', pluginSlug: 'iikiti-ecommerce-core'),
			new PipelineSocketTypeDescriptor('ecommerce.product', 'Product', 'yellow', pluginSlug: 'iikiti-ecommerce-core'),
			new PipelineSocketTypeDescriptor('ecommerce.payment', 'Payment', 'emerald', pluginSlug: 'iikiti-ecommerce-payments'),
			new PipelineSocketTypeDescriptor('comments.comment', 'Comment', 'cyan', pluginSlug: 'iikiti-comments'),
		];
	}

	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	public function getTriggers(): array
	{
		return [
			// Tier 1: Auth, MFA & Enterprise Identity
			$this->trigger('webauthn.passkey_login', 'Passkey Login', 'iikiti-mfa-webauthn', 'Authentication', [PipelineExecutionMode::INTERACTIVE], PipelineAccessPolicy::INTERNAL_ONLY),
			$this->trigger('sso.oidc.authenticated', 'SSO OIDC Authenticated', 'iikiti-sso-oidc', 'Authentication', [PipelineExecutionMode::INTERACTIVE], PipelineAccessPolicy::INTERNAL_ONLY),
			$this->trigger('sso.saml.authenticated', 'SSO SAML Authenticated', 'iikiti-sso-oidc', 'Authentication', [PipelineExecutionMode::INTERACTIVE], PipelineAccessPolicy::INTERNAL_ONLY),
			$this->trigger('scim.user_provisioned', 'SCIM User Provisioned', 'iikiti-sso-scim', 'Identity'),
			$this->trigger('scim.user_deprovisioned', 'SCIM User Deprovisioned', 'iikiti-sso-scim', 'Identity'),
			$this->trigger('scim.group_synced', 'SCIM Group Synced', 'iikiti-sso-scim', 'Identity'),

			// Tier 2: Forms & Anti-Spam
			$this->trigger('forms.submitted', 'Form Submitted', 'iikiti-forms', 'Forms'),
			$this->trigger('forms.submission_failed', 'Form Submission Failed', 'iikiti-forms', 'Forms'),
			$this->trigger('forms.marked_spam', 'Form Marked Spam', 'iikiti-forms', 'Forms'),
			$this->trigger('forms.interactive_start', 'Multi-Page Form Started', 'iikiti-forms', 'Forms', [PipelineExecutionMode::INTERACTIVE], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.form.started', 'Form Started (Browser)', 'iikiti-forms', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.form.field_changed', 'Form Field Changed (Browser)', 'iikiti-forms', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.form.step_changed', 'Form Step Changed (Browser)', 'iikiti-forms', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.form.submitted', 'Form Submitted (Browser)', 'iikiti-forms', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('forms.partial_saved', 'Partial Form Saved', 'iikiti-forms-partial', 'Forms'),
			$this->trigger('forms.partial_abandoned', 'Partial Form Abandoned', 'iikiti-forms-partial', 'Forms'),

			// Tier 3: Communications, Webhooks & Connectors
			$this->trigger('comm.email_bounced', 'Email Bounced', 'iikiti-communications', 'Communications'),
			$this->trigger('comm.email_complained', 'Email Complained', 'iikiti-communications', 'Communications'),
			$this->trigger('comm.email_opened', 'Email Opened', 'iikiti-communications', 'Communications'),
			$this->trigger('comm.email_clicked', 'Email Clicked', 'iikiti-communications', 'Communications'),
			$this->trigger('comm.unsubscribed', 'Recipient Unsubscribed', 'iikiti-communications', 'Communications'),
			$this->trigger('comm.drip_step_due', 'Drip Step Due', 'iikiti-communications', 'Communications'),
			$this->trigger('webhooks.delivery_failed', 'Webhook Delivery Failed', 'iikiti-webhooks', 'Webhooks'),
			$this->trigger('webhooks.circuit_opened', 'Webhook Circuit Opened', 'iikiti-webhooks', 'Webhooks'),
			$this->trigger('connector.hubspot.inbound_sync', 'HubSpot Inbound Sync', 'iikiti-connector-hubspot', 'Connectors'),
			$this->trigger('connector.salesforce.inbound_sync', 'Salesforce Inbound Sync', 'iikiti-connector-salesforce', 'Connectors'),
			$this->trigger('connector.quickbooks.inbound_sync', 'QuickBooks Inbound Sync', 'iikiti-connector-quickbooks', 'Connectors'),
			$this->trigger('connector.xero.inbound_sync', 'Xero Inbound Sync', 'iikiti-connector-xero', 'Connectors'),

			// Tier 4: E-Commerce Suite (17 plugins)
			$this->trigger('ecommerce.customer_created', 'Customer Created', 'iikiti-ecommerce-core', 'E-Commerce'),
			$this->trigger('frontend.cart.item_added', 'Cart Item Added (Browser)', 'iikiti-ecommerce-core', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.cart.item_removed', 'Cart Item Removed (Browser)', 'iikiti-ecommerce-core', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('frontend.cart.updated', 'Cart Updated (Browser)', 'iikiti-ecommerce-core', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('ecommerce.product_created', 'Product Created', 'iikiti-ecommerce-catalog', 'E-Commerce'),
			$this->trigger('ecommerce.product_updated', 'Product Updated', 'iikiti-ecommerce-catalog', 'E-Commerce'),
			$this->trigger('ecommerce.price_changed', 'Product Price Changed', 'iikiti-ecommerce-catalog', 'E-Commerce'),
			$this->trigger('ecommerce.checkout_started', 'Checkout Started', 'iikiti-ecommerce-checkout', 'E-Commerce', [PipelineExecutionMode::INTERACTIVE], PipelineAccessPolicy::INTERNAL_ONLY),
			$this->trigger('frontend.checkout.step_viewed', 'Checkout Step Viewed (Browser)', 'iikiti-ecommerce-checkout', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),
			$this->trigger('ecommerce.order_placed', 'Order Placed', 'iikiti-ecommerce-checkout', 'E-Commerce'),
			$this->trigger('ecommerce.order_paid', 'Order Paid', 'iikiti-ecommerce-checkout', 'E-Commerce'),
			$this->trigger('ecommerce.order_cancelled', 'Order Cancelled', 'iikiti-ecommerce-checkout', 'E-Commerce'),
			$this->trigger('ecommerce.order_fulfilled', 'Order Fulfilled', 'iikiti-ecommerce-checkout', 'E-Commerce'),
			$this->trigger('ecommerce.payment_authorized', 'Payment Authorized', 'iikiti-ecommerce-payments', 'E-Commerce'),
			$this->trigger('ecommerce.payment_captured', 'Payment Captured', 'iikiti-ecommerce-payments', 'E-Commerce'),
			$this->trigger('ecommerce.payment_failed', 'Payment Failed', 'iikiti-ecommerce-payments', 'E-Commerce'),
			$this->trigger('ecommerce.refund_issued', 'Refund Issued', 'iikiti-ecommerce-payments', 'E-Commerce'),
			$this->trigger('ecommerce.stripe.webhook_received', 'Stripe Webhook Received', 'iikiti-ecommerce-stripe', 'E-Commerce'),
			$this->trigger('ecommerce.paypal.webhook_received', 'PayPal Webhook Received', 'iikiti-ecommerce-paypal', 'E-Commerce'),
			$this->trigger('ecommerce.adyen.webhook_received', 'Adyen Webhook Received', 'iikiti-ecommerce-adyen', 'E-Commerce'),
			$this->trigger('ecommerce.square.webhook_received', 'Square Webhook Received', 'iikiti-ecommerce-square', 'E-Commerce'),
			$this->trigger('ecommerce.stock_low', 'Stock Low', 'iikiti-ecommerce-inventory', 'E-Commerce'),
			$this->trigger('ecommerce.stock_depleted', 'Stock Depleted', 'iikiti-ecommerce-inventory', 'E-Commerce'),
			$this->trigger('ecommerce.back_in_stock', 'Back In Stock', 'iikiti-ecommerce-inventory', 'E-Commerce'),
			$this->trigger('ecommerce.shipment_created', 'Shipment Created', 'iikiti-ecommerce-shipping', 'E-Commerce'),
			$this->trigger('ecommerce.shipment_delivered', 'Shipment Delivered', 'iikiti-ecommerce-shipping', 'E-Commerce'),
			$this->trigger('ecommerce.coupon_redeemed', 'Coupon Redeemed', 'iikiti-ecommerce-promotions', 'E-Commerce'),
			$this->trigger('ecommerce.gift_card_issued', 'Gift Card Issued', 'iikiti-ecommerce-gift-cards', 'E-Commerce'),
			$this->trigger('ecommerce.gift_card_redeemed', 'Gift Card Redeemed', 'iikiti-ecommerce-gift-cards', 'E-Commerce'),
			$this->trigger('ecommerce.subscription_created', 'Subscription Created', 'iikiti-ecommerce-subscriptions', 'E-Commerce'),
			$this->trigger('ecommerce.subscription_renewed', 'Subscription Renewed', 'iikiti-ecommerce-subscriptions', 'E-Commerce'),
			$this->trigger('ecommerce.subscription_payment_failed', 'Subscription Payment Failed', 'iikiti-ecommerce-subscriptions', 'E-Commerce'),
			$this->trigger('ecommerce.subscription_cancelled', 'Subscription Cancelled', 'iikiti-ecommerce-subscriptions', 'E-Commerce'),
			$this->trigger('ecommerce.cart_abandoned', 'Cart Abandoned', 'iikiti-ecommerce-abandoned-cart', 'E-Commerce'),
			$this->trigger('ecommerce.cart_recovered', 'Cart Recovered', 'iikiti-ecommerce-abandoned-cart', 'E-Commerce'),
			$this->trigger('ecommerce.review_submitted', 'Product Review Submitted', 'iikiti-ecommerce-reviews', 'E-Commerce'),
			$this->trigger('ecommerce.review_approved', 'Product Review Approved', 'iikiti-ecommerce-reviews', 'E-Commerce'),
			$this->trigger('ecommerce.wishlist_item_added', 'Wishlist Item Added', 'iikiti-ecommerce-wishlists', 'E-Commerce'),
			$this->trigger('frontend.wishlist.updated', 'Wishlist Updated (Browser)', 'iikiti-ecommerce-wishlists', 'Front-End Triggers', [PipelineExecutionMode::FRONTEND], PipelineAccessPolicy::PUBLIC),

			// Tier 5: Content, Media, CDN, Privacy & Operations
			$this->trigger('comments.submitted', 'Comment Submitted', 'iikiti-comments', 'Comments'),
			$this->trigger('comments.approved', 'Comment Approved', 'iikiti-comments', 'Comments'),
			$this->trigger('comments.flagged', 'Comment Flagged', 'iikiti-comments', 'Comments'),
			$this->trigger('content_health.stale_detected', 'Stale Content Detected', 'iikiti-content-health', 'Content'),
			$this->trigger('content_health.broken_link_found', 'Broken Link Found', 'iikiti-content-health', 'Content'),
			$this->trigger('content_opt.score_below_threshold', 'Optimization Score Below Threshold', 'iikiti-content-optimization', 'Content'),
			$this->trigger('dam.enrichment_completed', 'DAM AI Enrichment Completed', 'iikiti-dam-enrichment', 'Digital Assets'),
			$this->trigger('privacy.dsar_requested', 'DSAR Requested', 'iikiti-privacy-dsar', 'Privacy'),
			$this->trigger('privacy.dsar_completed', 'DSAR Completed', 'iikiti-privacy-dsar', 'Privacy'),
			$this->trigger('privacy.retention_expired', 'Retention Policy Expired', 'iikiti-privacy-dsar', 'Privacy'),
			$this->trigger('consent.preferences_updated', 'Consent Preferences Updated', 'consent-management', 'Privacy'),
			$this->trigger('consent.withdrawn', 'Consent Withdrawn', 'consent-management', 'Privacy'),
			$this->trigger('redirects.404_threshold_reached', '404 Threshold Reached', 'iikiti-redirects', 'SEO & Routing'),
			$this->trigger('experiments.winner_reached', 'Experiment Winner Reached', 'iikiti-experiments', 'Experiments'),
			$this->trigger('experiments.conversion_recorded', 'Experiment Conversion Recorded', 'iikiti-experiments', 'Experiments'),
			$this->trigger('csp.violation_spike', 'CSP Violation Spike', 'iikiti-csp-reporting', 'Security'),
			$this->trigger('telemetry.threshold_breached', 'Telemetry Threshold Breached', 'iikiti-telemetry', 'Operations'),
			$this->trigger('media_av.transcode_completed', 'Media Transcode Completed', 'iikiti-media-av', 'Media'),
			$this->trigger('media_av.transcode_failed', 'Media Transcode Failed', 'iikiti-media-av', 'Media'),
			$this->trigger('locations.updated', 'Business Location Updated', 'iikiti-business-locations', 'Content'),
		];
	}

	/**
	 * @return list<PipelineActionDescriptor>
	 */
	public function getActions(): array
	{
		return [
			// Tier 1: MFA & SSO
			$this->mfaAction('mfa.verify_totp', 'Verify TOTP Code', 'iikiti-mfa-totp'),
			$this->mfaAction('mfa.verify_email', 'Verify Email Code', 'iikiti-mfa-email'),
			$this->mfaAction('mfa.verify_backup_code', 'Verify Backup Code', 'iikiti-mfa-backup-codes'),
			$this->mfaAction('mfa.verify_webauthn', 'Verify WebAuthn Passkey', 'iikiti-mfa-webauthn'),
			$this->action('sso.map_claims_to_user', 'Map SSO Claims to User', 'iikiti-sso-oidc', 'Authentication', [PipelineExecutionMode::INTERACTIVE]),
			$this->action('sso.sync_roles', 'Sync SSO Roles', 'iikiti-sso-oidc', 'Authentication', [PipelineExecutionMode::INTERACTIVE, PipelineExecutionMode::ASYNC]),
			$this->action('scim.sync_role_mapping', 'Sync SCIM Role Mapping', 'iikiti-sso-scim', 'Identity'),

			// Tier 2: Forms & Anti-Spam
			$this->action('forms.render_page', 'Render Multi-Page Form Step', 'iikiti-forms', 'Forms', [PipelineExecutionMode::INTERACTIVE], isInteractiveStep: true),
			$this->action('forms.validate_payload', 'Validate Form Payload', 'iikiti-forms', 'Forms', [PipelineExecutionMode::INTERACTIVE, PipelineExecutionMode::ASYNC]),
			$this->action('forms.spam_check', 'Evaluate Form Spam Pipeline', 'iikiti-forms', 'Forms'),
			$this->action('forms.persist_submission', 'Persist Form Submission', 'iikiti-forms', 'Forms'),
			$this->action('forms.map_to_object', 'Map Submission to Content Object', 'iikiti-forms', 'Forms'),
			$this->action('forms.resolve_confirmation', 'Resolve Form Confirmation', 'iikiti-forms', 'Forms', [PipelineExecutionMode::INTERACTIVE]),
			$this->action('forms.mark_partial_completed', 'Mark Partial Submission Completed', 'iikiti-forms-partial', 'Forms'),
			$this->action('forms.track_analytics_event', 'Track Form Analytics Event', 'iikiti-forms-analytics', 'Forms', consentCategories: ['analytics']),
			$this->action('forms.zapier.catch_hook', 'Send to Zapier Catch Hook', 'iikiti-forms-zapier', 'Integrations', isOutbound: true, outboundType: 'webhook'),
			$this->action('forms.constant_contact.subscribe', 'Subscribe to Constant Contact', 'iikiti-forms-constant-contact', 'Integrations', isOutbound: true, outboundType: 'integration', consentCategories: ['marketing']),
			$this->action('captcha.verify_challenge', 'Verify CAPTCHA Challenge', 'iikiti-captcha', 'Security', [PipelineExecutionMode::INTERACTIVE, PipelineExecutionMode::ASYNC]),
			$this->action('spam.akismet_check', 'Akismet Spam Check', 'iikiti-spam-akismet', 'Security'),

			// Tier 3: Communications, Webhooks & Connectors
			$this->action('comm.send_template_email', 'Send Communications Template Email', 'iikiti-communications', 'Communications', isOutbound: true, outboundType: 'email_notification'),
			$this->action('comm.add_to_list', 'Add Recipient to List', 'iikiti-communications', 'Communications'),
			$this->action('comm.enroll_drip', 'Enroll in Drip Sequence', 'iikiti-communications', 'Communications'),
			$this->action('comm.suppress_recipient', 'Suppress Email Recipient', 'iikiti-communications', 'Communications'),
			$this->action('webhooks.dispatch_signed', 'Dispatch Signed Webhook', 'iikiti-webhooks', 'Webhooks', isOutbound: true, outboundType: 'webhook'),
			$this->action('connector.slack.send_alert', 'Send Slack Alert', 'iikiti-connector-slack', 'Connectors', isOutbound: true, outboundType: 'integration'),
			$this->action('connector.teams.send_alert', 'Send Microsoft Teams Alert', 'iikiti-connector-teams', 'Connectors', isOutbound: true, outboundType: 'integration'),
			$this->action('connector.hubspot.upsert_contact', 'Upsert HubSpot Contact', 'iikiti-connector-hubspot', 'Connectors', isOutbound: true, outboundType: 'integration'),
			$this->action('connector.salesforce.upsert_lead', 'Upsert Salesforce Lead', 'iikiti-connector-salesforce', 'Connectors', isOutbound: true, outboundType: 'integration'),
			$this->action('connector.quickbooks.push_order', 'Push Order to QuickBooks', 'iikiti-connector-quickbooks', 'Connectors', isOutbound: true, outboundType: 'integration'),
			$this->action('connector.xero.push_order', 'Push Order to Xero', 'iikiti-connector-xero', 'Connectors', isOutbound: true, outboundType: 'integration'),

			// Tier 4: E-Commerce Suite
			$this->action('ecommerce.update_customer_meta', 'Update Customer Metadata', 'iikiti-ecommerce-core', 'E-Commerce'),
			$this->action('ecommerce.update_product_status', 'Update Product Status', 'iikiti-ecommerce-catalog', 'E-Commerce'),
			$this->action('ecommerce.step_shipping', 'Checkout Shipping Step', 'iikiti-ecommerce-checkout', 'E-Commerce', [PipelineExecutionMode::INTERACTIVE], isInteractiveStep: true),
			$this->action('ecommerce.step_payment', 'Checkout Payment Step', 'iikiti-ecommerce-checkout', 'E-Commerce', [PipelineExecutionMode::INTERACTIVE], isInteractiveStep: true),
			$this->action('ecommerce.create_order', 'Create Order', 'iikiti-ecommerce-checkout', 'E-Commerce', [PipelineExecutionMode::INTERACTIVE, PipelineExecutionMode::ASYNC]),
			$this->action('ecommerce.capture_payment', 'Capture Payment', 'iikiti-ecommerce-payments', 'E-Commerce'),
			$this->action('ecommerce.stripe.charge', 'Stripe Charge', 'iikiti-ecommerce-stripe', 'E-Commerce', isOutbound: true, outboundType: 'integration'),
			$this->action('ecommerce.paypal.capture', 'PayPal Capture', 'iikiti-ecommerce-paypal', 'E-Commerce', isOutbound: true, outboundType: 'integration'),
			$this->action('ecommerce.adyen.authorize', 'Adyen Authorize', 'iikiti-ecommerce-adyen', 'E-Commerce', isOutbound: true, outboundType: 'integration'),
			$this->action('ecommerce.square.charge', 'Square Charge', 'iikiti-ecommerce-square', 'E-Commerce', isOutbound: true, outboundType: 'integration'),
			$this->action('ecommerce.reserve_stock', 'Reserve Inventory Stock', 'iikiti-ecommerce-inventory', 'E-Commerce'),
			$this->action('ecommerce.calculate_rates', 'Calculate Shipping Rates', 'iikiti-ecommerce-shipping', 'E-Commerce'),
			$this->action('ecommerce.calculate_tax', 'Calculate Order Tax', 'iikiti-ecommerce-tax', 'E-Commerce'),
			$this->action('ecommerce.evaluate_promotions', 'Evaluate Promotions', 'iikiti-ecommerce-promotions', 'E-Commerce'),
			$this->action('ecommerce.issue_gift_card', 'Issue Gift Card', 'iikiti-ecommerce-gift-cards', 'E-Commerce'),
			$this->action('ecommerce.dunning_notify', 'Send Subscription Dunning Notice', 'iikiti-ecommerce-subscriptions', 'E-Commerce', isOutbound: true, outboundType: 'email_notification'),
			$this->action('ecommerce.send_recovery_email', 'Send Abandoned Cart Recovery Email', 'iikiti-ecommerce-abandoned-cart', 'E-Commerce', isOutbound: true, outboundType: 'email_notification', consentCategories: ['marketing']),
			$this->action('ecommerce.request_verified_review', 'Request Verified-Buyer Review', 'iikiti-ecommerce-reviews', 'E-Commerce', isOutbound: true, outboundType: 'email_notification'),
			$this->action('ecommerce.notify_back_in_stock', 'Notify Wishlist Back-in-Stock', 'iikiti-ecommerce-wishlists', 'E-Commerce', isOutbound: true, outboundType: 'email_notification'),

			// Tier 5: Content, Media, CDN, Privacy & Operations
			$this->action('comments.moderate', 'Moderate Comment', 'iikiti-comments', 'Comments'),
			$this->action('comments.notify_subscribers', 'Notify Comment Subscribers', 'iikiti-comments', 'Comments', isOutbound: true, outboundType: 'email_notification'),
			$this->action('content_health.run_audit', 'Run Content Health Audit', 'iikiti-content-health', 'Content'),
			$this->action('content_opt.analyze_page', 'Analyze Page Optimization', 'iikiti-content-optimization', 'Content'),
			$this->action('dam.enrich_asset_ai', 'AI Enrich Digital Asset', 'iikiti-dam-enrichment', 'Digital Assets'),
			$this->action('ai.generate_summary', 'AI Generate Summary', 'iikiti-ai-authoring', 'AI'),
			$this->action('cdn.cloudflare.purge_urls', 'Cloudflare Purge URLs', 'iikiti-cdn-cloudflare', 'CDN', isOutbound: true, outboundType: 'integration'),
			$this->action('cdn.fastly.purge_keys', 'Fastly Purge Surrogate Keys', 'iikiti-cdn-fastly', 'CDN', isOutbound: true, outboundType: 'integration'),
			$this->action('cdn.varnish.purge_xkey', 'Varnish Purge xkey', 'iikiti-cdn-varnish', 'CDN', isOutbound: true, outboundType: 'integration'),
			$this->action('cdn.webhook.purge', 'CDN Webhook Purge', 'iikiti-cdn-webhook', 'CDN', isOutbound: true, outboundType: 'webhook'),
			$this->action('privacy.export_user_data', 'Export User DSAR Data', 'iikiti-privacy-dsar', 'Privacy'),
			$this->action('privacy.anonymize_user', 'Anonymize User Data', 'iikiti-privacy-dsar', 'Privacy'),
			$this->action('consent.record_proof', 'Record Consent Proof', 'consent-management', 'Privacy'),
			$this->action('redirects.create_redirect', 'Create URL Redirect', 'iikiti-redirects', 'SEO & Routing'),
			$this->action('experiments.promote_variant', 'Promote Experiment Variant', 'iikiti-experiments', 'Experiments'),
			$this->action('attribution.attach_utm_context', 'Attach UTM Attribution', 'iikiti-marketing-attribution', 'Marketing', [PipelineExecutionMode::ASYNC, PipelineExecutionMode::FRONTEND]),
			$this->action('feeds.invalidate_feed_cache', 'Invalidate RSS/Podcast Feed Cache', 'iikiti-feeds', 'Content'),
			$this->action('search.reindex_embeddings', 'Reindex Semantic Search Embeddings', 'iikiti-semantic-search', 'Search'),
			$this->action('csp.notify_security_team', 'Notify Security Team (CSP)', 'iikiti-csp-reporting', 'Security', isOutbound: true, outboundType: 'email_notification'),
			$this->action('telemetry.emit_metric', 'Emit Telemetry Metric', 'iikiti-telemetry', 'Operations'),
			$this->action('storage.s3.sync_object', 'Sync Object to S3 Storage', 'iikiti-storage-s3', 'Storage'),
			$this->action('media_av.transcode_video', 'Transcode Audio/Video Asset', 'iikiti-media-av', 'Media'),
			$this->action('locations.sync_directory', 'Sync Business Location Directory', 'iikiti-business-locations', 'Content'),
			$this->action('embeds.resolve_oembed', 'Resolve oEmbed (Consent-Wrapped)', 'iikiti-embeds', 'Content'),
		];
	}

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return new class($this->eventDispatcher) implements PipelineActionHandlerInterface {
			public function __construct(private readonly ?EventDispatcherInterface $dispatcher)
			{
			}

			public function execute(PipelineNodeContext $context): PipelineNodeResult
			{
				if (null !== $this->dispatcher) {
					$event = new PipelineActionDispatchedEvent($context);
					$this->dispatcher->dispatch($event, 'iikiti.pipeline.action.' . $context->nodeKey);
					if ($event->isHandled() && null !== $event->getResult()) {
						return $event->getResult();
					}
				}

				return PipelineNodeResult::throwError(
					'action_handler_not_bound',
					sprintf('No plugin listener handled action "%s".', $context->nodeKey),
				);
			}
		};
	}

	/**
	 * @param list<PipelineExecutionMode> $modes
	 */
	private function trigger(
		string $key,
		string $label,
		string $pluginSlug,
		string $group,
		array $modes = [PipelineExecutionMode::ASYNC],
		PipelineAccessPolicy $accessPolicy = PipelineAccessPolicy::INTERNAL_ONLY,
	): PipelineTriggerDescriptor {
		return new PipelineTriggerDescriptor(
			key: $key,
			label: $label,
			pluginSlug: $pluginSlug,
			group: $group,
			executionModes: $modes,
			outputSockets: [
				new PipelineSocketDefinition('payload', 'Payload', 'output', 'core.record', maxConnections: null),
			],
			accessPolicy: $accessPolicy,
		);
	}

	private function mfaAction(string $key, string $label, string $pluginSlug): PipelineActionDescriptor
	{
		return new PipelineActionDescriptor(
			key: $key,
			label: $label,
			kind: PipelineNodeKind::ACTION,
			pluginSlug: $pluginSlug,
			group: 'Authentication',
			executionModes: [PipelineExecutionMode::INTERACTIVE],
			inputSockets: [
				new PipelineSocketDefinition('session', 'Auth Session', 'input', 'core.auth_session', required: true, sensitive: true),
			],
			outputSockets: [
				new PipelineSocketDefinition('proof', 'MFA Proof', 'output', 'core.mfa_proof', maxConnections: null, sensitive: true),
			],
			isInteractiveStep: true,
		);
	}

	/**
	 * @param list<PipelineExecutionMode> $modes
	 * @param list<string>                $consentCategories
	 */
	private function action(
		string $key,
		string $label,
		string $pluginSlug,
		string $group,
		array $modes = [PipelineExecutionMode::ASYNC],
		bool $isInteractiveStep = false,
		bool $isOutbound = false,
		?string $outboundType = null,
		array $consentCategories = [],
	): PipelineActionDescriptor {
		return new PipelineActionDescriptor(
			key: $key,
			label: $label,
			kind: PipelineNodeKind::ACTION,
			pluginSlug: $pluginSlug,
			group: $group,
			executionModes: $modes,
			inputSockets: [
				new PipelineSocketDefinition('in', 'Input', 'input', 'core.any', maxConnections: null),
			],
			outputSockets: [
				new PipelineSocketDefinition('out', 'Output', 'output', 'core.record', maxConnections: null),
			],
			isInteractiveStep: $isInteractiveStep,
			isOutboundChannel: $isOutbound,
			outboundChannelType: $outboundType,
			requiredConsentCategories: $consentCategories,
		);
	}
}
