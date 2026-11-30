<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin;

use iikiti\CMS\Plugin\PluginState;
use PHPUnit\Framework\TestCase;

final class PluginStateTest extends TestCase
{
	public function testPublishedIsApproved(): void
	{
		self::assertTrue(PluginState::Published->isApproved());
		self::assertFalse(PluginState::Testing->isApproved());
	}

	public function testRejectedIsPermanentlyBlocked(): void
	{
		self::assertTrue(PluginState::Rejected->isPermanentlyBlocked());
		self::assertFalse(PluginState::Development->isPermanentlyBlocked());
	}

	public function testFromStoreDefaultsToPendingReview(): void
	{
		self::assertSame(PluginState::PendingReview, PluginState::fromStore(null));
		self::assertSame(PluginState::PendingReview, PluginState::fromStore(''));
	}

	public function testFromStoreMapsUnknownStateToRejected(): void
	{
		self::assertSame(PluginState::Rejected, PluginState::fromStore('something-new'));
	}

	public function testFromStoreParsesKnownState(): void
	{
		self::assertSame(PluginState::Published, PluginState::fromStore('published'));
		self::assertSame(PluginState::Testing, PluginState::fromStore('testing'));
	}
}
