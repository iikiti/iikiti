<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShippingCanadaPost\Adapter;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceShipping\Contract\CarrierApiCalculatorInterface;
use iikiti\Extension\EcommerceShippingCanadaPost\EcommerceShippingCanadaPostBundle;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCapabilities;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierCredentials;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierLabelResult;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateQuote;
use iikiti\Extension\EcommerceShippingCarriers\Contract\CarrierRateRequest;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingBatch;
use iikiti\Extension\EcommerceShippingCarriers\Contract\NormalizedTrackingUpdate;
use iikiti\Extension\EcommerceShippingCarriers\Contract\ShippingCarrierAdapterInterface;
use iikiti\Extension\EcommerceShippingCarriers\Service\LiveCarrierRateService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class CanadaPostAdapter implements ShippingCarrierAdapterInterface, CarrierApiCalculatorInterface
{
	private const PROD_BASE = 'https://soa-gw.canadapost.ca';
	private const SANDBOX_BASE = 'https://ct.soa-gw.canadapost.ca';

	public function __construct(
		private HttpClientInterface $httpClient,
		private ?LiveCarrierRateService $rateService = null,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return EcommerceShippingCanadaPostBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getCarrierCode(): string
	{
		return 'canadapost';
	}

	#[\Override]
	public function getDisplayName(): string
	{
		return 'Canada Post';
	}

	#[\Override]
	public function getCapabilities(): CarrierCapabilities
	{
		return new CarrierCapabilities(true, false, false, false, true, ['pdf', 'zpl']);
	}

	#[\Override]
	public function getAllowedLabelHosts(): array
	{
		return ['soa-gw.canadapost.ca', 'ct.soa-gw.canadapost.ca'];
	}

	#[\Override]
	public function quote(int $siteId, array $destination, int $totalWeightGrams, int $itemCount, string $currencyCode, array $configuration): array
	{
		return $this->rateService?->quoteWithAdapter($this, $siteId, $destination, $totalWeightGrams, $itemCount, $currencyCode, $configuration) ?? [];
	}

	#[\Override]
	public function quoteRates(CarrierRateRequest $request, CarrierCredentials $credentials): array
	{
		$originZip = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $request->origin->postalCode ?? ''));
		$destCountry = strtoupper(trim($request->destination->country));
		$destZip = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $request->destination->postalCode ?? ''));
		$weightKg = number_format(max(0.01, $request->parcel->weightGrams / 1000), 3, '.', '');

		if ('CA' === $destCountry) {
			$destXml = sprintf('<domestic><postal-code>%s</postal-code></domestic>', htmlspecialchars($destZip, ENT_XML1));
		} elseif ('US' === $destCountry) {
			$destXml = sprintf('<united-states><zip-code>%s</zip-code></united-states>', htmlspecialchars(substr($destZip, 0, 5), ENT_XML1));
		} else {
			$destXml = sprintf('<international><country-code>%s</country-code></international>', htmlspecialchars(substr($destCountry, 0, 2), ENT_XML1));
		}

		$xmlBody = sprintf(
			'<?xml version="1.0" encoding="UTF-8"?><mailing-scenario xmlns="http://www.canadapost.ca/ws/ship/rate-v4"><parcel-characteristics><weight>%s</weight></parcel-characteristics><origin-postal-code>%s</origin-postal-code><destination>%s</destination></mailing-scenario>',
			$weightKg,
			htmlspecialchars($originZip, ENT_XML1),
			$destXml,
		);

		$url = $this->baseUrl($credentials).'/rs/ship/price';
		if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
			throw new \RuntimeException('Unsafe Canada Post URL.');
		}
		$response = $this->httpClient->request('POST', $url, [
			'headers' => [
				'Authorization' => $this->authHeader($credentials),
				'Content-Type' => 'application/vnd.cpc.ship.rate-v4+xml',
				'Accept' => 'application/vnd.cpc.ship.rate-v4+xml',
			],
			'body' => $xmlBody,
			'max_redirects' => 0,
			'timeout' => 5.0,
		]);
		if ($response->getStatusCode() >= 400) {
			throw new \RuntimeException('Canada Post API error: HTTP '.$response->getStatusCode());
		}

		$doc = $this->parseXmlSafely($response->getContent(false));
		$quotes = [];
		foreach ($doc->{'price-quote'} ?? [] as $quoteNode) {
			$serviceCode = trim((string) ($quoteNode->{'service-code'} ?? ''));
			$serviceName = trim((string) ($quoteNode->{'service-name'} ?? $serviceCode));
			$due = (float) ($quoteNode->{'price-details'}->due ?? 0);
			if ('' === $serviceCode || $due <= 0) {
				continue;
			}
			$quotes[] = new CarrierRateQuote(
				serviceCode: strtolower($serviceCode),
				label: $serviceName,
				amount: Money::fromMajorFloat($due, 'CAD'),
			);
		}

		return $quotes;
	}

	#[\Override]
	public function purchaseLabel(CarrierLabelRequest $request, CarrierCredentials $credentials): CarrierLabelResult
	{
		return new CarrierLabelResult(false, errorMessage: 'Canada Post label purchase requires customer mailed-by contract configuration.');
	}

	#[\Override]
	public function voidLabel(int $siteId, string $externalShipmentId, CarrierCredentials $credentials): bool
	{
		return false;
	}

	#[\Override]
	public function fetchTracking(int $siteId, string $trackingNumber, CarrierCredentials $credentials): ?NormalizedTrackingUpdate
	{
		try {
			$url = $this->baseUrl($credentials).'/vis/track/pin/'.rawurlencode($trackingNumber).'/detail';
			if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
				throw new \RuntimeException('Unsafe Canada Post URL.');
			}
			$response = $this->httpClient->request('GET', $url, [
				'headers' => ['Authorization' => $this->authHeader($credentials), 'Accept' => 'application/vnd.cpc.track-v2+xml'],
				'max_redirects' => 0,
				'timeout' => 5.0,
			]);
			if ($response->getStatusCode() >= 400) {
				return null;
			}
			$doc = $this->parseXmlSafely($response->getContent(false));
			$eventDesc = strtolower((string) ($doc->{'significant-events'}->occurrence[0]->{'event-description'} ?? ''));
			$status = str_contains($eventDesc, 'delivered') ? 'delivered' : 'in_transit';

			return new NormalizedTrackingUpdate($trackingNumber, $status, []);
		} catch (\Throwable) {
			return null;
		}
	}

	#[\Override]
	public function verifyWebhookRequest(Request $request, array $signingSecrets): bool
	{
		return false;
	}

	#[\Override]
	public function normalizeWebhook(Request $request): ?NormalizedTrackingBatch
	{
		return null;
	}

	/**
	 * XXE-safe XML parser: rejects DOCTYPE/ENTITY declarations before parsing
	 * and disables network access via LIBXML_NONET.
	 */
	public function parseXmlSafely(string $xml): \SimpleXMLElement
	{
		if (str_contains($xml, "\0") || 1 === preg_match('/<!\s*(DOCTYPE|ENTITY)/i', $xml)) {
			throw new \RuntimeException('Rejected unsafe XML payload containing NUL bytes, DOCTYPE, or ENTITY.');
		}
		$previous = libxml_use_internal_errors(true);
		try {
			$dom = new \DOMDocument();
			if (!$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || null !== $dom->doctype) {
				throw new \RuntimeException('Malformed or unsafe Canada Post XML response.');
			}
			$parsed = simplexml_import_dom($dom);
			if (!$parsed instanceof \SimpleXMLElement) {
				throw new \RuntimeException('Malformed Canada Post XML response.');
			}

			return $parsed;
		} finally {
			libxml_clear_errors();
			libxml_use_internal_errors($previous);
		}
	}

	private function baseUrl(CarrierCredentials $credentials): string
	{
		return $credentials->isProduction() ? self::PROD_BASE : self::SANDBOX_BASE;
	}

	private function authHeader(CarrierCredentials $credentials): string
	{
		$user = $credentials->getString('username');
		$pass = $credentials->getString('password');
		if (null === $user || null === $pass) {
			throw new \RuntimeException('Canada Post username and password are required.');
		}

		return 'Basic '.base64_encode($user.':'.$pass);
	}
}
