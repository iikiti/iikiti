<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Content\Bulk;

use iikiti\CMS\Content\Bulk\BulkOperationContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Service\DatabaseCacheManager;
use PHPUnit\Framework\TestCase;

final class BulkOperationContextTest extends TestCase
{
	public function testCommitCoalescesCacheInvalidationsAndRunsPostCommitCallbacks(): void
	{
		$context = new BulkOperationContext();
		$cache = $this->createMock(DatabaseCacheManager::class);
		$cache->expects(self::once())->method('invalidate')->with(DbObject::class);

		$state = new \stdClass();
		$state->ran = 0;
		$context->begin();
		self::assertTrue($context->isActive());
		$context->deferCacheInvalidation([DbObject::class, DbObject::class], false, [], false);
		$context->deferPostCommit(static function () use ($state): void {
			++$state->ran;
		});
		self::assertSame(0, $state->ran, 'Callback must not run before commit.');

		$context->commit($cache);
		self::assertFalse($context->isActive());
		self::assertSame(1, $state->ran);
	}

	public function testRollbackDiscardsCallbacksAndBumpsDbObjectCacheIfDirty(): void
	{
		$context = new BulkOperationContext();
		$cache = $this->createMock(DatabaseCacheManager::class);
		$cache->expects(self::once())->method('invalidate')->with(DbObject::class);

		$ran = 0;
		$context->begin();
		$context->deferCacheInvalidation([DbObject::class], true, [], false);
		$context->deferPostCommit(static function () use (&$ran): void {
			++$ran;
		});

		$context->rollback($cache);
		self::assertFalse($context->isActive());
		self::assertSame(0, $ran, 'Rolled-back callbacks must be discarded.');
	}

	public function testCommitIsolatesThrowingPostCommitCallbackAndRunsRemaining(): void
	{
		$context = new BulkOperationContext();
		$ranSecond = false;
		$context->begin();
		$context->deferPostCommit(static function (): void {
			throw new \RuntimeException('Simulated Messenger outage');
		});
		$context->deferPostCommit(static function () use (&$ranSecond): void {
			$ranSecond = true;
		});

		$context->commit();
		self::assertFalse($context->isActive());
		self::assertTrue($ranSecond, 'Subsequent post-commit callbacks must still execute.');
	}

	public function testRollbackInvokesRegisteredCleanupCallbacks(): void
	{
		$context = new BulkOperationContext();
		$cleaned = false;
		$context->begin();
		$context->deferRollback(static function () use (&$cleaned): void {
			$cleaned = true;
		});

		$context->rollback();
		self::assertTrue($cleaned);
	}
}
