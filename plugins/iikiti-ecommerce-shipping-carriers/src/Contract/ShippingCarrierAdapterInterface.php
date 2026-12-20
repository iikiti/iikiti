<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCarriers\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * SPI implemented by first-party and third-party shipping carrier adapter plugins
 * (e.g., EasyPost, Shippo, UPS, FedEx, USPS, Canada Post, DHL).
 */
#[AutoconfigureTag('iikiti.ecommerce.shipping_carrier_adapter')]
interface ShippingCarrierAdapterInterface
{
	public function getPluginSlug(): string;

	public function getCarrierCode(): string;

	public function getDisplayName(): string;

	public function getCapabilities(): CarrierCapabilities;

	/**
	 * Explicit HTTPS host allowlist for downloading remote carrier label artifacts.
	 *
	 * @return list<string>
	 */
	public function getAllowedLabelHosts(): array;

	/**
	 * @return list<CarrierRateQuote>
	 */
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array;

	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult;

	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool;

	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate;

	/**
	 * @param list<string> $signingSecrets
	 */
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool;

	public function normalizeWebhook(Request $request): ?NormalizedTrackingBatch;
}
