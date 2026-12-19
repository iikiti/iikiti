<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Service;

use iikiti\CMS\Url\UriHelper;

/**
 * Validates and normalizes Business and BusinessLocation payloads.
 */
final class BusinessLocationValidator
{
	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function validateBusiness(array $input): array
	{
		$companyName = $this->requiredText($input, 'companyName', 200);
		$slug = $this->validateSlug($input['slug'] ?? $this->slugify($companyName));

		return [
			'slug' => $slug,
			'companyName' => $companyName,
			'legalName' => $this->optionalText($input, 'legalName', 200),
			'abbreviation' => $this->optionalText($input, 'abbreviation', 32),
			'dbaName' => $this->optionalText($input, 'dbaName', 200),
			'description' => $this->optionalText($input, 'description', 2000),
			'schemaType' => $this->validateSchemaType($input['schemaType'] ?? 'Organization', 'Organization'),
			'isPrimary' => (bool) ($input['isPrimary'] ?? false),
			'logoAssetId' => $this->optionalPositiveInt($input['logoAssetId'] ?? null),
			'websiteUrl' => $this->optionalUrl($input, 'websiteUrl'),
			'primaryPhone' => $this->optionalPhone($input, 'primaryPhone'),
			'primaryEmail' => $this->optionalEmail($input, 'primaryEmail'),
			'phones' => $this->validatePhones($input['phones'] ?? []),
			'emails' => $this->validateEmails($input['emails'] ?? []),
			'address' => $this->validateAddress($input['address'] ?? []),
			'socialProfiles' => $this->validateUrlList($input['socialProfiles'] ?? [], 'socialProfiles'),
			'identifiers' => $this->validateIdentifiers($input['identifiers'] ?? []),
			'foundingDate' => $this->optionalDate($input, 'foundingDate'),
			'priceRange' => $this->optionalText($input, 'priceRange', 32),
			'customFields' => $this->validateCustomFields($input['customFields'] ?? []),
		];
	}

	/**
	 * @param array<string, mixed> $input
	 *
	 * @return array<string, mixed>
	 */
	public function validateLocation(array $input): array
	{
		$locationName = $this->requiredText($input, 'locationName', 200);
		$slug = $this->validateSlug($input['slug'] ?? $this->slugify($locationName));

		return [
			'businessId' => $this->optionalPositiveInt($input['businessId'] ?? null),
			'slug' => $slug,
			'locationName' => $locationName,
			'branchCode' => $this->optionalText($input, 'branchCode', 64),
			'schemaType' => $this->validateSchemaType($input['schemaType'] ?? 'LocalBusiness', 'LocalBusiness'),
			'isPrimary' => (bool) ($input['isPrimary'] ?? false),
			'address' => $this->validateAddress($input['address'] ?? []),
			'geo' => $this->validateGeo($input['geo'] ?? []),
			'primaryPhone' => $this->optionalPhone($input, 'primaryPhone'),
			'primaryEmail' => $this->optionalEmail($input, 'primaryEmail'),
			'phones' => $this->validatePhones($input['phones'] ?? []),
			'emails' => $this->validateEmails($input['emails'] ?? []),
			'websiteUrl' => $this->optionalUrl($input, 'websiteUrl'),
			'openingHours' => $this->validateOpeningHours($input['openingHours'] ?? []),
			'timezone' => $this->validateTimezone($input['timezone'] ?? null),
			'specialHours' => $this->validateSpecialHours($input['specialHours'] ?? []),
			'serviceArea' => $this->optionalText($input, 'serviceArea', 500),
			'paymentAccepted' => $this->optionalText($input, 'paymentAccepted', 255),
			'currenciesAccepted' => $this->optionalText($input, 'currenciesAccepted', 128),
			'priceRange' => $this->optionalText($input, 'priceRange', 32),
			'imageAssetId' => $this->optionalPositiveInt($input['imageAssetId'] ?? null),
			'sameAs' => $this->validateUrlList($input['sameAs'] ?? [], 'sameAs'),
			'customFields' => $this->validateCustomFields($input['customFields'] ?? []),
		];
	}

	private function slugify(string $value): string
	{
		$slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $value), '-'));

		return '' !== $slug ? substr($slug, 0, 64) : 'default';
	}

	private function validateSlug(mixed $raw): string
	{
		if (!is_string($raw)) {
			throw new \InvalidArgumentException('Slug must be a string.');
		}
		$slug = strtolower(trim($raw));
		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $slug)) {
			throw new \InvalidArgumentException('Slug must match ^[a-z0-9][a-z0-9_-]{0,63}$.');
		}

		return $slug;
	}

	private function validateSchemaType(mixed $raw, string $default): string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return $default;
		}
		$val = trim($raw);
		if (1 !== preg_match('/^[A-Z][A-Za-z0-9]{1,63}$/', $val)) {
			throw new \InvalidArgumentException(sprintf('Invalid schemaType "%s".', $val));
		}

		return $val;
	}

	/** @param array<string, mixed> $input */
	private function requiredText(array $input, string $field, int $maxLength): string
	{
		$val = $this->optionalText($input, $field, $maxLength);
		if ('' === $val) {
			throw new \InvalidArgumentException(sprintf('Field "%s" is required.', $field));
		}

		return $val;
	}

	/** @param array<string, mixed> $input */
	private function optionalText(array $input, string $field, int $maxLength): string
	{
		$raw = $input[$field] ?? null;
		if (null === $raw) {
			return '';
		}
		if (!is_string($raw)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a string.', $field));
		}
		$val = trim($raw);
		if (mb_strlen($val) > $maxLength) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must not exceed %d characters.', $field, $maxLength));
		}

		return $val;
	}

	private function optionalPositiveInt(mixed $raw): ?int
	{
		if (null === $raw || '' === $raw) {
			return null;
		}
		if (!is_numeric($raw) || (int) $raw < 1) {
			throw new \InvalidArgumentException('Identifier must be a positive integer.');
		}

		return (int) $raw;
	}

	private function validateTimezone(mixed $raw): ?string
	{
		if (null === $raw || '' === $raw) {
			return null;
		}
		if (!is_string($raw)) {
			throw new \InvalidArgumentException('timezone must be an IANA timezone string.');
		}
		$tz = trim($raw);
		if (!in_array($tz, \DateTimeZone::listIdentifiers(), true)) {
			throw new \InvalidArgumentException(sprintf('Invalid IANA timezone "%s".', $tz));
		}

		return $tz;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function validateSpecialHours(mixed $raw): array
	{
		if (null === $raw || [] === $raw) {
			return [];
		}
		if (!is_array($raw)) {
			throw new \InvalidArgumentException('specialHours must be an array.');
		}

		$result = [];
		foreach (array_values($raw) as $idx => $entry) {
			if (!is_array($entry)) {
				throw new \InvalidArgumentException(sprintf('specialHours[%d] must be an object.', $idx));
			}
			$validFrom = isset($entry['validFrom']) && is_string($entry['validFrom']) ? trim($entry['validFrom']) : '';
			$validThrough = isset($entry['validThrough']) && is_string($entry['validThrough']) ? trim($entry['validThrough']) : $validFrom;
			if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $validFrom) || 1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/', $validThrough)) {
				throw new \InvalidArgumentException(sprintf('specialHours[%d] requires YYYY-MM-DD validFrom/validThrough.', $idx));
			}
			if ($validThrough < $validFrom) {
				throw new \InvalidArgumentException(sprintf('specialHours[%d].validThrough must be on or after validFrom.', $idx));
			}
			$closed = (bool) ($entry['closed'] ?? false);
			$opens = isset($entry['opens']) && is_string($entry['opens']) ? trim($entry['opens']) : null;
			$closes = isset($entry['closes']) && is_string($entry['closes']) ? trim($entry['closes']) : null;
			if (!$closed) {
				if (null === $opens || null === $closes || 1 !== preg_match('/^\d{2}:\d{2}$/', $opens) || 1 !== preg_match('/^\d{2}:\d{2}$/', $closes)) {
					throw new \InvalidArgumentException(sprintf('specialHours[%d] requires HH:MM opens and closes when not closed.', $idx));
				}
			}
			$result[] = [
				'label' => isset($entry['label']) && is_string($entry['label']) ? mb_substr(trim($entry['label']), 0, 120) : '',
				'validFrom' => $validFrom,
				'validThrough' => $validThrough,
				'closed' => $closed,
				'opens' => $closed ? null : $opens,
				'closes' => $closed ? null : $closes,
			];
		}

		return $result;
	}

	/** @param array<string, mixed> $input */
	private function optionalUrl(array $input, string $field): string
	{
		$val = $this->optionalText($input, $field, 2048);
		if ('' === $val) {
			return '';
		}
		if (null === UriHelper::parseAbsoluteAuthorityUrl($val, ['http', 'https'], allowCredentials: false, maxLength: 2048)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid http(s) URL without credentials.', $field));
		}

		return $val;
	}

	/** @param array<string, mixed> $input */
	private function optionalPhone(array $input, string $field): string
	{
		$val = $this->optionalText($input, $field, 32);
		if ('' === $val) {
			return '';
		}
		$normalized = preg_replace('/[\s().-]+/', '', $val) ?? $val;
		if (1 !== preg_match('/^\+?[0-9]{7,15}$/', $normalized)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid phone number (E.164 recommended).', $field));
		}

		return $val;
	}

	/** @param array<string, mixed> $input */
	private function optionalEmail(array $input, string $field): string
	{
		$val = $this->optionalText($input, $field, 254);
		if ('' === $val) {
			return '';
		}
		if (false === filter_var($val, FILTER_VALIDATE_EMAIL)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be a valid email address.', $field));
		}

		return $val;
	}

	/** @param array<string, mixed> $input */
	private function optionalDate(array $input, string $field): string
	{
		$val = $this->optionalText($input, $field, 10);
		if ('' === $val) {
			return '';
		}
		if (1 !== preg_match('/^\d{4}(-\d{2}(-\d{2})?)?$/', $val)) {
			throw new \InvalidArgumentException(sprintf('Field "%s" must be an ISO 8601 date (YYYY, YYYY-MM, or YYYY-MM-DD).', $field));
		}

		return $val;
	}

	/**
	 * @return list<array{label:string,e164:string,display:string,type:string}>
	 */
	private function validatePhones(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach (array_slice($raw, 0, 20) as $item) {
			if (!is_array($item)) {
				continue;
			}
			$e164 = $this->optionalPhone($item, 'e164');
			$display = $this->optionalText($item, 'display', 40);
			if ('' === $e164 && '' === $display) {
				continue;
			}
			$out[] = [
				'label' => $this->optionalText($item, 'label', 64),
				'e164' => $e164,
				'display' => '' !== $display ? $display : $e164,
				'type' => $this->optionalText($item, 'type', 32),
			];
		}

		return $out;
	}

	/**
	 * @return list<array{label:string,email:string,department:string}>
	 */
	private function validateEmails(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach (array_slice($raw, 0, 20) as $item) {
			if (!is_array($item)) {
				continue;
			}
			$email = $this->optionalEmail($item, 'email');
			if ('' === $email) {
				continue;
			}
			$out[] = [
				'label' => $this->optionalText($item, 'label', 64),
				'email' => $email,
				'department' => $this->optionalText($item, 'department', 64),
			];
		}

		return $out;
	}

	/**
	 * @return array<string, string>
	 */
	private function validateAddress(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$country = strtoupper($this->optionalText($raw, 'addressCountry', 2));
		if ('' !== $country && 1 !== preg_match('/^[A-Z]{2}$/', $country)) {
			throw new \InvalidArgumentException('Address country must be a 2-letter ISO 3166-1 alpha-2 code.');
		}

		return array_filter([
			'streetAddress' => $this->optionalText($raw, 'streetAddress', 200),
			'streetAddress2' => $this->optionalText($raw, 'streetAddress2', 200),
			'addressLocality' => $this->optionalText($raw, 'addressLocality', 120),
			'addressRegion' => $this->optionalText($raw, 'addressRegion', 120),
			'postalCode' => $this->optionalText($raw, 'postalCode', 32),
			'addressCountry' => $country,
			'formattedAddress' => $this->optionalText($raw, 'formattedAddress', 500),
		], static fn (string $v): bool => '' !== $v);
	}

	/**
	 * @return array{latitude?:float,longitude?:float}
	 */
	private function validateGeo(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$lat = $raw['latitude'] ?? null;
		$lng = $raw['longitude'] ?? null;
		if ((null === $lat || '' === $lat) && (null === $lng || '' === $lng)) {
			return [];
		}
		if (!is_numeric($lat) || !is_numeric($lng)) {
			throw new \InvalidArgumentException('Geo coordinates require numeric latitude and longitude.');
		}
		$latF = (float) $lat;
		$lngF = (float) $lng;
		if ($latF < -90.0 || $latF > 90.0 || $lngF < -180.0 || $lngF > 180.0) {
			throw new \InvalidArgumentException('Geo coordinates are out of range.');
		}

		return ['latitude' => $latF, 'longitude' => $lngF];
	}

	/**
	 * @return list<string>
	 */
	private function validateUrlList(mixed $raw, string $field): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		foreach (array_slice($raw, 0, 30) as $url) {
			if (!is_string($url) || '' === trim($url)) {
				continue;
			}
			$trimmed = trim($url);
			if (null === UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['http', 'https'], allowCredentials: false, maxLength: 2048)) {
				throw new \InvalidArgumentException(sprintf('Field "%s" contains invalid URL "%s".', $field, $trimmed));
			}
			$out[] = $trimmed;
		}

		return $out;
	}

	/**
	 * @return array<string, string>
	 */
	private function validateIdentifiers(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$allowed = ['taxId', 'vatId', 'duns', 'naics', 'isicV4', 'leiCode'];
		$out = [];
		foreach ($allowed as $key) {
			$val = $this->optionalText($raw, $key, 64);
			if ('' !== $val) {
				$out[$key] = $val;
			}
		}

		return $out;
	}

	/**
	 * @return list<array{days:list<string>,opens:string,closes:string}>
	 */
	private function validateOpeningHours(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$validDays = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
		$out = [];
		foreach (array_slice($raw, 0, 14) as $entry) {
			if (!is_array($entry)) {
				continue;
			}
			$days = is_array($entry['days'] ?? null) ? array_values(array_intersect($entry['days'], $validDays)) : [];
			$opens = $this->optionalText($entry, 'opens', 5);
			$closes = $this->optionalText($entry, 'closes', 5);
			if ([] === $days || 1 !== preg_match('/^\d{2}:\d{2}$/', $opens) || 1 !== preg_match('/^\d{2}:\d{2}$/', $closes)) {
				continue;
			}
			$out[] = ['days' => $days, 'opens' => $opens, 'closes' => $closes];
		}

		return $out;
	}

	/**
	 * @return list<array{key:string,label:string,value:string,format:string}>
	 */
	private function validateCustomFields(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}
		$out = [];
		$seen = [];
		foreach (array_slice($raw, 0, 50) as $item) {
			if (!is_array($item)) {
				continue;
			}
			$key = strtolower(trim((string) ($item['key'] ?? '')));
			if ('' === $key) {
				continue;
			}
			if (1 !== preg_match('/^[a-z][a-z0-9_]{0,63}$/', $key)) {
				throw new \InvalidArgumentException(sprintf('Custom field key "%s" must match ^[a-z][a-z0-9_]{0,63}$.', $key));
			}
			if (isset($seen[$key])) {
				continue;
			}
			$seen[$key] = true;
			$label = $this->optionalText($item, 'label', 100);
			$format = in_array($item['format'] ?? 'plain', ['plain', 'tel', 'mailto', 'url'], true) ? (string) $item['format'] : 'plain';
			$value = $this->optionalText($item, 'value', 2000);
			if ('url' === $format && '' !== $value) {
				if (!UriHelper::isSafeInternalPath($value) && null === UriHelper::parseAbsoluteAuthorityUrl($value, ['http', 'https'], allowCredentials: false, maxLength: 2048)) {
					throw new \InvalidArgumentException(sprintf('Custom field "%s" must be a valid http(s) URL or root-relative path.', $key));
				}
			}
			$out[] = [
				'key' => $key,
				'label' => '' !== $label ? $label : $key,
				'value' => $value,
				'format' => $format,
			];
		}

		return $out;
	}
}
