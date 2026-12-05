<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Cache\Edge;

use iikiti\CMS\Cache\Edge\CacheTagHeaderFormat;
use iikiti\CMS\Cache\Edge\CdnPurgerInterface;
use iikiti\CMS\Cache\Edge\CdnPurgerRegistry;
use iikiti\CMS\Cache\Edge\EdgeCacheSettings;
use iikiti\CMS\Cache\Edge\PurgeContext;
use iikiti\CMS\Cache\Edge\PurgeResult;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Message\PurgeCacheTagsMessage;
use iikiti\CMS\MessageHandler\PurgeCacheTagsHandler;
use iikiti\CMS\Repository\Object\SiteRepository;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class PurgeCacheTagsHandlerTest extends TestCase
{
	public function testChunksTagsAndFansOutToAllSitesForSiteSpecificPurger(): void
	{
		$site1 = $this->siteWithPurger('1', 'varnish');
		$site2 = $this->siteWithPurger('2', 'varnish');

		$calls = [];
		$fakePurger = new class($calls) implements CdnPurgerInterface {
			/** @param list<array{site:string,tags:list<string>}> $calls */
			public function __construct(public array &$calls)
			{
			}

			public function tagHeaderFormat(array $config = []): CacheTagHeaderFormat
			{
				return CacheTagHeaderFormat::Xkey;
			}

			public function maxTagsPerRequest(): int
			{
				return 2;
			}

			public function validateConfig(array $config): array
			{
				return $config;
			}

			public function purgeTags(PurgeContext $context, array $tags): PurgeResult
			{
				$this->calls[] = ['site' => (string) $context->site->getId(), 'tags' => $tags];

				return PurgeResult::ok('varnish', count($tags));
			}

			public function purgeUrls(PurgeContext $context, array $urls): PurgeResult
			{
				return PurgeResult::ok('varnish', count($urls));
			}

			public function purgeAll(PurgeContext $context): PurgeResult
			{
				return PurgeResult::ok('varnish', 1);
			}

			public function testConnection(PurgeContext $context): PurgeResult
			{
				return PurgeResult::ok('varnish', 0);
			}
		};

		$sites = self::createStub(SiteRepository::class);
		$sites->method('findAll')->willReturn([$site1, $site2]);

		$locator = new class($fakePurger) implements ContainerInterface {
			public function __construct(private readonly CdnPurgerInterface $purger)
			{
			}

			public function get(string $id): mixed
			{
				return $this->purger;
			}

			public function has(string $id): bool
			{
				return 'varnish' === $id;
			}
		};

		$handler = new PurgeCacheTagsHandler($sites, new CdnPurgerRegistry($locator));
		$handler(new PurgeCacheTagsMessage(siteId: 0, tags: ['obj_1', 'obj_2', 'obj_3'], fanOutAllSites: true));

		// 3 tags with chunk size 2 across 2 distinct sites = 4 calls (not deduped across sites for varnish).
		self::assertCount(4, $calls);
		self::assertSame('1', $calls[0]['site']);
		self::assertSame(['obj_1', 'obj_2'], $calls[0]['tags']);
		self::assertSame('2', $calls[2]['site']);
	}

	private function siteWithPurger(string $id, string $provider): Site
	{
		$site = new Site();
		(new \ReflectionProperty(DbObject::class, 'id'))->setValue($site, $id);
		EdgeCacheSettings::fromArray([
			'enabled' => true,
			'purgers' => [['provider' => $provider, 'enabled' => true, 'config' => []]],
		])->applyToSite($site);

		return $site;
	}
}
