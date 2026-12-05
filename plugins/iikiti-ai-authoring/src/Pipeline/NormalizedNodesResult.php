<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Pipeline;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class NormalizedNodesResult
{
	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param list<string>              $warnings
	 */
	public function __construct(
		public array $nodes,
		public string $summary,
		public array $warnings = [],
	) {
	}
}
