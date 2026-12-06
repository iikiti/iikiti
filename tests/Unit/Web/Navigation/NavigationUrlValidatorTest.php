<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Web\Navigation;

use iikiti\CMS\Web\Navigation\NavigationUrlValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NavigationUrlValidatorTest extends TestCase
{
	private NavigationUrlValidator $validator;

	protected function setUp(): void
	{
		$this->validator = new NavigationUrlValidator();
	}

	/** @return iterable<string, array{string}> */
	public static function validUrls(): iterable
	{
		yield 'root path' => ['/'];
		yield 'nested relative path' => ['/about/team?tab=1#bio'];
		yield 'fragment only' => ['#top'];
		yield 'https url' => ['https://example.com/docs'];
		yield 'http url' => ['http://example.org/path'];
	}

	#[DataProvider('validUrls')]
	public function testValidUrlsAreAccepted(string $url): void
	{
		self::assertSame($url, $this->validator->validateUrl($url));
	}

	/** @return iterable<string, array{string}> */
	public static function invalidUrls(): iterable
	{
		yield 'empty' => [''];
		yield 'javascript scheme' => ['javascript:alert(1)'];
		yield 'uppercase javascript' => ['JaVaScRiPt:alert(1)'];
		yield 'data uri' => ['data:text/html,<script>alert(1)</script>'];
		yield 'vbscript' => ['vbscript:msgbox(1)'];
		yield 'protocol-relative' => ['//evil.example/phish'];
		yield 'backslash protocol-relative' => ['/\\evil.example/phish'];
		yield 'control char' => ["/about\r\nSet-Cookie: a=b"];
		yield 'relative without leading slash' => ['about/team'];
	}

	#[DataProvider('invalidUrls')]
	public function testInvalidUrlsAreRejected(string $url): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateUrl($url);
	}

	public function testRenderTaxonomyTermUrlEncodesSegments(): void
	{
		$url = $this->validator->renderTaxonomyTermUrl('/{taxonomy_slug}/{term_path}', 'news', 'ai ml', 'tech/ai ml');
		self::assertSame('/news/tech/ai%20ml', $url);

		$queryUrl = $this->validator->renderTaxonomyTermUrl('/blog?category={term_slug}', 'categories', 'web dev', 'web dev');
		self::assertSame('/blog?category=web%20dev', $queryUrl);
	}

	public function testInvalidUrlPatternRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateUrlPattern('/{unknown_token}');
	}

	public function testBackslashUrlPatternRejected(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		$this->validator->validateUrlPattern('/\\evil.example/{term_slug}');
	}
}
