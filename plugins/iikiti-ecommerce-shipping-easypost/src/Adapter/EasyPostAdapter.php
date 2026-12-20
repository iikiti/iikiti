<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingEasyPost\Adapter;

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
use iikiti\Extension\EcommerceShippingEasyPost\EcommerceShippingEasyPostBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class EasyPostAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const API_BASE = 'https://api.easypost.com/v2';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingEasyPostBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'easypost';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'EasyPost';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, true, true, true, true, ['pdf', 'zpl', 'png']);
	}

	#[\Override]
	public function getAllowedLabelHosts(): array
	{
		return ['easypost-files.s3.us-west-2.amazonaws.com'];
	}

	#[\Override]
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array
	{
		return $this->rateService?->quoteWithAdapter($this, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $configuration) ?? [];
	}

	#[\Override]
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array
	{
		$auth = $this->authHeader($credentials);
		$data = $this->request('POST', '/shipments', $auth, [
			'shipment' => [
				'to_address' => [
					'street1' => $request->destination->line1 ?? '',
					'city' => $request->destination->city ?? '',
					'state' => $request->destination->state ?? '',
					'zip' => $request->destination->postalCode ?? '',
					'country' => $request->destination->country,
				],
				'from_address' => [
					'street1' => $request->origin->line1 ?? '',
					'city' => $request->origin->city ?? '',
					'state' => $request->origin->state ?? '',
					'zip' => $request->origin->postalCode ?? '',
					'country' => $request->origin->country,
				],
				'parcel' => [
					'weight' => round($request->parcel->weightGrams / 28.3495, 2),
					'length' => round($request->parcel->lengthMm / 25.4, 2),
					'width' => round($request->parcel->widthMm / 25.4, 2),
					'height' => round($request->parcel->heightMm / 25.4, 2),
				],
			],
		]);

		$quotes = [];
		if (is_array($data['rates'] ?? null)) {
			foreach ($data['rates'] as $rate) {
				if (!is_array($rate) || !isset($rate['rate'])) {
					continue;
				}
				$carrier = is_string($rate['carrier'] ?? null) ? $rate['carrier'] : 'Carrier';
				$service = is_string($rate['service'] ?? null) ? $rate['service'] : 'Standard';
				$currency = is_string($rate['currency'] ?? null) ? strtoupper($rate['currency']) : $request->currencyCode;
				$quotes[] = new CarrierRateQuote(
					serviceCode: strtolower($carrier.'_'.$service),
					label: trim($carrier.' '.$service),
					amount: Money::fromMajorFloat(max(0.0, (float) $rate['rate']), $currency),
					rateId: is_string($rate['id'] ?? null) ? $rate['id'] : null,
					estimatedDays: isset($rate['delivery_days']) ? (int) $rate['delivery_days'] : null,
				);
			}
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		if (null === $request->externalShipmentId || null === $request->rateId) {
			return new CarrierLabelResult(false, errorMessage: 'EasyPost externalShipmentId and rateId are required.');
		}
		try {
			$data = $this->request('POST', '/shipments/'.rawurlencode($request->externalShipmentId).'/buy', $this->authHeader($credentials), [
				'rate' => ['id' => $request->rateId],
				'label_format' => strtoupper($request->labelFormat),
			]);
			$postage = is_array($data['postage_label'] ?? null) ? $data['postage_label'] : [];
			$selectedRate = is_array($data['selected_rate'] ?? null) ? $data['selected_rate'] : [];
			$cost = isset($selectedRate['rate']) ? Money::fromMajorFloat(max(0.0, (float) $selectedRate['rate']), strtoupper((string) ($selectedRate['currency'] ?? $request->currencyCode))) : null;

			return new CarrierLabelResult(
				success: true,
				externalShipmentId: is_string($data['id'] ?? null) ? $data['id'] : $request->externalShipmentId,
				externalRateId: $request->rateId,
				trackingNumber: is_string($data['tracking_code'] ?? null) ? $data['tracking_code'] : null,
				trackingUrl: is_array($data['tracker'] ?? null) && is_string($data['tracker']['public_url'] ?? null) ? $data['tracker']['public_url'] : null,
				labelFormat: strtolower($request->labelFormat),
				labelUrl: is_string($postage['label_url'] ?? null) ? $postage['label_url'] : null,
				cost: $cost,
			);
		} catch (\Throwable $e) {
			return new CarrierLabelResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool
	{
		try {
			$this->request('POST', '/shipments/'.rawurlencode($externalShipmentId).'/refund', $this->authHeader($credentials));

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$data = $this->request('GET', '/trackers?tracking_code='.rawurlencode($trackingNumber), $this->authHeader($credentials));
			$trackers = is_array($data['trackers'] ?? null) ? $data['trackers'] : [];
			$first = is_array($trackers[0] ?? null) ? $trackers[0] : null;
			if (null === $first) {
				return null;
			}
			$status = is_string($first['status'] ?? null) ? strtolower($first['status']) : 'in_transit';

			return new NormalizedTrackingUpdate($trackingNumber, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		$sigHeader = $request->headers->get('X-Hmac-Signature-V2', '');
		if ('' === $sigHeader) {
			return false;
		}
		$provided = str_starts_with($sigHeader, 'hmac-sha256-hex=') ? substr($sigHeader, 16) : $sigHeader;
		$payload = $request->getContent();
		foreach ($signingSecrets as $secret) {
			$expected = hash_hmac('sha256', $payload, $secret);
			if (hash_equals($expected, $provided)) {
				return true;
			}
		}

		return false;
	}

	#[\Override]
	public function normalizeWebhook(Request $request): ?NormalizedTrackingBatch
	{
		$data = json_decode($request->getContent(), true);
		if (!is_array($data) || !is_string($data['id'] ?? null) || !is_array($data['result'] ?? null)) {
			return null;
		}
		$res = $data['result'];
		$tracking = is_string($res['tracking_code'] ?? null) ? $res['tracking_code'] : '';
		$status = is_string($res['status'] ?? null) ? strtolower($res['status']) : 'in_transit';
		if ('' === $tracking) {
			return null;
		}
		try {
			$occurred = is_string($res['updated_at'] ?? null) ? new \DateTimeImmutable($res['updated_at']) : new \DateTimeImmutable();
		} catch (\Throwable) {
			$occurred = new \DateTimeImmutable();
		}

		return new NormalizedTrackingBatch([
			new NormalizedTrackingEvent($data['id'], $tracking, $status, $occurred, $status),
		]);
	}

	private function authHeader(CarrierCredentials $credentials): string
	{
		$apiKey = $credentials->getString('api_key');
		if (null === $apiKey) {
			throw new \RuntimeException('EasyPost api_key is not configured.');
		}

		return 'Basic '.base64_encode($apiKey.':');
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
			throw new \RuntimeException('Unsafe EasyPost URL.');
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
			throw new \RuntimeException('EasyPost API error: HTTP '.$status);
		}

		return $data;
	}
}
