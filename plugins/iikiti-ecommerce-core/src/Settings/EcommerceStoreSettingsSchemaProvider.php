<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;

final readonly class EcommerceStoreSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: 'plugin.iikiti-ecommerce-core',
				label: 'Ecommerce Store Settings',
				scopes: [SettingsScope::Site],
				fields: [
					new SettingsField(key: 'baseCurrency', type: 'string', label: 'Base Currency (ISO 4217)', default: 'USD', order: 10),
					new SettingsField(key: 'taxInclusive', type: 'bool', label: 'Prices Include Tax', default: false, order: 20),
					new SettingsField(key: 'reservationPolicy', type: 'select', label: 'Inventory Reservation Policy', default: StoreSettings::RESERVATION_CHECKOUT, options: [
						['value' => StoreSettings::RESERVATION_CHECKOUT, 'label' => 'On Checkout'],
						['value' => StoreSettings::RESERVATION_CART, 'label' => 'On Add to Cart'],
						['value' => StoreSettings::RESERVATION_PAYMENT_CAPTURE, 'label' => 'On Payment Capture'],
					], order: 30),
					new SettingsField(key: 'reservationTtlSeconds', type: 'int', label: 'Reservation TTL (seconds)', default: 900, min: 60, max: 86400, order: 40),
					new SettingsField(key: 'guestCartTtlDays', type: 'int', label: 'Guest Cart TTL (days)', default: 14, min: 1, max: 365, order: 50),
					new SettingsField(key: 'orderNumberPrefix', type: 'string', label: 'Order Number Prefix', default: 'ORD-', order: 60),
					new SettingsField(key: 'invoiceNumberPrefix', type: 'string', label: 'Invoice Number Prefix', default: 'INV-', order: 70),
					new SettingsField(key: 'orderModificationWindowMinutes', type: 'int', label: 'Order Modification Window (minutes)', default: 30, min: 0, max: 10080, order: 80),
					new SettingsField(key: 'allowOrderAddressChange', type: 'bool', label: 'Allow Self-Service Address Change', default: true, order: 90),
					new SettingsField(key: 'allowOrderPaymentChange', type: 'bool', label: 'Allow Self-Service Payment Retry', default: true, order: 100),
					new SettingsField(key: 'allowOrderSelfCancel', type: 'bool', label: 'Allow Order Self-Cancellation', default: true, order: 110),
					new SettingsField(key: 'allowDigitalOrderSelfCancel', type: 'bool', label: 'Allow Digital Order Self-Cancellation', default: false, order: 120),
					new SettingsField(key: 'priceListResolutionStrategy', type: 'select', label: 'Price List Resolution Strategy', default: StoreSettings::PRICE_LIST_STRATEGY_LOWEST, options: [
						['value' => StoreSettings::PRICE_LIST_STRATEGY_LOWEST, 'label' => 'Lowest Price'],
						['value' => StoreSettings::PRICE_LIST_STRATEGY_HIGHEST_PRIORITY, 'label' => 'Highest Priority'],
					], order: 130),
				],
				pluginSlug: 'iikiti-ecommerce-core',
				description: 'Storefront currency, tax display, inventory reservations, and order modification policies.',
				storageAdapterKey: StoreSettingsStorageAdapter::KEY,
			),
		];
	}
}
