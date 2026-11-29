<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision\Diff;

/** Structured diff between two revision snapshots (bounded to MAX_CHANGES entries). */
final readonly class RevisionDiff
{
	/**
	 * @param list<array<string,mixed>> $blocks
	 * @param list<array<string,mixed>> $settings
	 */
	public function __construct(
		public array $blocks,
		public array $settings,
		public bool $truncated,
		public int $totalChanges,
	) {
	}

	/** @return array{blocks:list<array<string,mixed>>, settings:list<array<string,mixed>>, truncated:bool, totalChanges:int} */
	public function toArray(): array
	{
		return [
			'blocks' => $this->blocks,
			'settings' => $this->settings,
			'truncated' => $this->truncated,
			'totalChanges' => $this->totalChanges,
		];
	}
}
