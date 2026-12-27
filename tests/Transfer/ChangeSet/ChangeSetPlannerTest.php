<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Transfer\ChangeSet;

use iikiti\CMS\Transfer\ChangeSet\ChangeAction;
use iikiti\CMS\Transfer\ChangeSet\ChangeSetPlanner;
use iikiti\CMS\Transfer\Config\ConfigItem;
use PHPUnit\Framework\TestCase;

final class ChangeSetPlannerTest extends TestCase
{
	public function testDualHashThreeWayDiffMatrix(): void
	{
		$planner = new ChangeSetPlanner();

		$createSrc = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000001', 'new', 's1', ['a' => 1]);
		$sameSrc = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000002', 'same', 's1', ['a' => 2]);
		$sameTgt = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000002', 'same', 's1', ['a' => 2]);

		$updSrc = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000003', 'upd', 's1', ['a' => 99]);
		$updTgt = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000003', 'upd', 's1', ['a' => 10]);

		$confSrc = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000004', 'conf', 's1', ['a' => 20]);
		$confTgt = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000004', 'conf', 's1', ['a' => 30]);

		$base = [
			'template:01950000-0000-7000-8000-000000000003' => ['sourceHash' => $updTgt->hash, 'targetHash' => $updTgt->hash],
			'template:01950000-0000-7000-8000-000000000004' => ['sourceHash' => 'old-src', 'targetHash' => 'old-tgt'],
		];

		$set = $planner->plan('git', [$createSrc, $sameSrc, $updSrc, $confSrc], [$sameTgt, $updTgt, $confTgt], $base);

		$actionsByKey = [];
		foreach ($set->items as $item) {
			$actionsByKey[$item->ref->key] = $item->action;
		}

		self::assertSame(ChangeAction::CREATE, $actionsByKey['01950000-0000-7000-8000-000000000001']);
		self::assertSame(ChangeAction::UNCHANGED, $actionsByKey['01950000-0000-7000-8000-000000000002']);
		self::assertSame(ChangeAction::UPDATE, $actionsByKey['01950000-0000-7000-8000-000000000003']);
		self::assertSame(ChangeAction::CONFLICT, $actionsByKey['01950000-0000-7000-8000-000000000004']);
	}

	public function testConvergesOnEqualHashWithoutSpuriousConflict(): void
	{
		$planner = new ChangeSetPlanner();
		$src = ConfigItem::fromPayload('shell', '01950000-0000-7000-8000-000000000010', 'header', 's1', ['role' => 'header']);
		$tgt = ConfigItem::fromPayload('shell', '01950000-0000-7000-8000-000000000010', 'header', 's1', ['role' => 'header']);
		$base = ['shell:01950000-0000-7000-8000-000000000010' => ['sourceHash' => 'stale', 'targetHash' => 'stale']];

		$set = $planner->plan('git', [$src], [$tgt], $base);
		self::assertFalse($set->hasConflicts());
		self::assertSame(ChangeAction::UNCHANGED, $set->items[0]->action);
	}

	public function testDriftModeFlagsUnmanagedTargetItem(): void
	{
		$planner = new ChangeSetPlanner();
		$tgt = ConfigItem::fromPayload('template', '01950000-0000-7000-8000-000000000099', 'rogue', 's1', ['x' => 1]);

		$set = $planner->plan('git', [], [$tgt], [], detectDrift: true);
		self::assertCount(1, $set->drifts());
		self::assertSame(ChangeAction::DRIFT, $set->items[0]->action);
	}
}
