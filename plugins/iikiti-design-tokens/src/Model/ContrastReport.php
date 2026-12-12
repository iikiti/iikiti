<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Model;

/**
 * Result of WCAG 2.1 contrast analysis across light and dark semantic pairs.
 */
final readonly class ContrastReport
{
	/**
	 * @param list<array{
	 *     mode: string,
	 *     foregroundKey: string,
	 *     backgroundKey: string,
	 *     foreground: string,
	 *     background: string,
	 *     ratio: float,
	 *     thresholdAa: float,
	 *     thresholdAaa: float,
	 *     passesAa: bool,
	 *     passesAaa: bool,
	 *     category: string
	 * }> $pairs
	 * @param list<array<string, mixed>> $failures
	 */
	public function __construct(
		public bool $passingAa,
		public bool $passingAaa,
		public array $pairs,
		public array $failures,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'passingAa' => $this->passingAa,
			'passingAaa' => $this->passingAaa,
			'failureCount' => count($this->failures),
			'pairs' => $this->pairs,
			'failures' => $this->failures,
		];
	}
}
