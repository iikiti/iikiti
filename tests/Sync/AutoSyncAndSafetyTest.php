<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Sync;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginAutoloader;
use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
use iikiti\CMS\Transfer\ChangeSet\ChangeItem;
use iikiti\CMS\Transfer\ChangeSet\ChangeSet;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\Extension\Sync\Service\AutoSyncOrchestrator;
use iikiti\Extension\Sync\Service\SyncApplyContext;
use iikiti\Extension\Sync\Service\SyncConflictManager;
use iikiti\Extension\Sync\Service\SyncTombstoneManager;
use PHPUnit\Framework\TestCase;

final class AutoSyncAndSafetyTest extends TestCase
{
	public static function setUpBeforeClass(): void
	{
		PluginAutoloader::register('iikiti\\Extension\\Sync', dirname(__DIR__, 2).'/plugins/iikiti-sync/src');
	}

	public function testGitOpsOverlapIsRejected(): void
	{
		$orch = $this->makeOrchestrator();
		$this->expectException(\InvalidArgumentException::class);
		$this->expectExceptionMessage('GitOps-owned');
		$orch->assertNoGitOpsOverlap(['template', 'content_type'], ['content_type', 'taxonomy']);
	}

	public function testCircuitBreakerTripsBeforeWrites(): void
	{
		$orch = $this->makeOrchestrator();
		$items = [];
		for ($i = 0; $i < 5; ++$i) {
			$items[] = new ChangeItem(ChangeAction::UPDATE, new ConfigRef('template', 'k'.$i, 's1'));
		}
		$result = $orch->checkCircuitBreaker(new ChangeSet('remote:staging', $items), maxChangesPerRun: 3, maxDeletesPerRun: 1);
		self::assertTrue($result['tripped']);
		self::assertStringContainsString('max_changes_per_run', $result['reason']);
	}

	public function testInboundAuthorizationDeniesProdPushByDefaultAndOutOfScopeItems(): void
	{
		$orch = $this->makeOrchestrator();
		$item = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 'site-a', ['a' => 1]);

		self::assertFalse($orch->isItemAuthorizedByPolicy([
			'enabled' => true,
			'accepts_inbound_push' => false,
			'resource_types' => ['template'],
			'site_uuid' => 'site-a',
		], $item, isInboundPush: true));

		self::assertFalse($orch->isItemAuthorizedByPolicy([
			'enabled' => true,
			'accepts_inbound_push' => true,
			'resource_types' => ['shell'],
			'site_uuid' => 'site-a',
		], $item, isInboundPush: true));

		self::assertTrue($orch->isItemAuthorizedByPolicy([
			'enabled' => true,
			'accepts_inbound_push' => true,
			'resource_types' => ['template'],
			'site_uuid' => 'site-a',
		], $item, isInboundPush: true));
	}

	public function testConvergeOnEqualHashAndCasAndResurrectionGuard(): void
	{
		$item = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 'site-a', ['a' => 1]);

		$conn = self::createStub(Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$conn->method('fetchOne')->willReturn(false);
		$orch = $this->makeOrchestrator($conn);

		// Identical hash converges.
		self::assertSame('converged', $orch->evaluateInboundItem($item, $item->hash, 'stale-base'));
		// Matching base hash applies via CAS.
		self::assertSame('apply', $orch->evaluateInboundItem($item, 'local-old', 'local-old'));
		// Concurrent remote edit conflicts.
		self::assertSame('conflict', $orch->evaluateInboundItem($item, 'local-edited', 'local-old'));

		// Tombstone resurrection guard: same hash skips, different hash conflicts.
		$tombConn = self::createStub(Connection::class);
		$tombConn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$tombConn->method('fetchOne')->willReturn($item->hash);
		$tombOrch = $this->makeOrchestrator($tombConn);
		self::assertSame('skip_deleted', $tombOrch->evaluateInboundItem($item, null, null));

		$modified = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 'site-a', ['a' => 2]);
		self::assertSame('conflict', $tombOrch->evaluateInboundItem($modified, null, null));
	}

	public function testEchoSuppressionTracksVisitedPeersAcrossCycles(): void
	{
		$ctx = new SyncApplyContext();
		self::assertFalse($ctx->isActive());

		$ctx->run('inst-a', ['inst-b'], 'corr-1', function () use ($ctx): void {
			self::assertTrue($ctx->isActive());
			self::assertTrue($ctx->shouldSuppressForPeer('inst-a'));
			self::assertTrue($ctx->shouldSuppressForPeer('inst-b'));
			self::assertFalse($ctx->shouldSuppressForPeer('inst-c'));
		});

		self::assertFalse($ctx->isActive());
	}

	private function makeOrchestrator(?Connection $conn = null): AutoSyncOrchestrator
	{
		$connection = $conn ?? self::createStub(Connection::class);
		if (null === $conn) {
			$connection->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		}
		$tableNames = new DatabaseTableNameResolver($connection, 'public');

		return new AutoSyncOrchestrator(
			$connection,
			$tableNames,
			new SyncTombstoneManager($connection, $tableNames),
			new SyncConflictManager($connection, $tableNames),
			new ChangeSetPlanner(),
		);
	}
}
