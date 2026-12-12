<?php

declare(strict_types=1);

namespace iikiti\Extension\BusinessLocations\Entity;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\BusinessLocations\Repository\BusinessRepository;

/**
 * Site-scoped Business entity storing company identity, legal name,
 * abbreviation, contact details, address, identifiers, and custom formatted
 * fields for site-wide reuse and Schema.org Organization/LocalBusiness output.
 */
#[ORM\Entity(repositoryClass: BusinessRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('business')]
class Business extends DbObject
{
	public const bool SITE_SPECIFIC = true;

	public function getSlug(): string
	{
		return $this->strProp('slug');
	}

	public function setSlug(string $slug): void
	{
		$this->setProperty('slug', $slug);
	}

	public function getCompanyName(): string
	{
		return $this->strProp('company_name');
	}

	public function setCompanyName(string $name): void
	{
		$this->setProperty('company_name', $name);
		$this->setProperty('title', $name);
	}

	public function getLegalName(): string
	{
		return $this->strProp('legal_name');
	}

	public function setLegalName(string $legalName): void
	{
		$this->setProperty('legal_name', $legalName);
	}

	public function getAbbreviation(): string
	{
		return $this->strProp('abbreviation');
	}

	public function setAbbreviation(string $abbreviation): void
	{
		$this->setProperty('abbreviation', $abbreviation);
	}

	public function getDbaName(): string
	{
		return $this->strProp('dba_name');
	}

	public function setDbaName(string $dbaName): void
	{
		$this->setProperty('dba_name', $dbaName);
	}

	public function getDescription(): string
	{
		return $this->strProp('description');
	}

	public function setDescription(string $description): void
	{
		$this->setProperty('description', $description);
	}

	public function getSchemaType(): string
	{
		$val = $this->strProp('schema_type');

		return '' !== $val ? $val : 'Organization';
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

	public function getLogoAssetId(): ?int
	{
		$val = $this->getProperties()->get('logo_asset_id')?->getValue();

		return is_numeric($val) ? (int) $val : null;
	}

	public function setLogoAssetId(?int $assetId): void
	{
		$this->setProperty('logo_asset_id', $assetId);
	}

	public function getWebsiteUrl(): string
	{
		return $this->strProp('website_url');
	}

	public function setWebsiteUrl(string $url): void
	{
		$this->setProperty('website_url', $url);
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

	/** @return list<string> */
	public function getSocialProfiles(): array
	{
		$raw = $this->getProperties()->get('social_profiles')?->getValue();

		return is_array($raw) ? array_values(array_filter($raw, 'is_string')) : [];
	}

	/** @param list<string> $profiles */
	public function setSocialProfiles(array $profiles): void
	{
		$this->setProperty('social_profiles', $profiles);
	}

	/** @return array<string, string> */
	public function getIdentifiers(): array
	{
		$raw = $this->getProperties()->get('identifiers')?->getValue();

		return is_array($raw) ? $raw : [];
	}

	/** @param array<string, string> $identifiers */
	public function setIdentifiers(array $identifiers): void
	{
		$this->setProperty('identifiers', $identifiers);
	}

	public function getFoundingDate(): string
	{
		return $this->strProp('founding_date');
	}

	public function setFoundingDate(string $date): void
	{
		$this->setProperty('founding_date', $date);
	}

	public function getPriceRange(): string
	{
		return $this->strProp('price_range');
	}

	public function setPriceRange(string $priceRange): void
	{
		$this->setProperty('price_range', $priceRange);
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

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'slug' => $this->getSlug(),
			'companyName' => $this->getCompanyName(),
			'legalName' => $this->getLegalName(),
			'abbreviation' => $this->getAbbreviation(),
			'dbaName' => $this->getDbaName(),
			'description' => $this->getDescription(),
			'schemaType' => $this->getSchemaType(),
			'isPrimary' => $this->isPrimary(),
			'logoAssetId' => $this->getLogoAssetId(),
			'websiteUrl' => $this->getWebsiteUrl(),
			'primaryPhone' => $this->getPrimaryPhone(),
			'primaryEmail' => $this->getPrimaryEmail(),
			'phones' => $this->getPhones(),
			'emails' => $this->getEmails(),
			'address' => $this->getAddress(),
			'socialProfiles' => $this->getSocialProfiles(),
			'identifiers' => $this->getIdentifiers(),
			'foundingDate' => $this->getFoundingDate(),
			'priceRange' => $this->getPriceRange(),
			'customFields' => $this->getCustomFields(),
		];
	}

	private function strProp(string $name): string
	{
		$val = $this->getProperties()->get($name)?->getValue();

		return is_string($val) ? $val : '';
	}
}
