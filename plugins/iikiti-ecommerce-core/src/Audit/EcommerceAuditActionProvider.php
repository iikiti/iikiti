<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class EcommerceAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'ecom_settings_updated',
			'ecom_store_hours_saved',
			'ecom_currency_saved',
			'ecom_exchange_rate_saved',
			'ecom_product_saved',
			'ecom_product_deleted',
			'ecom_variant_saved',
			'ecom_inventory_adjusted',
			'ecom_stock_reserved',
			'ecom_stock_released',
			'ecom_promotion_saved',
			'ecom_coupon_redeemed',
			'ecom_account_type_saved',
			'ecom_account_type_deleted',
			'ecom_account_assigned',
			'ecom_payment_authorized',
			'ecom_payment_captured',
			'ecom_payment_voided',
			'ecom_payment_refunded',
			'ecom_payment_config_saved',
			'ecom_shipment_created',
			'ecom_shipment_transitioned',
			'ecom_order_placed',
			'ecom_order_transitioned',
			'ecom_order_modified',
			'ecom_order_cancelled',
			'ecom_refund_issued',
			'ecom_credit_memo_issued',
			'ecom_rma_requested',
			'ecom_rma_transitioned',
			'ecom_address_saved',
			'ecom_address_deleted',
			'ecom_invoice_downloaded',
			'ecom_subscription_created',
			'ecom_subscription_transitioned',
			'ecom_subscription_plan_changed',
			'ecom_subscription_usage_recorded',
			'ecom_dunning_schedule_saved',
			'ecom_dunning_schedule_deleted',
			'ecom_dunning_attempt_recorded',
			'ecom_dunning_grace_extended',
			'ecom_dunning_exhausted',
			'ecom_dunning_recovered',
			'ecom_sub_card_tok_issued',
			'ecom_sub_card_updated',
		];
	}
}
