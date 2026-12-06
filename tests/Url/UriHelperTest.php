<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Url;

use iikiti\CMS\Url\UriHelper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UriHelperTest extends TestCase
{
	public function testParseAbsoluteAuthorityUrlAcceptsValidUrlsIncludingIdnAndUtf8(): void
	{
		$https = UriHelper::parseAbsoluteAuthorityUrl('https://example.com/path?a=1#frag');
		self::assertNotNull($https);
		self::assertSame('https', $https->getScheme());
		self::assertSame('example.com', $https->getAsciiHost());

		$idn = UriHelper::parseAbsoluteAuthorityUrl('https://münchen.de/café');
		self::assertNotNull($idn);
		self::assertSame('xn--mnchen-3ya.de', $idn->getAsciiHost());
		self::assertSame('/caf%C3%A9', $idn->getPath());

		$ws = UriHelper::parseAbsoluteAuthorityUrl('wss://collab.example.com:8443/room', ['ws', 'wss']);
		self::assertNotNull($ws);
		self::assertSame('wss', $ws->getScheme());
		self::assertSame(8443, $ws->getPort());

		$ipv6 = UriHelper::parseAbsoluteAuthorityUrl('https://[::1]:8443/test');
		self::assertNotNull($ipv6);
		self::assertSame('[::1]', $ipv6->getAsciiHost());
	}

	#[DataProvider('provideInvalidAuthorityUrls')]
	public function testParseAbsoluteAuthorityUrlRejectsAdversarialInputs(string $rawUrl): void
	{
		self::assertNull(UriHelper::parseAbsoluteAuthorityUrl($rawUrl));
	}

	/** @return iterable<string,array{0:string}> */
	public static function provideInvalidAuthorityUrls(): iterable
	{
		yield 'empty' => [''];
		yield 'javascript' => ['javascript:alert(1)'];
		yield 'tab in scheme' => ["java\tscript:alert(1)"];
		yield 'tab in host' => ["https://ex\tample.com/"];
		yield 'newline' => ["https://example.com/\r\n"];
		yield 'null byte' => ["https://example.com/\0"];
		yield 'protocol relative' => ['//evil.com/path'];
		yield 'backslash authority' => ['https://good.com\@evil.com/'];
		yield 'scheme no slashes' => ['http:example.com'];
		yield 'triple slash' => ['https:///example.com'];
		yield 'credentials' => ['https://user:pass@example.com/'];
		yield 'empty userinfo' => ['https://@127.0.0.1/'];
		yield 'unencoded space' => ['https://example.com/a b'];
		yield 'exceeds max length' => ['https://example.com/'.str_repeat('a', 2048)];
	}

	public function testIsSafeInternalPathDoesNotTrimAndRejectsTraversalOrProtocolRelative(): void
	{
		self::assertTrue(UriHelper::isSafeInternalPath('/'));
		self::assertTrue(UriHelper::isSafeInternalPath('/admin/pages?page=2#top'));
		self::assertTrue(UriHelper::isSafeInternalPath('/café/menu'));

		self::assertFalse(UriHelper::isSafeInternalPath(' /safe'));
		self::assertFalse(UriHelper::isSafeInternalPath("/safe\r\n"));
		self::assertFalse(UriHelper::isSafeInternalPath('//evil.com'));
		self::assertFalse(UriHelper::isSafeInternalPath('/\\evil.com'));
		self::assertFalse(UriHelper::isSafeInternalPath('/foo\\bar'));
		self::assertFalse(UriHelper::isSafeInternalPath('relative/path'));
		self::assertFalse(UriHelper::isSafeInternalPath('/path?a=1', allowQuery: false));
		self::assertFalse(UriHelper::isSafeInternalPath('/path#frag', allowFragment: false));
	}

	public function testSanitizeWebUrlHandlesSchemesFragmentsAndRelativePaths(): void
	{
		self::assertSame('/about', UriHelper::sanitizeWebUrl('/about'));
		self::assertSame('#section', UriHelper::sanitizeWebUrl('#section', allowFragmentOnly: true));
		self::assertNull(UriHelper::sanitizeWebUrl('#section', allowFragmentOnly: false));
		self::assertSame('mailto:user@example.com', UriHelper::sanitizeWebUrl('mailto:user@example.com', ['http', 'https', 'mailto']));
		self::assertNull(UriHelper::sanitizeWebUrl('mailto:user@example.com', ['http', 'https']));
		self::assertNull(UriHelper::sanitizeWebUrl('mailto:', ['mailto']));
		self::assertSame('docs/guide', UriHelper::sanitizeWebUrl('docs/guide', allowRelativePath: true));
		self::assertNull(UriHelper::sanitizeWebUrl('https:evil.com', allowRelativePath: true));
		self::assertNull(UriHelper::sanitizeWebUrl('javascript:alert(1)', allowRelativePath: true));
		self::assertNull(UriHelper::sanitizeWebUrl('//evil.com'));
		self::assertNull(UriHelper::sanitizeWebUrl("  /ok\r\n"));
	}

	public function testExtractOriginAndNormalizedHost(): void
	{
		self::assertSame('https://example.com', UriHelper::extractOrigin('https://example.com:443/path?x=1'));
		self::assertSame('https://example.com:8443', UriHelper::extractOrigin('https://example.com:8443/path'));
		self::assertSame('https://cdn.example.com', UriHelper::extractOrigin('//cdn.example.com/a.js', allowProtocolRelative: true));
		self::assertNull(UriHelper::extractOrigin('///evil.com/a.js', allowProtocolRelative: true));

		self::assertSame('::1', UriHelper::extractNormalizedHost('https://[::1]:8443/test', stripIpv6Brackets: true));
		self::assertSame('[::1]', UriHelper::extractNormalizedHost('https://[::1]:8443/test', stripIpv6Brackets: false));
		self::assertSame('localhost', UriHelper::extractNormalizedHost('https://LOCALHOST./hook', stripTrailingDot: true));
		self::assertNull(UriHelper::extractNormalizedHost("https://ex\tample.com/"));
	}

	public function testIsValidHostRejectsPortsSlashesTrailingColonAndWhitespace(): void
	{
		self::assertTrue(UriHelper::isValidHost('example.com'));
		self::assertTrue(UriHelper::isValidHost('münchen.de'));
		self::assertTrue(UriHelper::isValidHost('[::1]'));
		self::assertTrue(UriHelper::isValidHost('example.com:8443', allowPort: true));

		self::assertFalse(UriHelper::isValidHost(' example.com'));
		self::assertFalse(UriHelper::isValidHost("example.com\n"));
		self::assertFalse(UriHelper::isValidHost('example.com/'));
		self::assertFalse(UriHelper::isValidHost('example.com:'));
		self::assertFalse(UriHelper::isValidHost('example.com:443', allowPort: false));
		self::assertFalse(UriHelper::isValidHost('example.com:0443', allowPort: false));
		self::assertFalse(UriHelper::isValidHost('[::1]:443', allowPort: false));
		self::assertFalse(UriHelper::isValidHost('user@example.com'));
	}

	public function testResolveRelativeUrlAndExtractRawQuery(): void
	{
		self::assertSame('https://example.com/a/b', UriHelper::resolveRelativeUrl('/a/b', 'https://example.com/x'));
		self::assertNull(UriHelper::resolveRelativeUrl('javascript:alert(1)', 'https://example.com/x'));
		self::assertSame('v=abc%26def&t=10', UriHelper::extractRawQuery('https://youtube.com/watch?v=abc%26def&t=10'));
		self::assertSame('/watch', UriHelper::extractPath('https://youtube.com/watch?v=1'));
	}
}
