<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\EcommerceTaxProviders\Contract\VatValidationResult;
use iikiti\Extension\EcommerceTaxProviders\Entity\VatValidationCache;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Automated EU VIES & UK HMRC VAT ID validation with format pre-check, DB caching,
 * cross-border B2B reverse-charge eligibility evaluation, and fail-closed outage handling.
 */
final class VatValidationService
{
	public const VIES_ENDPOINT = 'https://ec.europa.eu/taxation_customs/vies/rest-api/check-vat-number';
	public const HMRC_ENDPOINT_TEMPLATE = 'https://api.service.hmrc.gov.uk/organisations/vat/check-vat-number/lookup/%s';

	public const VALID_TTL_SECONDS = 86400;
	public const INVALID_TTL_SECONDS = 3600;

	/** @var array<string, string> */
	private const VAT_PATTERNS = [
		'AT' => '/^U\d{8}$/',
		'BE' => '/^[01]\d{9}$/',
		'BG' => '/^\d{9,10}$/',
		'CY' => '/^\d{8}[A-Z]$/',
		'CZ' => '/^\d{8,10}$/',
		'DE' => '/^\d{9}$/',
		'DK' => '/^\d{8}$/',
		'EE' => '/^\d{9}$/',
		'EL' => '/^\d{9}$/',
		'ES' => '/^[A-Z0-9]\d{7}[A-Z0-9]$/',
		'FI' => '/^\d{8}$/',
		'FR' => '/^[A-Z0-9]{2}\d{9}$/',
		'GB' => '/^(\d{9}|\d{12}|GD\d{3}|HA\d{3})$/',
		'HR' => '/^\d{11}$/',
		'HU' => '/^\d{8}$/',
		'IE' => '/^(\d{7}[A-Z]{1,2}|\d[A-Z+*]\d{5}[A-Z])$/',
		'IT' => '/^\d{11}$/',
		'LT' => '/^(\d{9}|\d{12})$/',
		'LU' => '/^\d{8}$/',
		'LV' => '/^\d{11}$/',
		'MT' => '/^\d{8}$/',
		'NL' => '/^\d{9}B\d{2}$/',
		'PL' => '/^\d{10}$/',
		'PT' => '/^\d{9}$/',
		'RO' => '/^\d{2,10}$/',
		'SE' => '/^\d{12}$/',
		'SI' => '/^\d{8}$/',
		'SK' => '/^\d{10}$/',
		'XI' => '/^(\d{9}|\d{12}|GD\d{3}|HA\d{3})$/',
	];

	/** @var list<string> */
	private const EU_COUNTRIES = [
		'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
		'FI', 'FR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
		'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK', 'XI',
	];

	public function __construct(
		private readonly HttpClientInterface $httpClient,
		private readonly EntityManagerInterface $entityManager,
		private readonly TaxProviderCredentialResolver $credentialResolver,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?ProfilerTimer $profilerTimer = null,
	) {
	}

	/**
	 * Splits and normalizes a raw VAT ID (e.g. "DE 123 456 789" -> ["DE", "123456789"]).
	 *
	 * @return array{0: string, 1: string}|null
	 */
	public function parseVatId(string $rawVatId, ?string $fallbackCountry = null): ?array
	{
		$clean = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', trim($rawVatId)));
		if (strlen($clean) < 4) {
			return null;
		}
		$prefix = substr($clean, 0, 2);
		if ('GR' === $prefix) {
			$prefix = 'EL';
			$number = substr($clean, 2);
		} elseif (isset(self::VAT_PATTERNS[$prefix])) {
			$number = substr($clean, 2);
		} elseif (null !== $fallbackCountry) {
			$cc = strtoupper(trim($fallbackCountry));
			$prefix = 'GR' === $cc ? 'EL' : $cc;
			$number = $clean;
		} else {
			return null;
		}

		if (!isset(self::VAT_PATTERNS[$prefix]) || 1 !== preg_match(self::VAT_PATTERNS[$prefix], $number)) {
			return null;
		}

		return [$prefix, $number];
	}

	public function isReverseChargeEligible(
		bool $valid,
		string $vatCountryCode,
		?string $buyerCountry,
		?string $sellerCountry,
		bool $reverseChargeEnabled,
	): bool {
		if (!$valid || !$reverseChargeEnabled || null === $sellerCountry || '' === trim($sellerCountry) || null === $buyerCountry || '' === trim($buyerCountry)) {
			return false;
		}
		$vatCc = strtoupper(trim($vatCountryCode));
		$buyer = strtoupper(trim($buyerCountry));
		$seller = strtoupper(trim($sellerCountry));
		if ('GR' === $vatCc) {
			$vatCc = 'EL';
		}
		if ('GR' === $buyer) {
			$buyer = 'EL';
		}
		if ('GR' === $seller) {
			$seller = 'EL';
		}
		// Prevent tax evasion: the shipping destination country MUST match the VAT ID's country prefix.
		if ($vatCc !== $buyer || $buyer === $seller) {
			return false;
		}

		$buyerInEu = in_array($buyer, self::EU_COUNTRIES, true);
		$sellerInEu = in_array($seller, self::EU_COUNTRIES, true);

		// Cross-border intra-EU B2B reverse charge, or UK/EU cross-border B2B reverse charge.
		return ($buyerInEu && $sellerInEu) || ($buyerInEu && 'GB' === $seller) || ('GB' === $buyer && $sellerInEu);
	}

	public function validate(
		int $siteId,
		string $rawVatId,
		?string $buyerCountry = null,
		?string $sellerCountry = null,
		bool $reverseChargeEnabled = false,
	): VatValidationResult {
		if (null !== $this->profilerTimer) {
			return $this->profilerTimer->measure(
				'iikiti.ecommerce.tax_providers.vat_validate',
				fn (): VatValidationResult => $this->doValidate($siteId, $rawVatId, $buyerCountry, $sellerCountry, $reverseChargeEnabled),
				'ecommerce',
			);
		}

		return $this->doValidate($siteId, $rawVatId, $buyerCountry, $sellerCountry, $reverseChargeEnabled);
	}

	private function doValidate(
		int $siteId,
		string $rawVatId,
		?string $buyerCountry,
		?string $sellerCountry,
		bool $reverseChargeEnabled,
	): VatValidationResult {
		$parsed = $this->parseVatId($rawVatId, $buyerCountry);
		if (null === $parsed) {
			return new VatValidationResult(
				valid: false,
				reverseChargeEligible: false,
				countryCode: strtoupper(trim($buyerCountry ?? '')),
				vatNumber: strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $rawVatId)),
				source: 'format',
				error: 'Invalid EU/UK VAT ID format.',
			);
		}
		[$countryCode, $vatNumber] = $parsed;
		$now = new \DateTimeImmutable();

		$cached = $this->entityManager->getRepository(VatValidationCache::class)->findOneBy([
			'siteId' => $siteId,
			'countryCode' => $countryCode,
			'vatNumber' => $vatNumber,
		]);
		if ($cached instanceof VatValidationCache && $cached->getExpiresAt() > $now) {
			return new VatValidationResult(
				valid: $cached->isValid(),
				reverseChargeEligible: $this->isReverseChargeEligible($cached->isValid(), $countryCode, $buyerCountry, $sellerCountry, $reverseChargeEnabled),
				countryCode: $countryCode,
				vatNumber: $vatNumber,
				source: $cached->getSource(),
				traderName: $cached->getTraderName(),
				traderAddress: $cached->getTraderAddress(),
				requestIdentifier: $cached->getRequestIdentifier(),
				cached: true,
			);
		}

		$result = 'GB' === $countryCode ?
			$this->queryHmrc($siteId, $vatNumber) :
			$this->queryVies($countryCode, $vatNumber);

		if ($result->serviceUnavailable) {
			// Fail closed: never cache outages and never grant reverse-charge zero-rating.
			return $result;
		}

		$ttl = $result->valid ? self::VALID_TTL_SECONDS : self::INVALID_TTL_SECONDS;
		$expiresAt = $now->modify(sprintf('+%d seconds', $ttl));

		// Standalone DBAL upsert avoids flushing unrelated ORM UoW state during checkout and eliminates insert races.
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$conn->executeStatement(
			sprintf(
				'INSERT INTO %s.ecommerce_vat_validations (site_id, country_code, vat_number, valid, trader_name, trader_address, source, request_identifier, validated_at, expires_at) VALUES (:siteId, :cc, :num, :valid, :name, :addr, :src, :reqId, :validatedAt, :expiresAt) ON CONFLICT (site_id, country_code, vat_number) DO UPDATE SET valid = EXCLUDED.valid, trader_name = EXCLUDED.trader_name, trader_address = EXCLUDED.trader_address, source = EXCLUDED.source, request_identifier = EXCLUDED.request_identifier, validated_at = EXCLUDED.validated_at, expires_at = EXCLUDED.expires_at',
				$qSchema,
			),
			[
				'siteId' => $siteId,
				'cc' => $countryCode,
				'num' => $vatNumber,
				'valid' => $result->valid,
				'name' => null !== $result->traderName ? mb_substr(trim($result->traderName), 0, 191) : null,
				'addr' => $result->traderAddress,
				'src' => $result->source,
				'reqId' => null !== $result->requestIdentifier ? substr(trim($result->requestIdentifier), 0, 64) : null,
				'validatedAt' => $now->format('Y-m-d H:i:s'),
				'expiresAt' => $expiresAt->format('Y-m-d H:i:s'),
			],
		);

		$this->auditRecorder?->record(
			summary: sprintf('Validated VAT ID %s%s (%s)', $countryCode, $vatNumber, $result->valid ? 'valid' : 'invalid'),
			action: 'tax_vat_validated',
			objectType: 'ecommerce_vat_validations',
			siteId: $siteId,
		);

		return new VatValidationResult(
			valid: $result->valid,
			reverseChargeEligible: $this->isReverseChargeEligible($result->valid, $countryCode, $buyerCountry, $sellerCountry, $reverseChargeEnabled),
			countryCode: $countryCode,
			vatNumber: $vatNumber,
			source: $result->source,
			traderName: $result->traderName,
			traderAddress: $result->traderAddress,
			requestIdentifier: $result->requestIdentifier,
			cached: false,
		);
	}

	private function queryVies(string $countryCode, string $vatNumber): VatValidationResult
	{
		try {
			if (null === UriHelper::parseAbsoluteAuthorityUrl(self::VIES_ENDPOINT, ['https'], allowCredentials: false)) {
				throw new \RuntimeException('Unsafe VIES URL.');
			}
			$response = $this->httpClient->request('POST', self::VIES_ENDPOINT, [
				'json' => [
					'countryCode' => $countryCode,
					'vatNumber' => $vatNumber,
				],
				'max_redirects' => 0,
				'timeout' => 4.0,
				'headers' => ['Accept' => 'application/json'],
			]);
			$status = $response->getStatusCode();
			if ($status >= 400) {
				return new VatValidationResult(false, false, $countryCode, $vatNumber, 'eu_vies', serviceUnavailable: true, error: 'EU VIES returned HTTP '.$status);
			}
			$data = $response->toArray(false);

			return new VatValidationResult(
				valid: true === ($data['valid'] ?? false),
				reverseChargeEligible: false,
				countryCode: $countryCode,
				vatNumber: $vatNumber,
				source: 'eu_vies',
				traderName: is_string($data['name'] ?? null) ? $data['name'] : null,
				traderAddress: is_string($data['address'] ?? null) ? $data['address'] : null,
				requestIdentifier: is_string($data['requestIdentifier'] ?? null) ? $data['requestIdentifier'] : null,
			);
		} catch (\Throwable $e) {
			return new VatValidationResult(false, false, $countryCode, $vatNumber, 'eu_vies', serviceUnavailable: true, error: 'EU VIES unavailable.');
		}
	}

	private function queryHmrc(int $siteId, string $vatNumber): VatValidationResult
	{
		$url = sprintf(self::HMRC_ENDPOINT_TEMPLATE, rawurlencode($vatNumber));
		$creds = $this->credentialResolver->resolve($siteId, 'uk_hmrc', 'production');
		$headers = ['Accept' => 'application/vnd.hmrc.2.0+json'];
		$token = $creds->getString('access_token');
		if (null !== $token) {
			$headers['Authorization'] = 'Bearer '.$token;
		}

		try {
			if (null === UriHelper::parseAbsoluteAuthorityUrl($url, ['https'], allowCredentials: false)) {
				throw new \RuntimeException('Unsafe HMRC URL.');
			}
			$response = $this->httpClient->request('GET', $url, [
				'headers' => $headers,
				'max_redirects' => 0,
				'timeout' => 4.0,
			]);
			$status = $response->getStatusCode();
			if (404 === $status) {
				return new VatValidationResult(false, false, 'GB', $vatNumber, 'uk_hmrc');
			}
			if ($status >= 400) {
				return new VatValidationResult(false, false, 'GB', $vatNumber, 'uk_hmrc', serviceUnavailable: true, error: 'UK HMRC returned HTTP '.$status);
			}
			$data = $response->toArray(false);
			$target = is_array($data['target'] ?? null) ? $data['target'] : [];
			$name = is_string($target['name'] ?? null) ? $target['name'] : null;
			$address = null;
			if (is_array($target['address'] ?? null)) {
				$parts = array_filter($target['address'], static fn ($v): bool => is_string($v) && '' !== trim($v));
				$address = [] !== $parts ? implode(', ', $parts) : null;
			}

			return new VatValidationResult(
				valid: is_string($target['vatNumber'] ?? null) && '' !== trim($target['vatNumber']),
				reverseChargeEligible: false,
				countryCode: 'GB',
				vatNumber: $vatNumber,
				source: 'uk_hmrc',
				traderName: $name,
				traderAddress: $address,
			);
		} catch (\Throwable $e) {
			return new VatValidationResult(false, false, 'GB', $vatNumber, 'uk_hmrc', serviceUnavailable: true, error: 'UK HMRC unavailable.');
		}
	}
}
