<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;

final class LocalBusinessStructuredDataProvider extends AbstractBuiltInStructuredDataProvider
{
	public function typeKey(): string
	{
		return 'local_business';
	}

	public function label(): string
	{
		return 'Local Business';
	}

	public function description(): string
	{
		return 'LocalBusiness, Restaurant, Store, or service location with address, geo, and hours.';
	}

	public function schemaTypes(): array
	{
		return ['LocalBusiness', 'Restaurant', 'Store', 'MedicalBusiness', 'LegalService', 'ProfessionalService'];
	}

	public function build(StructuredDataContext $context): array
	{
		$data = $context->schemaData();
		$businessType = $this->str($data, 'businessType', 'LocalBusiness');
		if (!in_array($businessType, $this->schemaTypes(), true)) {
			$businessType = 'LocalBusiness';
		}

		$name = $this->str($data, 'name', $context->siteName);
		if ('' === $name) {
			return [];
		}

		$node = [
			'@type' => $businessType,
			'@id' => $context->canonicalUrl.'#localbusiness',
			'name' => $name,
			'url' => $context->canonicalUrl,
		];

		$description = $this->str($data, 'description', $context->description);
		if ('' !== $description) {
			$node['description'] = $description;
		}
		if ('' !== $context->openGraphImage()) {
			$node['image'] = $context->openGraphImage();
		}
		$telephone = $this->str($data, 'telephone');
		if ('' !== $telephone) {
			$node['telephone'] = $telephone;
		}
		$priceRange = $this->str($data, 'priceRange');
		if ('' !== $priceRange) {
			$node['priceRange'] = $priceRange;
		}

		$address = [];
		foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $addrField) {
			$val = $this->str($data, $addrField);
			if ('' !== $val) {
				$address[$addrField] = $val;
			}
		}
		if ([] !== $address) {
			$node['address'] = ['@type' => 'PostalAddress'] + $address;
		}

		$lat = $this->str($data, 'latitude');
		$lng = $this->str($data, 'longitude');
		if ('' !== $lat && '' !== $lng) {
			$node['geo'] = [
				'@type' => 'GeoCoordinates',
				'latitude' => $lat,
				'longitude' => $lng,
			];
		}

		$hours = [];
		$rawHours = is_array($data['openingHours'] ?? null) ? $data['openingHours'] : [];
		foreach ($rawHours as $row) {
			if (!is_array($row)) {
				continue;
			}
			$day = $this->str($row, 'dayOfWeek');
			$opens = $this->str($row, 'opens');
			$closes = $this->str($row, 'closes');
			if ('' !== $day && '' !== $opens && '' !== $closes) {
				$hours[] = [
					'@type' => 'OpeningHoursSpecification',
					'dayOfWeek' => $day,
					'opens' => $opens,
					'closes' => $closes,
				];
			}
		}
		if ([] !== $hours) {
			$node['openingHoursSpecification'] = $hours;
		}

		$sameAs = $this->strList($data, 'sameAs');
		if ([] !== $sameAs) {
			$node['sameAs'] = array_map(fn (string $u): string => $this->resolveUrl($u, $context), $sameAs);
		}

		return [$node];
	}
}
