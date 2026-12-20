<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingShippo\Adapter;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\CarrierApiCalculatorInterface;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCapabilities;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelResult;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateQuote;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingBatch;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingEvent;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingUpdate;
use iikiti\Extension\EcommerceShippingCarriers\Contract\ShippingCarrierAdapterInterface;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use iikiti\Extension\EcommerceShippingShippo\EcommerceShippingShippoBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ShippoAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const API_BASE = 'https://api.goshippo.com';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingShippoBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'shippo';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'Shippo';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, true, true, true, true, ['pdf', 'zpl', 'png']);
	}

	#[\Override]
	public function getAllowedLabelHosts(): array
	{
		return ['deliver.goshippo.com'];
	}

	#[\Override]
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array
	{
		return $this->rateService?->quoteWithAdapter($this, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $configuration) ?? [];
	}

	#[\Override]
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array
	{
		$token = $this->authHeader($credentials);
		$data = $this->request('POST', '/shipments', $token, [
			'address_from' => [
				'street1' => $request->origin->line1 ?? '',
				'city' => $request->origin->city ?? '',
				'state' => $request->origin->state ?? '',
				'zip' => $request->origin->postalCode ?? '',
				'country' => $request->origin->country,
			],
			'address_to' => [
				'street1' => $request->destination->line1 ?? '',
				'city' => $request->destination->city ?? '',
				'state' => $request->destination->state ?? '',
				'zip' => $request->destination->postalCode ?? '',
				'country' => $request->destination->country,
			],
			'parcels' => [
				[
					'length' => (string) round($request->parcel->lengthMm / 10, 1),
					'width' => (string) round($request->parcel->widthMm / 10, 1),
					'height' => (string) round($request->parcel->heightMm / 10, 1),
					'distance_unit' => 'cm',
					'weight' => (string) round($request->parcel->weightGrams / 1000, 3),
					'mass_unit' => 'kg',
				],
			],
			'async' => false,
		]);

		$quotes = [];
		if (is_array($data['rates'] ?? null)) {
			foreach ($data['rates'] as $rate) {
				if (!is_array($rate) || !isset($rate['amount'])) {
					continue;
				}
				$provider = is_string($rate['provider'] ?? null) ? $rate['provider'] : 'Shippo';
				$sl = is_array($rate['servicelevel'] ?? null) ? $rate['servicelevel'] : [];
				$tokenCode = is_string($sl['token'] ?? null) ? $sl['token'] : 'standard';
				$name = is_string($sl['name'] ?? null) ? $sl['name'] : $tokenCode;
				$currency = is_string($rate['currency'] ?? null) ? strtoupper($rate['currency']) : $request->currencyCode;
				$quotes[] = new CarrierRateQuote(
					serviceCode: strtolower($provider.'_'.$tokenCode),
					label: trim($provider.' '.$name),
					amount: Money::fromMajorFloat(max(0.0, (float) $rate['amount']), $currency),
					rateId: is_string($rate['object_id'] ?? null) ? $rate['object_id'] : null,
					estimatedDays: isset($rate['estimated_days']) ? (int) $rate['estimated_days'] : null,
				);
			}
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		if (null === $request->rateId) {
			return new CarrierLabelResult(false, errorMessage: 'Shippo rateId is required.');
		}
		try {
			$data = $this->request('POST', '/transactions', $this->authHeader($credentials), [
				'rate' => $request->rateId,
				'label_file_type' => strtoupper($request->labelFormat),
				'async' => false,
			]);

			return new CarrierLabelResult(
				success: 'SUCCESS' === strtoupper((string) ($data['status'] ?? '')),
				externalShipmentId: is_string($data['object_id'] ?? null) ? $data['object_id'] : null,
				externalRateId: $request->rateId,
				trackingNumber: is_string($data['tracking_number'] ?? null) ? $data['tracking_number'] : null,
				trackingUrl: is_string($data['tracking_url_provider'] ?? null) ? $data['tracking_url_provider'] : null,
				labelFormat: strtolower($request->labelFormat),
				labelUrl: is_string($data['label_url'] ?? null) ? $data['label_url'] : null,
			);
		} catch (\Throwable $e) {
			return new CarrierLabelResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool
	{
		try {
			$this->request('POST', '/refunds', $this->authHeader($credentials), ['transaction' => $externalShipmentId]);

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$carrier = 'shippo';
			$code = $trackingNumber;
			if (str_contains($trackingNumber, ':')) {
				[$carrier, $code] = explode(':', $trackingNumber, 2);
			}
			$data = $this->request('GET', '/tracks/'.rawurlencode($carrier).'/'.rawurlencode($code), $this->authHeader($credentials));
			$ts = is_array($data['tracking_status'] ?? null) ? $data['tracking_status'] : [];
			$status = is_string($ts['status'] ?? null) ? strtolower($ts['status']) : 'in_transit';

			return new NormalizedTrackingUpdate($code, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		// Require header-based HMAC-SHA256 over the raw request body (never accept query-string secrets).
		$provided = $request->headers->get('X-Shippo-Signature', '');
		if ('' === $provided) {
			return false;
		}
		$payload = $request->getContent();
		foreach ($signingSecrets as $secret) {
			if (hash_equals(hash_hmac('sha256', $payload, $secret), $provided)) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function normalizeWebhook(Request $request): ?NormalizedTrackingBatch
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_array($data['data'] ?? null)) {
			return null;
		}
		$d = $data['data'];
		$tracking = is_string($d['tracking_number'] ?? null) ? $d['tracking_number'] : '';
		$ts = is_array($d['tracking_status'] ?? null) ? $d['tracking_status'] : [];
		$rawStatus = is_string($ts['status'] ?? null) ? strtoupper($ts['status']) : 'TRANSIT';
		if ('' === $tracking) {
			return null;
		}
		$status = match ($rawStatus) {
			'DELIVERED' => 'delivered',
			'RETURNED' => 'return_to_sender',
			'FAILURE' => 'exception',
			'PRE_TRANSIT' => 'pre_transit',
			default => 'in_transit',
		};
		$eventId = is_string($ts['object_id'] ?? null) ? $ts['object_id'] : hash('sha256', $request->getContent());
		try {
			$occurred = is_string($ts['status_date'] ?? null) ? new \DateTimeImmutable($ts['status_date']) : new \DateTimeImmutable();
		} catch (\Throwable) {
			$occurred = new \DateTimeImmutable();
		}

		return new NormalizedTrackingBatch([
			new NormalizedTrackingEvent($eventId, $tracking, $status, $occurred, $rawStatus),
		]);
	}

	private function authHeader(CarrierCredentials $credentials): string
	{
		$key = $credentials->getString('api_token');
		if (null === $key) {
			throw new \RuntimeException('Shippo api_token is not configured.');
		}

		return 'ShippoToken '.$key;
	}

	/**
	 * @param array<string, mixed>|null $json
	 *
	 * @return array<string, mixed>
	 */
	private function request(string $method, string $path, string $authHeader, ?array $json = null): array
	{
		$url = self::API_BASE.$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe Shippo URL.');
		}
		$options = [
			'headers' => ['Authorization' => $authHeader, 'Accept' => 'application/json'],
			'max_redirects' => 0,
			'timeout' => 5.0,
		];
		if (null !== $json) {
			$options['json'] = $json;
		}
		$response = $this->httpClient->request($method, $url, $options);
		$status = $response->getStatusCode();
		$data = $response->toArray(false);
		if ($status >= 400) {
			throw new \RuntimeException('Shippo API error: HTTP '.$status);
		}

		return $data;
	}
}
