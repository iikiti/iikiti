<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Redirects;

use iikiti\CMS\Web\Routing\ReservedRoutePrefixRegistry;
use iikiti\Extension\Redirects\Service\RedirectPathNormalizer;
use PHPUnit\Framework\TestCase;

final class RedirectPathNormalizerTest extends TestCase
{
	private RedirectPathNormalizer $normalizer;

	#[\Override]
	protected function setUp(): void
	{
		$this->normalizer = new RedirectPathNormalizer(new ReservedRoutePrefixRegistry());
	}

	public function testNormalizeRequestPathHandlesSlashesAndCase(): void
	{
		self::assertSame('/about/team', $this->normalizer->normalizeRequestPath('/About//Team/'));
		self::assertSame('/blog', $this->normalizer->normalizeRequestPath('BLOG/'));
		self::assertNull($this->normalizer->normalizeRequestPath('/'));
		self::assertNull($this->normalizer->normalizeRequestPath(''));
		self::assertNull($this->normalizer->normalizeRequestPath("/bad\npath"));
	}

	public function testNormalizeRequestPathRejectsReservedPrefixes(): void
	{
		self::assertNull($this->normalizer->normalizeRequestPath('/admin/pages'));
		self::assertNull($this->normalizer->normalizeRequestPath('/api/v1/test'));
		self::assertNull($this->normalizer->normalizeRequestPath('/login'));
		self::assertSame('/admin-handbook', $this->normalizer->normalizeRequestPath('/admin-handbook'));
	}

	public function testNormalizeSourcePatternThrowsOnInvalidInputs(): void
	{
		self::assertSame('/old-page', $this->normalizer->normalizeSourcePattern('/Old-Page/'));

		$this->expectException(\InvalidArgumentException::class);
		$this->normalizer->normalizeSourcePattern('/admin/secret');
	}

	public function testRoutePathConversionHelpers(): void
	{
		self::assertSame('about/team', $this->normalizer->toRoutePath('/about/team'));
		self::assertSame('/about/team', $this->normalizer->fromRoutePath('About/Team/'));
		self::assertSame('/', $this->normalizer->fromRoutePath(''));
	}
}
