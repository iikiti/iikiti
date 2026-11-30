<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Cache;

use iikiti\CMS\Service\CacheState;
use PHPUnit\Framework\TestCase;

final class CacheStateTest extends TestCase
{
	public function testEnabledByDefault(): void
	{
		$state = new CacheState();
		self::assertTrue($state->isEnabled());
	}

	public function testConstructorEnablesState(): void
	{
		$state = new CacheState(false);
		self::assertFalse($state->isEnabled());

		$state = new CacheState(true);
		self::assertTrue($state->isEnabled());
	}

	public function testDisableAndEnable(): void
	{
		$state = new CacheState();
		$state->disable();

		self::assertFalse($state->isEnabled());

		$state->enable();
		self::assertTrue($state->isEnabled());
	}

	public function testStrategyOverride(): void
	{
		$state = new CacheState();
		self::assertNull($state->getOverrideStrategy());

		$state->setOverrideStrategy('none');
		self::assertSame('none', $state->getOverrideStrategy());

		$state->setOverrideStrategy(null);
		self::assertNull($state->getOverrideStrategy());
	}

	public function testResetRestoresDefaults(): void
	{
		$state = new CacheState(false);
		$state->setOverrideStrategy('none');

		$state->reset();

		self::assertTrue($state->isEnabled());
		self::assertNull($state->getOverrideStrategy());
	}
}
