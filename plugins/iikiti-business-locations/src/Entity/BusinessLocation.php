<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;

/**
 * Site-scoped Local Business Location entity linked to a parent {@see Business}.
 */
#[ORM\Entity(repositoryClass: BusinessLocationRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('business_location')]
class BusinessLocation extends DbObject
{
	public const bool SITE_SPECIFIC = true;

	public function getBusinessId(): ?int
	{
		$val = $this->getProperties()->get('business_id')?->getValue();

		return is_numeric($val) ? (int) $val : null;
	}

	public function setBusinessId(?int $businessId): void
	{
		$this->setProperty('business_id', $businessId);
	}

	public function getSlug(): string
	{
		return $this->strProp('slug');
	}

	public function setSlug(string $slug): void
	{
		$this->setProperty('slug', $slug);
	}

	public function getLocationName(): string
	{
		return $this->strProp('location_name');
	}

	public function setLocationName(string $name): void
	{
		$this->setProperty('location_name', $name);
		$this->setProperty('title', $name);
	}

	public function getBranchCode(): string
	{
		return $this->strProp('branch_code');
	}

	public function setBranchCode(string $branchCode): void
	{
		$this->setProperty('branch_code', $branchCode);
	}

	public function getSchemaType(): string
	{
		$val = $this->strProp('schema_type');

		return '' !== $val ? $val : 'LocalBusiness';
	}

	public function setSchemaType(string $schemaType): void
	{
		$this->setProperty('schema_type', $schemaType);
	}

	public function isPrimary(): bool
	{
		return true === $this->getProperties()->get('is_primary')?->getValue();
	}

	public function setIsPrimary(bool $isPrimary): void
	{
		$this->setProperty('is_primary', $isPrimary);
	}

	/** @return array<string, string> */
	public function getAddress(): array
	{
		$raw = $this->getProperties()->get('address')?->getValue();

		return is_array($raw) ? $raw : [];
	}

	/** @param array<string, string> $address */
	public function setAddress(array $address): void
	{
		$this->setProperty('address', $address);
	}

	/** @return array{latitude?:float,longitude?:float} */
	public function getGeo(): array
	{
		$raw = $this->getProperties()->get('geo')?->getValue();

		return is_array($raw) ? $raw : [];
	}

	/** @param array{latitude?:float,longitude?:float} $geo */
	public function setGeo(array $geo): void
	{
		$this->setProperty('geo', $geo);
	}

	public function getPrimaryPhone(): string
	{
		return $this->strProp('primary_phone');
	}

	public function setPrimaryPhone(string $phone): void
	{
		$this->setProperty('primary_phone', $phone);
	}

	public function getPrimaryEmail(): string
	{
		return $this->strProp('primary_email');
	}

	public function setPrimaryEmail(string $email): void
	{
		$this->setProperty('primary_email', $email);
	}

	/** @return list<array{label:string,e164:string,display:string,type:string}> */
	public function getPhones(): array
	{
		$raw = $this->getProperties()->get('phones')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/** @param list<array{label:string,e164:string,display:string,type:string}> $phones */
	public function setPhones(array $phones): void
	{
		$this->setProperty('phones', $phones);
	}

	/** @return list<array{label:string,email:string,department:string}> */
	public function getEmails(): array
	{
		$raw = $this->getProperties()->get('emails')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/** @param list<array{label:string,email:string,department:string}> $emails */
	public function setEmails(array $emails): void
	{
		$this->setProperty('emails', $emails);
	}

	public function getWebsiteUrl(): string
	{
		return $this->strProp('website_url');
	}

	public function setWebsiteUrl(string $url): void
	{
		$this->setProperty('website_url', $url);
	}

	/** @return list<array{days:list<string>,opens:string,closes:string}> */
	public function getOpeningHours(): array
	{
		$raw = $this->getProperties()->get('opening_hours')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/** @param list<array{days:list<string>,opens:string,closes:string}> $hours */
	public function setOpeningHours(array $hours): void
	{
		$this->setProperty('opening_hours', $hours);
	}

	public function getServiceArea(): string
	{
		return $this->strProp('service_area');
	}

	public function setServiceArea(string $serviceArea): void
	{
		$this->setProperty('service_area', $serviceArea);
	}

	public function getPaymentAccepted(): string
	{
		return $this->strProp('payment_accepted');
	}

	public function setPaymentAccepted(string $paymentAccepted): void
	{
		$this->setProperty('payment_accepted', $paymentAccepted);
	}

	public function getCurrenciesAccepted(): string
	{
		return $this->strProp('currencies_accepted');
	}

	public function setCurrenciesAccepted(string $currenciesAccepted): void
	{
		$this->setProperty('currencies_accepted', $currenciesAccepted);
	}

	public function getPriceRange(): string
	{
		return $this->strProp('price_range');
	}

	public function setPriceRange(string $priceRange): void
	{
		$this->setProperty('price_range', $priceRange);
	}

	public function getImageAssetId(): ?int
	{
		$val = $this->getProperties()->get('image_asset_id')?->getValue();

		return is_numeric($val) ? (int) $val : null;
	}

	public function setImageAssetId(?int $assetId): void
	{
		$this->setProperty('image_asset_id', $assetId);
	}

	/** @return list<string> */
	public function getSameAs(): array
	{
		$raw = $this->getProperties()->get('same_as')?->getValue();

		return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
	}

	/** @param list<string> $sameAs */
	public function setSameAs(array $sameAs): void
	{
		$this->setProperty('same_as', $sameAs);
	}

	/** @return list<array{key:string,label:string,value:string,format:string}> */
	public function getCustomFields(): array
	{
		$raw = $this->getProperties()->get('custom_fields')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/** @param list<array{key:string,label:string,value:string,format:string}> $fields */
	public function setCustomFields(array $fields): void
	{
		$this->setProperty('custom_fields', $fields);
	}

	public function getTimezone(): ?string
	{
		$val = $this->getProperties()->get('timezone')?->getValue();

		return is_string($val) && '' !== trim($val) ? trim($val) : null;
	}

	public function setTimezone(?string $timezone): void
	{
		$trimmed = null !== $timezone ? trim($timezone) : null;
		$this->setProperty('timezone', (null === $trimmed || '' === $trimmed) ? null : $trimmed);
	}

	/** @return list<array<string, mixed>> */
	public function getSpecialHours(): array
	{
		$raw = $this->getProperties()->get('special_hours')?->getValue();

		return is_array($raw) ? array_values($raw) : [];
	}

	/** @param list<array<string, mixed>> $specialHours */
	public function setSpecialHours(array $specialHours): void
	{
		$this->setProperty('special_hours', array_values($specialHours));
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'businessId' => $this->getBusinessId(),
			'slug' => $this->getSlug(),
			'locationName' => $this->getLocationName(),
			'branchCode' => $this->getBranchCode(),
			'schemaType' => $this->getSchemaType(),
			'isPrimary' => $this->isPrimary(),
			'address' => $this->getAddress(),
			'geo' => $this->getGeo(),
			'primaryPhone' => $this->getPrimaryPhone(),
			'primaryEmail' => $this->getPrimaryEmail(),
			'phones' => $this->getPhones(),
			'emails' => $this->getEmails(),
			'websiteUrl' => $this->getWebsiteUrl(),
			'openingHours' => $this->getOpeningHours(),
			'serviceArea' => $this->getServiceArea(),
			'paymentAccepted' => $this->getPaymentAccepted(),
			'currenciesAccepted' => $this->getCurrenciesAccepted(),
			'priceRange' => $this->getPriceRange(),
			'imageAssetId' => $this->getImageAssetId(),
			'sameAs' => $this->getSameAs(),
			'customFields' => $this->getCustomFields(),
			'timezone' => $this->getTimezone(),
			'specialHours' => $this->getSpecialHours(),
		];
	}

	private function strProp(string $name): string
	{
		$val = $this->getProperties()->get($name)?->getValue();

		return is_string($val) ? $val : '';
	}
}
