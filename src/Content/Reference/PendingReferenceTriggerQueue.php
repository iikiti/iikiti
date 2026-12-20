<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped queue holding `core.references.broken_detected` triggers until
 * `kernel.terminate` / `console.terminate` so `AsyncPipelineDispatcher::dispatch()`
 * never executes a nested ORM flush inside Doctrine `postFlush()`.
 */
final class PendingReferenceTriggerQueue implements ResetInterface
{
	/** @var list<array{siteId: int, targetType: string, targetId: string, brokenReason: string, impactedCount: int}> */
	private array $pending = [];

	private bool $suppressed = false;

	public function enqueue(
		int $siteId,
		string $targetType,
		string $targetId,
		string $brokenReason,
		int $impactedCount,
	): void {
		if ($this->suppressed || $impactedCount <= 0) {
			return;
		}

		$this->pending[] = [
			'siteId' => $siteId,
			'targetType' => $targetType,
			'targetId' => $targetId,
			'brokenReason' => $brokenReason,
			'impactedCount' => $impactedCount,
		];
	}

	/**
	 * Suppresses enqueueing during batch operations such as `iikiti:references:rebuild`.
	 *
	 * @template T
	 *
	 * @param callable(): T $callback
	 *
	 * @return T
	 */
	public function suppress(callable $callback): mixed
	{
		$previous = $this->suppressed;
		$this->suppressed = true;
		try {
			return $callback();
		} finally {
			$this->suppressed = $previous;
		}
	}

	/**
	 * @return list<array{siteId: int, targetType: string, targetId: string, brokenReason: string, impactedCount: int}>
	 */
	public function drain(): array
	{
		$items = $this->pending;
		$this->pending = [];

		return $items;
	}

	public function reset(): void
	{
		$this->pending = [];
		$this->suppressed = false;
	}
}
