<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\BusinessLocations;

use iikiti\Extension\BusinessLocations\Service\BusinessLocationValidator;
use PHPUnit\Framework\TestCase;

final class BusinessLocationValidatorTest extends TestCase
{
	public function testValidatesBusinessPayload(): void
	{
		$validator = new BusinessLocationValidator();
		$out = $validator->validateBusiness([
			'companyName' => 'Acme Widgets',
			'legalName' => 'Acme Widgets LLC',
			'abbreviation' => 'ACME',
			'primaryPhone' => '+1-555-123-4567',
			'primaryEmail' => 'info@acme.example',
			'websiteUrl' => 'https://acme.example',
			'address' => [
				'streetAddress' => '123 Main St',
				'addressLocality' => 'Springfield',
				'addressRegion' => 'IL',
				'postalCode' => '62701',
				'addressCountry' => 'us',
			],
			'customFields' => [
				['key' => 'support_hours', 'label' => 'Support Hours', 'value' => '24/7', 'format' => 'plain'],
			],
		]);

		self::assertSame('acme-widgets', $out['slug']);
		self::assertSame('Acme Widgets LLC', $out['legalName']);
		self::assertSame('ACME', $out['abbreviation']);
		self::assertSame('US', $out['address']['addressCountry']);
		self::assertCount(1, $out['customFields']);
	}

	public function testRejectsInvalidPhoneAndUrl(): void
	{
		$validator = new BusinessLocationValidator();
		$this->expectException(\InvalidArgumentException::class);
		$validator->validateBusiness([
			'companyName' => 'Acme',
			'websiteUrl' => 'javascript:alert(1)',
		]);
	}
}
