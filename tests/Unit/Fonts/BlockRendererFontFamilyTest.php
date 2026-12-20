<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Fonts;

use iikiti\CMS\Web\BlockEditor\Render\BlockRenderer;
use PHPUnit\Framework\TestCase;

final class BlockRendererFontFamilyTest extends TestCase
{
	public function testFontFamilyAndFontStyleNormalization(): void
	{
		$ref = new \ReflectionClass(BlockRenderer::class);
		$renderer = $ref->newInstanceWithoutConstructor();
		$method = $ref->getMethod('normalizeCssValue');

		// Allowed values
		self::assertSame("'Open Sans', sans-serif", $method->invoke($renderer, 'font-family', 'Open Sans, sans-serif'));
		self::assertSame('var(--iikiti-dt-font-sans)', $method->invoke($renderer, 'font-family', 'var(--iikiti-dt-font-sans)'));
		self::assertSame("'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif", $method->invoke($renderer, 'font-family', "'Inter', ui-sans-serif, system-ui, -apple-system, sans-serif"));
		self::assertSame('blinkmacsystemfont, sans-serif', $method->invoke($renderer, 'font-family', 'BlinkMacSystemFont, sans-serif'));
		self::assertSame('italic', $method->invoke($renderer, 'font-style', 'Italic'));

		// Rejected injection / unsafe values
		self::assertNull($method->invoke($renderer, 'font-family', '"Inter", sans-serif'));
		self::assertNull($method->invoke($renderer, 'font-family', 'Inter; background: url(https://evil.test)'));
		self::assertNull($method->invoke($renderer, 'font-family', '</style><script>alert(1)</script>'));
		self::assertNull($method->invoke($renderer, 'font-family', 'var(--arbitrary-token)'));
		self::assertNull($method->invoke($renderer, 'font-style', 'bold'));
	}
}
