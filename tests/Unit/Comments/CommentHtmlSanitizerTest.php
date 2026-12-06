<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Comments;

use iikiti\Extension\Comments\Sanitize\CommentHtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class CommentHtmlSanitizerTest extends TestCase
{
	private CommentHtmlSanitizer $sanitizer;

	protected function setUp(): void
	{
		$this->sanitizer = new CommentHtmlSanitizer();
	}

	public function testAllowsConfirmedBasicFormattingTags(): void
	{
		$input = '<p><strong>Bold</strong> <em>Italic</em> <u>Under</u> <s>Strike</s> <sup>2</sup> <sub>2</sub> <code>inline()</code></p><blockquote><p>Quote</p></blockquote>';
		$result = $this->sanitizer->sanitize($input);

		self::assertStringContainsString('<strong>Bold</strong>', $result['html']);
		self::assertStringContainsString('<em>Italic</em>', $result['html']);
		self::assertStringContainsString('<u>Under</u>', $result['html']);
		self::assertStringContainsString('<s>Strike</s>', $result['html']);
		self::assertStringContainsString('<sup>2</sup>', $result['html']);
		self::assertStringContainsString('<sub>2</sub>', $result['html']);
		self::assertStringContainsString('<code>inline()</code>', $result['html']);
		self::assertStringContainsString('<blockquote>', $result['html']);
		self::assertStringContainsString('Bold Italic Under Strike 2 2 inline()', $result['text']);
	}

	public function testEnforcesSafeLinksAndRelAttributes(): void
	{
		$input = '<p><a href="https://example.com" onclick="alert(1)" style="color:red">Safe</a> <a href="javascript:alert(1)">Bad</a></p>';
		$result = $this->sanitizer->sanitize($input);

		self::assertStringContainsString('href="https://example.com"', $result['html']);
		self::assertStringContainsString('rel="ugc nofollow noopener noreferrer"', $result['html']);
		self::assertStringNotContainsString('onclick', $result['html']);
		self::assertStringNotContainsString('style=', $result['html']);
		self::assertStringNotContainsString('javascript:', $result['html']);
	}

	public function testDropsDisallowedMediaAndActiveElements(): void
	{
		$input = '<p>Hello</p><script>alert(1)</script><img src="https://evil.example/a.gif" alt="gif"><svg><circle/></svg><iframe src="https://evil.example"></iframe>';
		$result = $this->sanitizer->sanitize($input);

		self::assertSame('<p>Hello</p>', $result['html']);
		self::assertSame('Hello', $result['text']);
	}

	public function testWrapsPlainTextFallbackSafely(): void
	{
		$result = $this->sanitizer->sanitize("Line 1\nLine 2\n\nPara 2");

		self::assertSame('<p>Line 1<br>Line 2</p><p>Para 2</p>', $result['html']);
		self::assertSame('Line 1 Line 2 Para 2', $result['text']);
	}
}
