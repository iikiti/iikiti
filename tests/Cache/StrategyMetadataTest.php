<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Cache;

use iikiti\CMS\Cache\StrategyMetadata;
use PHPUnit\Framework\TestCase;

final class StrategyMetadataTest extends TestCase
{
	public function testMetadataFields(): void
	{
		$metadata = new StrategyMetadata(
			'redis_cache',
			'Redis Cache',
			'Stores entries in Redis.',
			['method_level', 'tags']
		);

		self::assertSame('redis_cache', $metadata->name);
		self::assertSame('Redis Cache', $metadata->label);
		self::assertSame('Stores entries in Redis.', $metadata->description);
		self::assertSame(['method_level', 'tags'], $metadata->capabilities);
	}

	public function testDefaults(): void
	{
		$metadata = new StrategyMetadata('none', 'Disabled');

		self::assertSame('', $metadata->description);
		self::assertSame([], $metadata->capabilities);
	}
}
