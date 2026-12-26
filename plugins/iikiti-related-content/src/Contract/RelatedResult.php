<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

final readonly class RelatedResult
{
	/**
	 * @param list<RelatedItemView>                                                  $items
	 * @param list<array{id: int, type: string, source: string, score: ?float}>|null $debugAttribution Admin preview only
	 */
	public function __construct(
		public int $sourceObjectId,
		public RelationKind $kind,
		public array $items,
		public ?array $debugAttribution = null,
		public bool $sourceAccessible = true,
	) {
	}
}
