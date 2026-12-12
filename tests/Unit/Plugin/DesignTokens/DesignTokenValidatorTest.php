<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\DesignTokens;

use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Service\DesignTokenValidator;
use PHPUnit\Framework\TestCase;

final class DesignTokenValidatorTest extends TestCase
{
	public function testNormalizesValidPayload(): void
	{
		$validator = new DesignTokenValidator();
		$result = $validator->validatePayload([
			'name' => 'Acme Brand',
			'priority' => 50,
			'enforceWcagAa' => true,
			'tokens' => [
				'palettes' => [
					'primary' => ['600' => '#AbC'],
				],
				'semantic' => [
					'light' => ['accent' => '{palette.primary.600}', 'bg' => '#FFF'],
					'dark' => ['bg' => '#112233'],
				],
				'typography' => [
					'font_sans' => 'system-sans',
					'base_size_rem' => 1.0,
					'scale_ratio' => 1.25,
				],
				'spacing' => ['space_2' => '1rem'],
				'radii' => ['radius_md' => '0.5rem'],
			],
		], DesignTokenSet::SCOPE_SITE);

		self::assertSame('#aabbcc', $result['tokens']['palettes']['primary']['600']);
		self::assertSame('{palette.primary.600}', $result['tokens']['semantic']['light']['accent']);
		self::assertSame('#ffffff', $result['tokens']['semantic']['light']['bg']);
		self::assertTrue($result['enforceWcagAa']);
	}

	public function testRejectsCssInjectionAndStyleBreakout(): void
	{
		$validator = new DesignTokenValidator();

		$this->expectException(\InvalidArgumentException::class);
		$validator->validateTokens([
			'semantic' => [
				'light' => [
					'bg' => '#ffffff; } </style><script>alert(1)</script>',
				],
			],
		]);
	}

	public function testRejectsInvalidFontFaceDescriptors(): void
	{
		$validator = new DesignTokenValidator();

		$this->expectException(\InvalidArgumentException::class);
		$validator->validatePayload([
			'fontFaces' => [[
				'family' => 'Bad;Font',
				'assetId' => 1,
				'publicToken' => str_repeat('a', 64),
				'weight' => '400',
				'style' => 'normal',
				'display' => 'swap',
			]],
		], DesignTokenSet::SCOPE_SITE);
	}
}
