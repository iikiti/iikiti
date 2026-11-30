<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Cache\Strategy;

use Doctrine\ORM\AbstractQuery;
use iikiti\CMS\Cache\Strategy\NoCacheStrategy;
use PHPUnit\Framework\TestCase;

final class NoCacheStrategyTest extends TestCase
{
	private NoCacheStrategy $strategy;

	protected function setUp(): void
	{
		$this->strategy = new NoCacheStrategy();
	}

	public function testMetadata(): void
	{
		self::assertSame('none', $this->strategy->getName());
		self::assertSame('Disabled', $this->strategy->getLabel());
		self::assertNotSame('', $this->strategy->getDescription());
		self::assertSame([], $this->strategy->getCapabilities());
	}

	public function testIsNeverEnabled(): void
	{
		self::assertFalse($this->strategy->isEnabled([]));
		self::assertFalse($this->strategy->isEnabled(['cache' => true]));
		self::assertFalse($this->strategy->isEnabled(['cache' => false]));
	}

	public function testDecorateQueryIsNoOp(): void
	{
		/** @var AbstractQuery<array-key,mixed>&\PHPUnit\Framework\MockObject\MockObject $query */
		$query = $this->createMock(AbstractQuery::class);
		$query->expects($this->never())->method('enableResultCache');

		$this->strategy->decorateQuery($query, 'key', 300);
	}

	public function testCacheResultInvokesCallback(): void
	{
		$invocations = 0;
		$result = $this->strategy->cacheResult('key', function () use (&$invocations) {
			++$invocations;

			return 'value';
		}, 300, ['tag']);

		self::assertSame('value', $result);
		self::assertSame(1, $invocations);
	}

	public function testInvalidateAndClearAreNoOps(): void
	{
		$this->strategy->invalidate('App\Entity\Thing');
		$this->strategy->clear();
		$this->addToAssertionCount(2);
	}
}
