<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineCompilationResult
{
	/**
	 * @param list<string>                  $topologicalOrder
	 * @param list<string>                  $triggerKeys
	 * @param list<string>                  $actionKeys
	 * @param list<PipelineValidationError> $errors
	 */
	public function __construct(
		public bool $valid,
		public PipelineGraph $graph,
		public string $graphHash,
		public array $topologicalOrder = [],
		public array $triggerKeys = [],
		public array $actionKeys = [],
		public array $errors = [],
	) {
	}
}
