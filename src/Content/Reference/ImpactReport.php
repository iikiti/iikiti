<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

/**
 * Result DTO returned by {@see EntityImpactAnalyzer::analyze()} and included in
 * HTTP `409 Conflict` responses from {@see EntityImpactConflictException}.
 */
final readonly class ImpactReport
{
	/**
	 * @param list<array<string, mixed>> $items
	 */
	public function __construct(
		public string $targetType,
		public string $targetId,
		public string $action,
		public int $siteId,
		public int $totalCount,
		public int $liveCount,
		public int $draftCount,
		public string $severity,
		public bool $blocking,
		public bool $autoRedirectEnabled,
		public array $items,
		public ?EntityRef $target = null,
		public int $limit = 50,
		public int $offset = 0,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'targetType' => $this->targetType,
			'targetId' => $this->targetId,
			'action' => $this->action,
			'siteId' => $this->siteId,
			'totalCount' => $this->totalCount,
			'liveCount' => $this->liveCount,
			'draftCount' => $this->draftCount,
			'severity' => $this->severity,
			'blocking' => $this->blocking,
			'autoRedirectEnabled' => $this->autoRedirectEnabled,
			'target' => $this->target?->toArray(),
			'items' => $this->items,
			'limit' => $this->limit,
			'offset' => $this->offset,
		];
	}
}
