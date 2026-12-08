<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Unit\Content\Release;

use iikiti\CMS\Content\Publishing\PublishedContentContext;
use PHPUnit\Framework\TestCase;

final class PublishedContentContextReleaseTest extends TestCase
{
	public function testReleasePreviewScopeAndModeSwitchingClearsStaleState(): void
	{
		$ctx = new PublishedContentContext();
		$ctx->setReleasePreview(42, [10, 20, 10], [30]);

		self::assertTrue($ctx->isReleasePreview());
		self::assertSame(42, $ctx->getReleaseId());
		self::assertSame([10, 20], $ctx->getReleaseIncludeIds());
		self::assertSame([30], $ctx->getReleaseExcludeIds());
		self::assertSame('release:42', $ctx->cacheDiscriminator());

		// runUnfiltered should temporarily clear release state and restore it afterward.
		$ctx->runUnfiltered(static function () use ($ctx): void {
			self::assertTrue($ctx->isUnfiltered());
			self::assertNull($ctx->getReleaseId());
			self::assertSame([], $ctx->getReleaseIncludeIds());
		});

		self::assertTrue($ctx->isReleasePreview());
		self::assertSame(42, $ctx->getReleaseId());
		self::assertSame([10, 20], $ctx->getReleaseIncludeIds());

		// Explicit switch to live clears release fields.
		$ctx->setLive();
		self::assertTrue($ctx->isLive());
		self::assertNull($ctx->getReleaseId());
		self::assertSame([], $ctx->getReleaseIncludeIds());
		self::assertSame([], $ctx->getReleaseExcludeIds());
		self::assertSame('live', $ctx->cacheDiscriminator());
	}
}
