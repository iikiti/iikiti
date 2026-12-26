<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Cache;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Request/job-scoped queue for post-commit PWA manifest/config cache invalidation.
 * Drained on kernel.terminate, console.terminate, and WorkerMessageHandledEvent.
 */
final class PendingPwaCacheInvalidationQueue implements ResetInterface
{
	/** @var array<int, true> */
	private array $siteIds = [];

	public function enqueue(int $siteId): void
	{
		if ($siteId > 0) {
			$this->siteIds[$siteId] = true;
		}
	}

	/** @return list<int> */
	public function drain(): array
	{
		$ids = array_keys($this->siteIds);
		$this->siteIds = [];

		return $ids;
	}

	public function reset(): void
	{
		$this->siteIds = [];
	}
}
