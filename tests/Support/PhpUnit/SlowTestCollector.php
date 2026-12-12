<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Support\PhpUnit;

/**
 * Pure collector for PHPUnit test and class-hook durations exceeding a budget.
 */
final class SlowTestCollector
{
	/** @var list<array{id:string,kind:'test'|'hook',durationMs:float}> */
	private array $violations = [];

	/** @var array<string,int> */
	private array $testStarts = [];

	/** @var array<string,int> */
	private array $beforeClassStarts = [];

	/** @var array<string,int> */
	private array $afterClassStarts = [];

	/** @var list<string> */
	private array $pendingWarnings = [];

	public function __construct(
		private readonly float $thresholdMs = 1000.0,
		private readonly float $hookThresholdMs = 1000.0,
		private readonly string $exemptGroup = 'slow',
	) {
	}

	public function startTest(string $id): void
	{
		$this->testStarts[$id] = hrtime(true);
	}

	/**
	 * @param list<string> $groups
	 */
	public function finishTest(string $id, array $groups, bool $queueWarning): ?string
	{
		$start = $this->testStarts[$id] ?? null;
		unset($this->testStarts[$id]);
		if (null === $start) {
			return null;
		}

		$warning = $this->recordTest($id, (hrtime(true) - $start) / 1_000_000.0, $groups);
		if (null !== $warning && $queueWarning) {
			$this->pendingWarnings[] = $warning;
		}

		return $warning;
	}

	public function startBeforeClass(string $className): void
	{
		if (!isset($this->beforeClassStarts[$className])) {
			$this->beforeClassStarts[$className] = hrtime(true);
		}
	}

	public function finishBeforeClass(string $className, bool $queueWarning): ?string
	{
		$start = $this->beforeClassStarts[$className] ?? null;
		unset($this->beforeClassStarts[$className]);
		if (null === $start) {
			return null;
		}

		$warning = $this->recordHook($className.'::setUpBeforeClass', (hrtime(true) - $start) / 1_000_000.0);
		if (null !== $warning && $queueWarning) {
			$this->pendingWarnings[] = $warning;
		}

		return $warning;
	}

	public function startAfterClass(string $className): void
	{
		if (!isset($this->afterClassStarts[$className])) {
			$this->afterClassStarts[$className] = hrtime(true);
		}
	}

	public function finishAfterClass(string $className, bool $queueWarning): ?string
	{
		$start = $this->afterClassStarts[$className] ?? null;
		unset($this->afterClassStarts[$className]);
		if (null === $start) {
			return null;
		}

		$warning = $this->recordHook($className.'::tearDownAfterClass', (hrtime(true) - $start) / 1_000_000.0);
		if (null !== $warning && $queueWarning) {
			$this->pendingWarnings[] = $warning;
		}

		return $warning;
	}

	/**
	 * @return list<string>
	 */
	public function drainPendingWarnings(): array
	{
		$warnings = $this->pendingWarnings;
		$this->pendingWarnings = [];

		return $warnings;
	}

	/**
	 * @param list<string> $groups
	 */
	public function recordTest(string $id, float $durationMs, array $groups): ?string
	{
		if (in_array($this->exemptGroup, $groups, true)) {
			return null;
		}
		if ($durationMs < $this->thresholdMs) {
			return null;
		}

		$this->violations[] = [
			'id' => $id,
			'kind' => 'test',
			'durationMs' => $durationMs,
		];

		return sprintf('Slow test (%.3fs >= %.3fs): %s', $durationMs / 1000.0, $this->thresholdMs / 1000.0, $id);
	}

	public function recordHook(string $id, float $durationMs): ?string
	{
		if ($durationMs < $this->hookThresholdMs) {
			return null;
		}

		$this->violations[] = [
			'id' => $id,
			'kind' => 'hook',
			'durationMs' => $durationMs,
		];

		return sprintf('Slow class hook (%.3fs >= %.3fs): %s', $durationMs / 1000.0, $this->hookThresholdMs / 1000.0, $id);
	}

	/**
	 * @return list<array{id:string,kind:'test'|'hook',durationMs:float}>
	 */
	public function violations(): array
	{
		$sorted = $this->violations;
		usort($sorted, static fn (array $a, array $b): int => $b['durationMs'] <=> $a['durationMs']);

		return $sorted;
	}

	public function formatReport(): string
	{
		$violations = $this->violations();
		if ([] === $violations) {
			return '';
		}

		$lines = [
			sprintf(
				'Slow tests/hooks (>= %.3fs test / >= %.3fs hook, excluding #[Group(\'%s\')]): %d',
				$this->thresholdMs / 1000.0,
				$this->hookThresholdMs / 1000.0,
				$this->exemptGroup,
				count($violations),
			),
		];
		foreach ($violations as $entry) {
			$lines[] = sprintf('  %6.3fs [%s] %s', $entry['durationMs'] / 1000.0, $entry['kind'], $entry['id']);
		}

		return implode(PHP_EOL, $lines).PHP_EOL;
	}
}
