<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\BlockEditor;

use iikiti\CMS\Web\BlockEditor\Sanitize\BlockTreeSanitizer;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use PHPUnit\Framework\TestCase;

final class RichTextSanitizerTest extends TestCase
{
	public function testStripsDangerousTagsAttributesAndUris(): void
	{
		$sanitizer = new RichTextSanitizer();

		$dirty = '<p>Hello <strong>world</strong></p>'
			.'<script>alert(1)</script>'
			.'<img src="x" onerror="alert(2)">'
			.'<svg onload="alert(3)"><circle/></svg>'
			.'<a href="javascript:alert(4)" onclick="evil()" target="_blank">Click</a>'
			.'<a href="data:text/html,<script>alert(5)</script>">Data</a>'
			.'<a href="https://example.com" target="_blank">Safe</a>'
			.'<span lang="fr-FR" style="color:red">Bonjour</span>';

		$clean = $sanitizer->sanitize($dirty);

		self::assertStringNotContainsString('<script', $clean);
		self::assertStringNotContainsString('onerror', $clean);
		self::assertStringNotContainsString('<svg', $clean);
		self::assertStringNotContainsString('javascript:', $clean);
		self::assertStringNotContainsString('onclick', $clean);
		self::assertStringNotContainsString('data:text/html', $clean);
		self::assertStringNotContainsString('style=', $clean);
		self::assertStringContainsString('<strong>world</strong>', $clean);
		self::assertStringContainsString('href="https://example.com"', $clean);
		self::assertStringContainsString('rel="noopener noreferrer"', $clean);
		self::assertStringContainsString('<span lang="fr-FR">Bonjour</span>', $clean);
	}

	public function testBlockTreeSanitizerCleansNestedTextBlocks(): void
	{
		$treeSanitizer = new BlockTreeSanitizer(new RichTextSanitizer());
		$cleaned = $treeSanitizer->sanitizeTree([
			'main' => [[
				'id' => 'c1',
				'type' => 'container',
				'children' => [[
					'id' => 't1',
					'type' => 'text',
					'content' => ['content' => '<p>Hi</p><script>xss()</script>'],
				]],
			]],
		]);

		self::assertSame('<p>Hi</p>', $cleaned['main'][0]['children'][0]['content']['content']);
	}

	public function testInvalidLangAttributeIsStrippedWithoutThrowing(): void
	{
		$sanitizer = new RichTextSanitizer();
		$out = $sanitizer->sanitize('<p><span lang="invalid!">Bad</span> <span lang="fr-ca">Bonjour</span></p>');
		self::assertSame('<p><span>Bad</span> <span lang="fr-CA">Bonjour</span></p>', $out);
	}
}
