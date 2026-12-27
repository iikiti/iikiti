<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\ChangeSet;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
use iikiti\CMS\Transfer\ChangeSet\ChangeItem;
use iikiti\CMS\Transfer\ChangeSet\ChangeSet;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetApplier;
use iikiti\CMS\Transfer\ChangeSet\ConfigSyncStateStore;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\ConfigCodecInterface;
use iikiti\CMS\Transfer\Config\ConfigCodecRegistry;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\CMS\Transfer\Config\ConfigScope;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class ChangeSetApplierTest extends TestCase
{
	public function testDryRunDoesNotWriteOrAcquireTransaction(): void
	{
		$conn = $this->createMock(Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$conn->expects(self::never())->method('beginTransaction');

		$item = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 's1', ['a' => 1]);
		$set = new ChangeSet('git', [new ChangeItem(ChangeAction::CREATE, $item->ref(), $item)]);
		$applier = new ChangeSetApplier(
			$conn,
			new ConfigCodecRegistry([$this->stubCodec()]),
			new ConfigSyncStateStore($conn, new DatabaseTableNameResolver($conn, 'public')),
			new LockFactory(new InMemoryStore()),
		);

		$summary = $applier->apply($set, new ApplyContext(dryRun: true));
		self::assertSame(0, $summary['applied']);
		self::assertSame(1, $summary['skipped']);
	}

	public function testRefusesDestructiveDeleteWithoutAllowDelete(): void
	{
		$conn = self::createStub(Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$applier = new ChangeSetApplier(
			$conn,
			new ConfigCodecRegistry([$this->stubCodec()]),
			new ConfigSyncStateStore($conn, new DatabaseTableNameResolver($conn, 'public')),
			new LockFactory(new InMemoryStore()),
		);

		$set = new ChangeSet('git', [new ChangeItem(ChangeAction::DELETE, new ConfigRef('template', 'k1', 's1'), destructive: true)]);
		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('--allow-delete');
		$applier->apply($set, new ApplyContext(dryRun: false, allowDelete: false));
	}

	public function testAppliesUsingRealPostApplyTargetHashAndHandlesDestructiveConflict(): void
	{
		$item = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 's1', ['a' => 1]);
		$normalizedTarget = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 's1', ['a' => 1, 'defaulted' => true]);

		$recorded = [];
		$deletedKeys = [];

		$conn = $this->createMock(Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$conn->expects(self::once())->method('beginTransaction');
		$conn->expects(self::once())->method('commit');
		$conn->method('executeStatement')->willReturnCallback(static function (string $sql, array $params) use (&$recorded, &$deletedKeys): int {
			if (str_contains($sql, 'INSERT INTO')) {
				$recorded[] = $params;
			} elseif (str_contains($sql, 'DELETE FROM')) {
				$deletedKeys[] = $params['key'];
			}

			return 1;
		});

		$codec = $this->stubCodec($normalizedTarget);
		$applier = new ChangeSetApplier(
			$conn,
			new ConfigCodecRegistry([$codec]),
			new ConfigSyncStateStore($conn, new DatabaseTableNameResolver($conn, 'public')),
			new LockFactory(new InMemoryStore()),
		);

		$set = new ChangeSet('git', [
			new ChangeItem(ChangeAction::CREATE, $item->ref(), $item),
			new ChangeItem(ChangeAction::CONFLICT, new ConfigRef('template', 'del-1', 's1'), null, null, destructive: true),
		]);

		$summary = $applier->apply($set, new ApplyContext(dryRun: false, allowDelete: true), onConflict: 'source');
		self::assertSame(1, $summary['applied']);
		self::assertSame(1, $summary['deleted']);
		self::assertSame($item->hash, $recorded[0]['sourceHash']);
		self::assertSame($normalizedTarget->hash, $recorded[0]['targetHash']);
		self::assertSame(['del-1'], $deletedKeys);
	}

	public function testRollsBackTransactionOnCodecFailure(): void
	{
		$item = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 't', 's1', ['a' => 1]);

		$conn = $this->createMock(Connection::class);
		$conn->method('quoteSingleIdentifier')->willReturnCallback(static fn (string $s): string => $s);
		$conn->method('isTransactionActive')->willReturn(true);
		$conn->expects(self::once())->method('beginTransaction');
		$conn->expects(self::once())->method('rollBack');
		$conn->expects(self::never())->method('commit');

		$applier = new ChangeSetApplier(
			$conn,
			new ConfigCodecRegistry([$this->stubCodec(throwOnApply: true)]),
			new ConfigSyncStateStore($conn, new DatabaseTableNameResolver($conn, 'public')),
			new LockFactory(new InMemoryStore()),
		);

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('boom');
		$applier->apply(new ChangeSet('git', [new ChangeItem(ChangeAction::CREATE, $item->ref(), $item)]), new ApplyContext(dryRun: false));
	}

	private function stubCodec(?ConfigItem $postApply = null, bool $throwOnApply = false): ConfigCodecInterface
	{
		return new class($postApply, $throwOnApply) implements ConfigCodecInterface {
			public function __construct(private readonly ?ConfigItem $postApply, private readonly bool $throwOnApply)
			{
			}

			public function getType(): string
			{
				return 'template';
			}

			public function getScope(): ConfigScope
			{
				return ConfigScope::SITE;
			}

			public function isGitOpsEligible(): bool
			{
				return true;
			}

			public function list(?Site $site = null): iterable
			{
				return [];
			}

			public function normalize(object $item): ConfigItem
			{
				assert($item instanceof ConfigItem);

				return $item;
			}

			public function findAndNormalize(ConfigRef $ref): ?ConfigItem
			{
				return $this->postApply;
			}

			public function dependencies(ConfigItem $item): array
			{
				return [];
			}

			public function validate(ConfigItem $item): array
			{
				return [];
			}

			public function apply(ConfigItem $item, ApplyContext $context): void
			{
				if ($this->throwOnApply) {
					throw new \RuntimeException('boom');
				}
			}

			public function delete(ConfigRef $ref, ApplyContext $context): void
			{
			}

			public function getJsonSchema(): array
			{
				return ['type' => 'object'];
			}
		};
	}
}
