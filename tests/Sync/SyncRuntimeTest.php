<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Sync;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\Extension\Sync\Config\ContentReleaseConfigCodec;
use iikiti\Extension\Sync\Config\CustomContentEntrySyncCodec;
use iikiti\Extension\Sync\Config\DigitalAssetSyncCodec;
use iikiti\Extension\Sync\Config\PageSyncCodec;
use PHPUnit\Framework\TestCase;

final class SyncRuntimeTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		PluginAutoloader::register('iikiti\\Extension\\Sync', dirname(__DIR__, 2).'/plugins/iikiti-sync/src');
	}

	public function testRuntimeAndContentCodecsAreExcludedFromGitOps(): void
	{
		$em = self::createStub(EntityManagerInterface::class);

		self::assertFalse(new ContentReleaseConfigCodec($em)->isGitOpsEligible());
		self::assertFalse(new PageSyncCodec($em)->isGitOpsEligible());
		self::assertFalse(new CustomContentEntrySyncCodec($em)->isGitOpsEligible());
		self::assertFalse(new DigitalAssetSyncCodec($em)->isGitOpsEligible());
	}

	public function testTombstonePruneTaskProviderIsGlobalAndNonOverlapping(): void
	{
		$provider = new \iikiti\Extension\Sync\Batch\SyncTombstonePruneTaskProvider();
		self::assertSame('sync.tombstones.prune', $provider->getKey());
		self::assertSame('global', $provider->getScope());
		self::assertFalse($provider->allowsOverlap());
	}
}
