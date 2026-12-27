<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Service;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Worker-/request-scoped context tracking echo-suppression metadata during an
 * active sync apply so mutations applied by sync do not bounce back to the
 * originating peer or loop around A→B→C→A topologies.
 */
final class SyncApplyContext implements ResetInterface
{
	private ?string $originInstanceId = null;
	/** @var list<string> */
	private array $visitedInstanceIds = [];
	private ?string $correlationId = null;

	/**
	 * @param list<string> $visitedInstanceIds
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function run(string $originInstanceId, array $visitedInstanceIds, string $correlationId, callable $callback): mixed
	{
		$prevOrigin = $this->originInstanceId;
		$prevVisited = $this->visitedInstanceIds;
		$prevCorr = $this->correlationId;

		$this->originInstanceId = $originInstanceId;
		$this->visitedInstanceIds = array_values(array_unique([$originInstanceId, ...$visitedInstanceIds]));
		$this->correlationId = $correlationId;

		try {
			return $callback();
		} finally {
			$this->originInstanceId = $prevOrigin;
			$this->visitedInstanceIds = $prevVisited;
			$this->correlationId = $prevCorr;
		}
	}

	public function isActive(): bool
	{
		return null !== $this->originInstanceId;
	}

	public function getOriginInstanceId(): ?string
	{
		return $this->originInstanceId;
	}

	/** @return list<string> */
	public function getVisitedInstanceIds(): array
	{
		return $this->visitedInstanceIds;
	}

	public function getCorrelationId(): ?string
	{
		return $this->correlationId;
	}

	public function shouldSuppressForPeer(string $peerInstanceId): bool
	{
		return in_array($peerInstanceId, $this->visitedInstanceIds, true);
	}

	public function reset(): void
	{
		$this->originInstanceId = null;
		$this->visitedInstanceIds = [];
		$this->correlationId = null;
	}
}
