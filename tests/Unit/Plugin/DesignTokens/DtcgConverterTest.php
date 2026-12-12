<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Plugin\DesignTokens;

use iikiti\Extension\DesignTokens\Service\DtcgConverter;
use PHPUnit\Framework\TestCase;

final class DtcgConverterTest extends TestCase
{
	public function testRoundTripExportAndImport(): void
	{
		$converter = new DtcgConverter();
		$tokens = [
			'palettes' => ['primary' => ['600' => '#165b4a']],
			'semantic' => [
				'light' => ['accent' => '{palette.primary.600}'],
				'dark' => ['accent' => '#91dfb9'],
			],
			'spacing' => ['space_2' => '1rem'],
			'radii' => ['radius_md' => '0.5rem'],
		];

		$exported = $converter->export($tokens);
		self::assertSame('color', $exported['palette']['primary']['600']['$type']);
		self::assertSame('#165b4a', $exported['palette']['primary']['600']['$value']);

		$imported = $converter->import($exported);
		self::assertSame($tokens, $imported);
	}

	public function testRejectsEmptyDtcgPayload(): void
	{
		$converter = new DtcgConverter();
		$this->expectException(\InvalidArgumentException::class);
		$converter->import([]);
	}
}
