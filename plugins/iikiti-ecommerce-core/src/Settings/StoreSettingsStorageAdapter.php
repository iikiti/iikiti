<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore\Settings;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;
use iikiti\Extension\EcommerceCore\Entity\StoreSettings;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;

final readonly class StoreSettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'ecommerce_store_settings';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private StoreSettingsRepository $repository,
	) {
	}

	#[\Override]
	public function key(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void
	{
		// Serialized by settings_state_meta FOR UPDATE in SettingsManager.
	}

	#[\Override]
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$settings = $this->repository->findOneBy(['siteId' => $targetId]);
		if (!$settings instanceof StoreSettings) {
			return [];
		}

		return [
			'baseCurrency' => $settings->getBaseCurrency(),
			'taxInclusive' => $settings->isTaxInclusive(),
			'reservationPolicy' => $settings->getReservationPolicy(),
			'reservationTtlSeconds' => $settings->getReservationTtlSeconds(),
			'guestCartTtlDays' => $settings->getGuestCartTtlDays(),
			'orderNumberPrefix' => $settings->getOrderNumberPrefix(),
			'invoiceNumberPrefix' => $settings->getInvoiceNumberPrefix(),
			'orderModificationWindowMinutes' => $settings->getOrderModificationWindowMinutes(),
			'allowOrderAddressChange' => $settings->isAllowOrderAddressChange(),
			'allowOrderPaymentChange' => $settings->isAllowOrderPaymentChange(),
			'allowOrderSelfCancel' => $settings->isAllowOrderSelfCancel(),
			'allowDigitalOrderSelfCancel' => $settings->isAllowDigitalOrderSelfCancel(),
			'priceListResolutionStrategy' => $settings->getPriceListResolutionStrategy(),
		];
	}

	#[\Override]
	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void {
		$settings = $this->repository->findOneBy(['siteId' => $targetId]);
		if (!$settings instanceof StoreSettings) {
			$settings = new StoreSettings($targetId);
			$this->entityManager->persist($settings);
		}
		if (is_string($values['baseCurrency'] ?? null)) {
			$settings->setBaseCurrency($values['baseCurrency']);
		}
		if (is_bool($values['taxInclusive'] ?? null)) {
			$settings->setTaxInclusive($values['taxInclusive']);
		}
		if (is_string($values['reservationPolicy'] ?? null)) {
			$settings->setReservationPolicy($values['reservationPolicy']);
		}
		if (is_int($values['reservationTtlSeconds'] ?? null)) {
			$settings->setReservationTtlSeconds($values['reservationTtlSeconds']);
		}
		if (is_int($values['guestCartTtlDays'] ?? null)) {
			$settings->setGuestCartTtlDays($values['guestCartTtlDays']);
		}
		if (is_string($values['orderNumberPrefix'] ?? null)) {
			$settings->setOrderNumberPrefix($values['orderNumberPrefix']);
		}
		if (is_string($values['invoiceNumberPrefix'] ?? null)) {
			$settings->setInvoiceNumberPrefix($values['invoiceNumberPrefix']);
		}
		if (is_int($values['orderModificationWindowMinutes'] ?? null)) {
			$settings->setOrderModificationWindowMinutes($values['orderModificationWindowMinutes']);
		}
		if (is_bool($values['allowOrderAddressChange'] ?? null)) {
			$settings->setAllowOrderAddressChange($values['allowOrderAddressChange']);
		}
		if (is_bool($values['allowOrderPaymentChange'] ?? null)) {
			$settings->setAllowOrderPaymentChange($values['allowOrderPaymentChange']);
		}
		if (is_bool($values['allowOrderSelfCancel'] ?? null)) {
			$settings->setAllowOrderSelfCancel($values['allowOrderSelfCancel']);
		}
		if (is_bool($values['allowDigitalOrderSelfCancel'] ?? null)) {
			$settings->setAllowDigitalOrderSelfCancel($values['allowDigitalOrderSelfCancel']);
		}
		if (is_string($values['priceListResolutionStrategy'] ?? null)) {
			$settings->setPriceListResolutionStrategy($values['priceListResolutionStrategy']);
		}
	}
}
