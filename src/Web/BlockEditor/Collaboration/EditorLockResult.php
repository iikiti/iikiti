<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Outcome of an exclusive lock acquire, renew, or takeover attempt.
 */
final readonly class EditorLockResult
{
	/**
	 * @param 'acquired'|'locked_by_other'|'locked_by_self_other_tab'|'contested'             $status
	 * @param array{userId:int, displayName:string, acquiredAt:string, expiresAt:string}|null $holder
	 * @param array{userId:int, displayName:string, tabId:string}|null                        $previousHolder
	 */
	public function __construct(
		public string $status,
		public ?string $lockToken = null,
		public ?array $holder = null,
		public ?array $previousHolder = null,
	) {
	}

	public function isAcquired(): bool
	{
		return 'acquired' === $this->status;
	}
}
