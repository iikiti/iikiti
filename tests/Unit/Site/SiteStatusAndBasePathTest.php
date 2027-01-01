<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Site;

use Doctrine\Common\Collections\ArrayCollection;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Site\SiteStatus;
use PHPUnit\Framework\TestCase;

final class SiteStatusAndBasePathTest extends TestCase
{
	public function testNormalizeBasePath(): void
	{
		self::assertSame('', Site::normalizeBasePath(null));
		self::assertSame('', Site::normalizeBasePath(''));
		self::assertSame('', Site::normalizeBasePath('/'));
		self::assertSame('/blog', Site::normalizeBasePath('blog/'));
		self::assertSame('/en/docs', Site::normalizeBasePath('/en/docs/'));
	}

	public function testRejectsTraversalOrInvalidBasePath(): void
	{
		$this->expectException(\InvalidArgumentException::class);
		Site::normalizeBasePath('/blog/../admin');
	}

	public function testSiteStatusDefaultsToLiveAndRoundTrips(): void
	{
		$site = new Site();
		$site->setProperties(new ArrayCollection());

		self::assertSame(SiteStatus::Live, $site->getSiteStatus());
		$site->setSiteStatus(SiteStatus::Disabled);
		self::assertSame(SiteStatus::Disabled, $site->getSiteStatus());
		$site->setSiteStatus(SiteStatus::Maintenance);
		self::assertSame(SiteStatus::Maintenance, $site->getSiteStatus());
	}

	public function testSelectBestBasePathMatchUsesLongestPrefix(): void
	{
		$root = $this->makeSite('');
		$docs = $this->makeSite('/docs');
		$docsV2 = $this->makeSite('/docs/v2');

		$sites = [$root, $docs, $docsV2];

		self::assertSame($root, SiteRepository::selectBestBasePathMatch($sites, '/about'));
		self::assertSame($docs, SiteRepository::selectBestBasePathMatch($sites, '/docs'));
		self::assertSame($docs, SiteRepository::selectBestBasePathMatch($sites, '/docs/getting-started'));
		self::assertSame($docsV2, SiteRepository::selectBestBasePathMatch($sites, '/docs/v2/api'));
		self::assertSame($root, SiteRepository::selectBestBasePathMatch($sites, '/docs-archive'));
	}

	private function makeSite(string $basePath): Site
	{
		$site = new Site();
		$site->setProperties(new ArrayCollection());
		$site->setBasePath($basePath);

		return $site;
	}
}
