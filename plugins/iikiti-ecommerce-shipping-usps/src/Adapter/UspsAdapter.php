<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingUsps\Adapter;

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
use iikiti\Extension\EcommerceShippingCarriers\Service\CarrierOAuthTokenProvider;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use iikiti\Extension\EcommerceShippingUsps\EcommerceShippingUspsBundle;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class UspsAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const PROD_BASE = 'https://apis.usps.com';
	private const SANDBOX_BASE = 'https://apis-tem.usps.com';

	public function __construct(
		private HttpClientInterface $httpClient,
		private CarrierOAuthTokenProvider $tokenProvider,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingUspsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'usps';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'USPS';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, true, true, true, true, ['pdf', 'zpl']);
	}

	#[\Override]
	public function getAllowedLabelHosts(): array
	{
		return [];
	}

	#[\Override]
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array
	{
		return $this->rateService?->quoteWithAdapter($this, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $configuration) ?? [];
	}

	#[\Override]
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array
	{
		$data = $this->request($credentials, 'POST', '/prices/v3/base-rates/search', $this->token($request->siteId, $credentials), [
			'originZIPCode' => substr($request->origin->postalCode ?? '', 0, 5),
			'destinationZIPCode' => substr($request->destination->postalCode ?? '', 0, 5),
			'weight' => round($request->parcel->weightGrams / 453.592, 2),
			'length' => round($request->parcel->lengthMm / 25.4, 2),
			'width' => round($request->parcel->widthMm / 25.4, 2),
			'height' => round($request->parcel->heightMm / 25.4, 2),
			'mailClass' => 'USPS_GROUND_ADVANTAGE',
		]);

		$price = (float) ($data['totalBasePrice'] ?? 0);
		if ($price <= 0) {
			return [];
		}

		return [
			new CarrierRateQuote(
				serviceCode: 'usps_ground_advantage',
				label: 'USPS Ground Advantage',
				amount: Money::fromMajorFloat($price, 'USD'),
			),
		];
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		try {
			$mailClass = '' !== trim($request->serviceCode) ?
				strtoupper((string) preg_replace('/[^A-Za-z0-9_]/', '_', $request->serviceCode)) :
				'USPS_GROUND_ADVANTAGE';
			$data = $this->request($credentials, 'POST', '/labels/v3/label', $this->token($request->siteId, $credentials), [
				'imageInfo' => ['imageType' => strtoupper($request->labelFormat)],
				'toAddress' => [
					'streetAddress' => $request->destination->line1 ?? '',
					'secondaryAddress' => $request->destination->line2 ?? '',
					'city' => $request->destination->city ?? '',
					'state' => $request->destination->state ?? '',
					'ZIPCode' => substr((string) $request->destination->postalCode, 0, 5),
					'firstName' => $request->destination->name ?? 'Recipient',
				],
				'fromAddress' => [
					'streetAddress' => $request->origin->line1 ?? '',
					'city' => $request->origin->city ?? '',
					'state' => $request->origin->state ?? '',
					'ZIPCode' => substr((string) $request->origin->postalCode, 0, 5),
					'firstName' => $request->origin->name ?? 'Shipper',
				],
				'packageDescription' => [
					'mailClass' => $mailClass,
					'weight' => round($request->parcel->weightGrams / 453.592, 2),
					'length' => round($request->parcel->lengthMm / 25.4, 2),
					'width' => round($request->parcel->widthMm / 25.4, 2),
					'height' => round($request->parcel->heightMm / 25.4, 2),
				],
			]);
			$b64 = is_string($data['labelImage'] ?? null) ? $data['labelImage'] : '';
			$bytes = '' !== $b64 ? base64_decode($b64, true) : false;

			return new CarrierLabelResult(
				success: false !== $bytes && '' !== $bytes,
				externalShipmentId: is_string($data['trackingNumber'] ?? null) ? $data['trackingNumber'] : null,
				trackingNumber: is_string($data['trackingNumber'] ?? null) ? $data['trackingNumber'] : null,
				labelFormat: strtolower($request->labelFormat),
				labelBytes: false !== $bytes ? $bytes : null,
			);
		} catch (\Throwable $e) {
			return new CarrierLabelResult(false, errorMessage: $e->getMessage());
		}
	}

	#[\Override]
	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool
	{
		try {
			$this->request($credentials, 'DELETE', '/labels/v3/label/'.rawurlencode($externalShipmentId), $this->token($siteId, $credentials));

			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$data = $this->request($credentials, 'GET', '/tracking/v3/tracking/'.rawurlencode($trackingNumber), $this->token($siteId, $credentials));
			$raw = strtoupper((string) ($data['statusCategory'] ?? 'IN TRANSIT'));
			$status = match (true) {
				str_contains($raw, 'DELIVERED') => 'delivered',
				str_contains($raw, 'RETURN') => 'return_to_sender',
				str_contains($raw, 'ALERT') => 'exception',
				default => 'in_transit',
			};

			return new NormalizedTrackingUpdate($trackingNumber, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		$provided = $request->headers->get('X-USPS-Signature', '');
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
		if (!is_array($data) || !is_string($data['trackingNumber'] ?? null)) {
			return null;
		}
		$raw = strtoupper((string) ($data['statusCategory'] ?? 'IN TRANSIT'));
		$status = str_contains($raw, 'DELIVERED') ? 'delivered' : 'in_transit';
		$eventId = is_string($data['eventId'] ?? null) ? $data['eventId'] : hash('sha256', $request->getContent());

		return new NormalizedTrackingBatch([
			new NormalizedTrackingEvent($eventId, $data['trackingNumber'], $status, new \DateTimeImmutable(), $raw),
		]);
	}

	private function baseUrl(CarrierCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	private function token(int $siteId, CarrierCredentials $credentials): string
	{
		return $this->tokenProvider->getToken(
			$siteId,
			'usps',
			$this->baseUrl($credentials).'/oauth2/v3/token',
			$credentials,
		);
	}

	/**
	 * @param array<string, mixed>|null $json
	 *
	 * @return array<string, mixed>
	 */
	private function request(CarrierCredentials $credentials, string $method, string $path, string $token, ?array $json = null): array
	{
		$url = $this->baseUrl($credentials).$path;
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe USPS URL.');
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'],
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
			throw new \RuntimeException('USPS API error: HTTP '.$status);
		}

		return $data;
	}
}
