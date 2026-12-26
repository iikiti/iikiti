<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\DigitalAsset\PerceptualHash;

use iikiti\CMS\DigitalAsset\PerceptualHash\PerceptualDuplicateFinder;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Service\DigitalAssetSerializer;
use PHPUnit\Framework\TestCase;

final class PerceptualDuplicateFinderTest extends TestCase
{
	public function testReturnsEmptyWithoutQueryingForInvalidHashes(): void
	{
		$repo = $this->createMock(DigitalAssetRepository::class);
		$repo->expects(self::never())->method('findNearDuplicatesForSites');

		$finder = new PerceptualDuplicateFinder($repo, new DigitalAssetSerializer());
		self::assertSame([], $finder->findMatches('bad', null, [], true));
		self::assertSame([], $finder->findMatches(null, null, [], true));
	}

	public function testClampsThresholdAndLimitAndSerializesMatches(): void
	{
		$asset = new UploadedDigitalAsset('Match', 'image/png', str_repeat('a', 64));
		$dhash = '0404080808081010';
		$phash = 'c61d4711b7ecc724';

		$repo = $this->createMock(DigitalAssetRepository::class);
		$repo->expects(self::once())->
			method('findNearDuplicatesForSites')->
			with($dhash, $phash, ['1'], false, 32, null, 25, true)->
			willReturn([
				[
					'asset' => $asset,
					'dhashDistance' => 2,
					'phashDistance' => 4,
					'minDistance' => 2,
					'similarity' => 0.9688,
				],
			]);

		$finder = new PerceptualDuplicateFinder($repo, new DigitalAssetSerializer(), 10);
		$matches = $finder->findMatches($dhash, $phash, ['1'], false, 999, null, 999, true);

		self::assertCount(1, $matches);
		self::assertSame(2, $matches[0]['dhashDistance']);
		self::assertSame(4, $matches[0]['phashDistance']);
		self::assertSame(0.9688, $matches[0]['similarity']);
		self::assertSame('Match', $matches[0]['asset']['title']);
	}
}
