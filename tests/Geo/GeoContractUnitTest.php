<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Geo;

use iikiti\CMS\Geo\EuCountryList;
use iikiti\CMS\Geo\GeoLocation;
use iikiti\CMS\Geo\NullGeoResolver;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class GeoContractUnitTest extends TestCase
{
	public function testGeoLocationHelpersAndPrivacySafeArray(): void
	{
		$empty = GeoLocation::empty();
		self::assertTrue($empty->isEmpty());
		self::assertNull($empty->getRegionKey());
		self::assertSame([
			'country' => null,
			'region' => null,
			'continent' => null,
			'isEu' => false,
			'source' => 'none',
		], $empty->toPublicArray());

		$geo = new GeoLocation(country: 'ca', region: 'on', continent: 'NA', isEu: false, source: 'header');
		self::assertFalse($geo->isEmpty());
		self::assertSame('CA-ON', $geo->getRegionKey());
		self::assertSame([
			'country' => 'ca',
			'region' => 'on',
			'continent' => 'NA',
			'isEu' => false,
			'source' => 'header',
		], $geo->toPublicArray());
	}

	public function testEuCountryListAndContinentLookup(): void
	{
		self::assertTrue(EuCountryList::isEu('DE'));
		self::assertTrue(EuCountryList::isEu('fr'));
		self::assertFalse(EuCountryList::isEu('GB'));
		self::assertFalse(EuCountryList::isEu('US'));
		self::assertFalse(EuCountryList::isEu(null));

		self::assertSame('NA', EuCountryList::countryToContinent('US'));
		self::assertSame('NA', EuCountryList::countryToContinent('ca'));
		self::assertSame('EU', EuCountryList::countryToContinent('GB'));
		self::assertSame('EU', EuCountryList::countryToContinent('DE'));
		self::assertSame('AS', EuCountryList::countryToContinent('JP'));
		self::assertSame('OC', EuCountryList::countryToContinent('AU'));
		self::assertNull(EuCountryList::countryToContinent(''));
	}

	public function testNullGeoResolverAlwaysReturnsEmpty(): void
	{
		$resolver = new NullGeoResolver();
		self::assertTrue($resolver->resolve(Request::create('/'))->isEmpty());
		self::assertTrue($resolver->resolveIp('8.8.8.8')->isEmpty());
	}
}
