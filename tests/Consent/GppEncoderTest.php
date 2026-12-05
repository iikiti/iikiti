<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Consent;

use iikiti\Extension\ConsentManagement\Service\GeoLocation;
use iikiti\Extension\ConsentManagement\Service\LegalFrameworkRegistry;
use iikiti\Extension\ConsentManagement\Standards\Gpp\GppEncoderService;
use iikiti\Extension\ConsentManagement\Standards\Gpp\GppHeaderCodec;
use iikiti\Extension\ConsentManagement\Standards\Gpp\TcfEuV2Codec;
use iikiti\Extension\ConsentManagement\Standards\Gpp\UsNationalCodec;
use iikiti\Extension\ConsentManagement\Standards\Gpp\UspStringCodec;
use iikiti\Extension\ConsentManagement\Standards\Gpp\UsStateCodec;
use PHPUnit\Framework\TestCase;

final class GppEncoderTest extends TestCase
{
	public function testSharedGoldenVectorsRoundTrip(): void
	{
		$path = dirname(__DIR__).'/Fixtures/iab-gpp-vectors.json';
		$vectors = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

		foreach ($vectors['headers'] as $case) {
			$encoded = GppHeaderCodec::encode($case['sectionIds']);
			self::assertSame($case['expected'], $encoded);
			$decoded = GppHeaderCodec::decode($encoded);
			self::assertSame(GppHeaderCodec::TYPE, $decoded['type']);
			self::assertSame(GppHeaderCodec::VERSION, $decoded['version']);
			self::assertSame($case['sectionIds'], $decoded['sectionIds']);
		}

		foreach ($vectors['usNational'] as $case) {
			$encoded = UsNationalCodec::encode($case);
			self::assertSame($case['expected'], $encoded);
			$decoded = UsNationalCodec::decode($encoded);
			self::assertSame(1, $decoded['version']);
			self::assertSame($case['saleOptOut'], $decoded['saleOptOut']);
			self::assertSame($case['sharingOptOut'], $decoded['sharingOptOut']);
			self::assertSame($case['targetedAdvertisingOptOut'], $decoded['targetedAdvertisingOptOut']);
			self::assertSame($case['gpc'], $decoded['gpc']);
		}

		foreach ($vectors['usStates'] as $case) {
			$encoded = UsStateCodec::encode($case['sectionId'], $case);
			self::assertSame($case['expected'], $encoded);
			$decoded = UsStateCodec::decode($case['sectionId'], $encoded);
			self::assertSame(1, $decoded['version']);
			self::assertSame($case['saleOptOut'], $decoded['saleOptOut']);
			if (in_array($case['sectionId'], [8, 10, 12], true)) {
				self::assertSame($case['gpc'], $decoded['gpc']);
			}
		}

		foreach ($vectors['usp'] as $case) {
			self::assertSame($case['expected'], UspStringCodec::encode($case['applicable'], $case['optedOut']));
		}
	}

	public function testTcfEuV2GatedBehindValidCmpId(): void
	{
		self::assertNull(TcfEuV2Codec::encode(['cmpId' => 0]));

		$tc = TcfEuV2Codec::encode([
			'cmpId' => 42,
			'cmpVersion' => 2,
			'consentLanguage' => 'EN',
			'vendorListVersion' => 15,
			'purposeConsents' => [1, 7, 8],
			'vendorConsents' => [1, 10, 755],
		]);
		self::assertNotNull($tc);
		$decoded = TcfEuV2Codec::decode($tc);
		self::assertSame(42, $decoded['cmpId']);
		self::assertSame(4, $decoded['tcfPolicyVersion']);
		self::assertSame([1, 7, 8], $decoded['purposeConsents']);
		self::assertSame([1, 10, 755], $decoded['vendorConsents']);
	}

	public function testGppEncoderEnforcesMandatoryGpcInCalifornia(): void
	{
		$registry = new LegalFrameworkRegistry();
		$rule = $registry->resolve(new GeoLocation('US', 'CA', 'header'));
		$encoder = new GppEncoderService();

		$result = $encoder->encode(
			$rule,
			['necessary' => true, 'marketing' => true],
			[],
			['gpc' => true],
		);

		self::assertSame('1YYN', $result['uspString']);
		self::assertNotNull($result['gppString']);
		$parts = explode('~', $result['gppString']);
		self::assertCount(2, $parts);
		$state = UsStateCodec::decode(8, $parts[1]);
		self::assertSame(1, $state['saleOptOut']);
		self::assertTrue($state['gpc']);
	}
}
