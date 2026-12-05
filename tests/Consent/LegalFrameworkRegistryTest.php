<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\Extension\ConsentManagement\Service\GeoLocation;
use iikiti\Extension\ConsentManagement\Service\LegalFrameworkRegistry;
use PHPUnit\Framework\TestCase;

final class LegalFrameworkRegistryTest extends TestCase
{
	public function testResolvesCountryAndStateFrameworks(): void
	{
		$registry = new LegalFrameworkRegistry();

		$fr = $registry->resolve(new GeoLocation('FR', null, 'header'));
		self::assertSame('gdpr', $fr->id);
		self::assertSame(180, $fr->defaultRetentionDays);
		self::assertTrue($fr->requireEqualProminence);

		$qc = $registry->resolve(new GeoLocation('CA', 'QC', 'header'));
		self::assertSame('ca_qc', $qc->id);
		self::assertSame('opt_in', $qc->consentModel);

		$ca = $registry->resolve(new GeoLocation('US', 'CA', 'header'));
		self::assertSame('us_ca', $ca->id);
		self::assertTrue($ca->gpcMandatory);
		self::assertSame(8, $ca->gppSectionId);

		$tx = $registry->resolve(new GeoLocation('US', 'TX', 'header'));
		self::assertSame('us_nat', $tx->id);
		self::assertSame(7, $tx->gppSectionId);
	}
}
