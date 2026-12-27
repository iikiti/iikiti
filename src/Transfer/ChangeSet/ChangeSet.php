<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\ChangeSet;

/**
 * Topologically ordered collection of planned `ChangeItem`s.
 */
final readonly class ChangeSet
{
	/** @param list<ChangeItem> $items */
	public function __construct(
		public string $sourceLabel,
		public array $items,
	) {
	}

	/** @return list<ChangeItem> */
	public function actionable(): array
	{
		return array_values(array_filter(
			$this->items,
			static fn (ChangeItem $i): bool => in_array($i->action, [ChangeAction::CREATE, ChangeAction::UPDATE, ChangeAction::DELETE], true),
		));
	}

	/** @return list<ChangeItem> */
	public function conflicts(): array
	{
		return array_values(array_filter(
			$this->items,
			static fn (ChangeItem $i): bool => ChangeAction::CONFLICT === $i->action,
		));
	}

	/** @return list<ChangeItem> */
	public function drifts(): array
	{
		return array_values(array_filter(
			$this->items,
			static fn (ChangeItem $i): bool => ChangeAction::DRIFT === $i->action,
		));
	}

	public function hasChanges(): bool
	{
		return array_any(
			$this->items,
			static fn (ChangeItem $i): bool => ChangeAction::UNCHANGED !== $i->action,
		);
	}

	public function hasConflicts(): bool
	{
		return [] !== $this->conflicts();
	}

	public function hasDestructive(): bool
	{
		return array_any(
			$this->items,
			static fn (ChangeItem $i): bool => $i->destructive,
		);
	}

	public function hasBreaking(): bool
	{
		return array_any(
			$this->items,
			static fn (ChangeItem $i): bool => $i->breaking,
		);
	}

	/** @return array<string, int> */
	public function counts(): array
	{
		$counts = [];
		foreach (ChangeAction::cases() as $action) {
			$counts[$action->value] = 0;
		}
		foreach ($this->items as $item) {
			++$counts[$item->action->value];
		}

		return $counts;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'sourceLabel' => $this->sourceLabel,
			'counts' => $this->counts(),
			'items' => array_map(static fn (ChangeItem $i): array => $i->toArray(), $this->items),
		];
	}
}
