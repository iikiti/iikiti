<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Entity\Object\Site;
use PHPUnit\Framework\TestCase;

final class EdgeCacheSettingsTest extends TestCase
{
	public function testDefaultsAndRoundTrip(): void
	{
		$site = new Site();
		$defaults = EdgeCacheSettings::fromSite($site);
		self::assertFalse($defaults->enabled);
		self::assertSame(300, $defaults->sMaxAge);
		self::assertSame(60, $defaults->staleWhileRevalidate);
		self::assertSame(300, $defaults->staleIfError);
		self::assertFalse($defaults->requireCspNonce);
		self::assertSame([], $defaults->purgers);

		$custom = EdgeCacheSettings::fromArray([
			'enabled' => true,
			'sMaxAge' => 600,
			'staleWhileRevalidate' => 120,
			'staleIfError' => 900,
			'requireCspNonce' => true,
			'purgers' => [
				['provider' => 'log', 'enabled' => true, 'config' => ['headerFormat' => 'cache_tag']],
				['provider' => 'cloudflare', 'enabled' => false, 'config' => []],
			],
		]);
		$custom->applyToSite($site);

		$loaded = EdgeCacheSettings::fromSite($site);
		self::assertTrue($loaded->enabled);
		self::assertSame(600, $loaded->sMaxAge);
		self::assertCount(1, $loaded->enabledPurgers());
		self::assertSame('log', $loaded->enabledPurgers()[0]['provider']);
	}

	public function testHeaderFormatBudgetCollapse(): void
	{
		self::assertSame('obj_1,site_1', CacheTagHeaderFormat::CacheTag->formatHeaderValue(['obj_1', 'site_1'], 'site_1'));
		self::assertSame('obj_1 site_1', CacheTagHeaderFormat::SurrogateKey->formatHeaderValue(['obj_1', 'site_1'], 'site_1'));
		self::assertNull(CacheTagHeaderFormat::None->formatHeaderValue(['obj_1'], 'site_1'));

		$manyTags = array_map(static fn (int $i): string => 'obj_'.$i, range(1, 1000));
		self::assertSame('site_1', CacheTagHeaderFormat::CacheTag->formatHeaderValue($manyTags, 'site_1'));
	}
}
