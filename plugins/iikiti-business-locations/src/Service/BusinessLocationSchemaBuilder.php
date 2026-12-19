<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Service;

use iikiti\Extension\BusinessLocations\Entity\Business;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;

/**
 * Builds Schema.org `Organization` and `LocalBusiness` JSON-LD nodes from
 * persisted {@see Business} and {@see BusinessLocation} entities.
 */
final class BusinessLocationSchemaBuilder
{
	/**
	 * @return array<string, mixed>
	 */
	public function buildBusinessNode(Business $business, string $id = '', ?string $logoUrl = null): array
	{
		$node = [
			'@type' => $business->getSchemaType(),
			'name' => $business->getCompanyName(),
		];
		if ('' !== $id) {
			$node['@id'] = $id;
		}
		if ('' !== $business->getLegalName()) {
			$node['legalName'] = $business->getLegalName();
		}
		$altNames = array_values(array_filter([$business->getAbbreviation(), $business->getDbaName()], static fn (string $v): bool => '' !== $v));
		if (1 === count($altNames)) {
			$node['alternateName'] = $altNames[0];
		} elseif ([] !== $altNames) {
			$node['alternateName'] = $altNames;
		}
		if ('' !== $business->getDescription()) {
			$node['description'] = $business->getDescription();
		}
		if ('' !== $business->getWebsiteUrl()) {
			$node['url'] = $business->getWebsiteUrl();
		}
		if (null !== $logoUrl && '' !== $logoUrl) {
			$node['logo'] = ['@type' => 'ImageObject', 'url' => $logoUrl];
		}
		if ('' !== $business->getPrimaryPhone()) {
			$node['telephone'] = $business->getPrimaryPhone();
		}
		if ('' !== $business->getPrimaryEmail()) {
			$node['email'] = $business->getPrimaryEmail();
		}
		if ('' !== $business->getFoundingDate()) {
			$node['foundingDate'] = $business->getFoundingDate();
		}
		if ('' !== $business->getPriceRange()) {
			$node['priceRange'] = $business->getPriceRange();
		}
		$address = $this->buildPostalAddress($business->getAddress());
		if ([] !== $address) {
			$node['address'] = $address;
		}
		$sameAs = $business->getSocialProfiles();
		if ([] !== $sameAs) {
			$node['sameAs'] = $sameAs;
		}
		foreach (['taxId' => 'taxID', 'vatId' => 'vatID', 'duns' => 'duns', 'naics' => 'naics', 'isicV4' => 'isicV4', 'leiCode' => 'leiCode'] as $src => $dest) {
			$val = $business->getIdentifiers()[$src] ?? '';
			if ('' !== $val) {
				$node[$dest] = $val;
			}
		}

		return $node;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function buildLocationNode(BusinessLocation $location, string $id = '', ?string $parentOrgId = null): array
	{
		$node = [
			'@type' => $location->getSchemaType(),
			'name' => $location->getLocationName(),
		];
		if ('' !== $id) {
			$node['@id'] = $id;
		}
		if (null !== $parentOrgId && '' !== $parentOrgId) {
			$node['parentOrganization'] = ['@id' => $parentOrgId];
		}
		if ('' !== $location->getBranchCode()) {
			$node['branchCode'] = $location->getBranchCode();
		}
		if ('' !== $location->getWebsiteUrl()) {
			$node['url'] = $location->getWebsiteUrl();
		}
		if ('' !== $location->getPrimaryPhone()) {
			$node['telephone'] = $location->getPrimaryPhone();
		}
		if ('' !== $location->getPrimaryEmail()) {
			$node['email'] = $location->getPrimaryEmail();
		}
		$address = $this->buildPostalAddress($location->getAddress());
		if ([] !== $address) {
			$node['address'] = $address;
		}
		$geo = $location->getGeo();
		if (isset($geo['latitude'], $geo['longitude'])) {
			$node['geo'] = [
				'@type' => 'GeoCoordinates',
				'latitude' => $geo['latitude'],
				'longitude' => $geo['longitude'],
			];
		}
		$hours = $location->getOpeningHours();
		if ([] !== $hours) {
			$specs = [];
			foreach ($hours as $row) {
				$specs[] = [
					'@type' => 'OpeningHoursSpecification',
					'dayOfWeek' => $row['days'],
					'opens' => $row['opens'],
					'closes' => $row['closes'],
				];
			}
			$node['openingHoursSpecification'] = $specs;
		}
		$specialHours = $location->getSpecialHours();
		if ([] !== $specialHours) {
			$specialSpecs = [];
			foreach ($specialHours as $row) {
				$spec = [
					'@type' => 'OpeningHoursSpecification',
					'validFrom' => $row['validFrom'] ?? '',
					'validThrough' => $row['validThrough'] ?? ($row['validFrom'] ?? ''),
				];
				if (($row['closed'] ?? false) === true) {
					$spec['opens'] = '00:00';
					$spec['closes'] = '00:00';
				} elseif (isset($row['opens'], $row['closes'])) {
					$spec['opens'] = $row['opens'];
					$spec['closes'] = $row['closes'];
				}
				$specialSpecs[] = $spec;
			}
			$node['specialOpeningHoursSpecification'] = $specialSpecs;
		}
		if ('' !== $location->getPriceRange()) {
			$node['priceRange'] = $location->getPriceRange();
		}
		if ('' !== $location->getPaymentAccepted()) {
			$node['paymentAccepted'] = $location->getPaymentAccepted();
		}
		if ('' !== $location->getCurrenciesAccepted()) {
			$node['currenciesAccepted'] = $location->getCurrenciesAccepted();
		}
		if ('' !== $location->getServiceArea()) {
			$node['areaServed'] = $location->getServiceArea();
		}
		$sameAs = $location->getSameAs();
		if ([] !== $sameAs) {
			$node['sameAs'] = $sameAs;
		}

		return $node;
	}

	/**
	 * @param array<string, string> $address
	 *
	 * @return array<string, string>
	 */
	private function buildPostalAddress(array $address): array
	{
		$street = trim(implode(', ', array_filter([
			$address['streetAddress'] ?? '',
			$address['streetAddress2'] ?? '',
		], static fn (string $v): bool => '' !== $v)));

		$out = array_filter([
			'streetAddress' => $street,
			'addressLocality' => $address['addressLocality'] ?? '',
			'addressRegion' => $address['addressRegion'] ?? '',
			'postalCode' => $address['postalCode'] ?? '',
			'addressCountry' => $address['addressCountry'] ?? '',
		], static fn (string $v): bool => '' !== $v);

		if ([] === $out) {
			return [];
		}

		return ['@type' => 'PostalAddress', ...$out];
	}
}
