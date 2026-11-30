<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Web\Icon;

use iikiti\Extension\IconsLucide\Icon\LucideIconSet;
use PHPUnit\Framework\TestCase;

final class LucideIconSetTest extends TestCase
{
	public function testExposesNameAndKnownIcons(): void
	{
		$set = new LucideIconSet();

		self::assertSame('lucide', $set->name());
		self::assertContains('box', $set->names());
		self::assertTrue($set->has('box'));
		self::assertFalse($set->has('does-not-exist'));
	}

	public function testUnknownNameReturnsNullSvg(): void
	{
		self::assertNull((new LucideIconSet())->svg('does-not-exist'));
	}

	public function testRendersSvgWithViewBoxSizeAndColour(): void
	{
		$svg = (new LucideIconSet())->svg('box', 32, '#ff0000');

		self::assertNotNull($svg);
		self::assertStringStartsWith('<svg ', $svg);
		self::assertStringContainsString('width="32px"', $svg);
		self::assertStringContainsString('height="32px"', $svg);
		self::assertStringContainsString('viewBox="0 0 24 24"', $svg);
		self::assertStringContainsString('stroke="#ff0000"', $svg);
		self::assertStringContainsString('class="iikiti-icon iikiti-icon--box"', $svg);
	}

	public function testMarksSvgDecorativeForAssistiveTech(): void
	{
		$svg = (new LucideIconSet())->svg('box');
		self::assertIsString($svg);

		self::assertStringContainsString('aria-hidden="true"', $svg);
		self::assertStringContainsString('focusable="false"', $svg);
	}

	public function testEscapesHostileColourValue(): void
	{
		$svg = (new LucideIconSet())->svg('box', 24, '"><script>alert(1)</script>');
		self::assertIsString($svg);

		self::assertStringNotContainsString('<script>', $svg);
		self::assertStringContainsString('&quot;&gt;', $svg);
	}

	public function testClampsNonPositiveSizeToOne(): void
	{
		$svg = (new LucideIconSet())->svg('box', 0);
		self::assertIsString($svg);

		self::assertStringContainsString('width="1px"', $svg);
	}

	public function testOmittedSizeSizesToContainerInEm(): void
	{
		$svg = (new LucideIconSet())->svg('box');
		self::assertIsString($svg);

		self::assertStringContainsString('width="1em"', $svg);
		self::assertStringContainsString('height="1em"', $svg);
	}

	public function testStrokeWidthIsFormattedWithoutTrailingZeros(): void
	{
		$svgTwo = (new LucideIconSet())->svg('box', 24, 'currentColor', 2.0);
		$svgHalf = (new LucideIconSet())->svg('box', 24, 'currentColor', 1.5);
		self::assertIsString($svgTwo);
		self::assertIsString($svgHalf);
		self::assertStringContainsString('stroke-width="2"', $svgTwo);
		self::assertStringContainsString('stroke-width="1.5"', $svgHalf);
	}

	public function testGlyphReturnsNumericReferenceForKnownIcon(): void
	{
		$glyph = (new LucideIconSet())->glyph('box');

		self::assertNotNull($glyph);
		self::assertMatchesRegularExpression('/^&#x[0-9A-F]{4};$/', $glyph);
	}

	public function testGlyphIsNullForUnknownIcon(): void
	{
		self::assertNull((new LucideIconSet())->glyph('does-not-exist'));
	}
}
