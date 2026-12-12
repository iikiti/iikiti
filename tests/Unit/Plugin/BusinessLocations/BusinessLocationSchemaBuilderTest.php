<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\BusinessLocations;

use iikiti\Extension\BusinessLocations\DynamicVariable\BusinessLocationDynamicVariableProvider;
use iikiti\Extension\BusinessLocations\Entity\Business;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Service\BusinessLocationSchemaBuilder;
use PHPUnit\Framework\TestCase;

final class BusinessLocationSchemaBuilderTest extends TestCase
{
	public function testBuildsOrganizationAndLocalBusinessJsonLdAndFormats(): void
	{
		$biz = new Business();
		$biz->setSlug('acme');
		$biz->setCompanyName('Acme Corp');
		$biz->setLegalName('Acme Corporation Inc.');
		$biz->setAbbreviation('ACME');
		$biz->setPrimaryPhone('+1-555-123-4567');
		$biz->setPrimaryEmail('hello@acme.example');
		$biz->setAddress([
			'streetAddress' => '100 Main St',
			'addressLocality' => 'Austin',
			'addressRegion' => 'TX',
			'postalCode' => '78701',
			'addressCountry' => 'US',
		]);

		$builder = new BusinessLocationSchemaBuilder();
		$orgNode = $builder->buildBusinessNode($biz, 'https://acme.example/#organization');
		self::assertSame('Organization', $orgNode['@type']);
		self::assertSame('Acme Corporation Inc.', $orgNode['legalName']);
		self::assertSame('ACME', $orgNode['alternateName']);
		self::assertSame('PostalAddress', $orgNode['address']['@type']);

		$loc = new BusinessLocation();
		$loc->setSlug('hq');
		$loc->setLocationName('Acme HQ');
		$loc->setSchemaType('LocalBusiness');
		$loc->setGeo(['latitude' => 30.2672, 'longitude' => -97.7431]);
		$loc->setOpeningHours([['days' => ['Monday', 'Tuesday'], 'opens' => '09:00', 'closes' => '17:00']]);

		$locNode = $builder->buildLocationNode($loc, 'https://acme.example/#hq', 'https://acme.example/#organization');
		self::assertSame('LocalBusiness', $locNode['@type']);
		self::assertSame(30.2672, $locNode['geo']['latitude']);
		self::assertSame('OpeningHoursSpecification', $locNode['openingHoursSpecification'][0]['@type']);

		[$telHtml, $isHtml] = BusinessLocationDynamicVariableProvider::formatPhone('+1-555-123-4567', 'tel');
		self::assertTrue($isHtml);
		self::assertSame('<a href="tel:+15551234567">+1-555-123-4567</a>', $telHtml);
	}
}
