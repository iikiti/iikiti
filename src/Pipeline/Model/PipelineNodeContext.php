<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Model;

final readonly class PipelineNodeContext
{
	/**
	 * @param array<string, mixed> $inputs
	 * @param array<string, mixed> $config
	 * @param array<string, mixed> $metadata
	 */
	public function __construct(
		public int $siteId,
		public string $nodeId,
		public string $nodeKey,
		public PipelineExecutionMode $executionMode,
		public array $inputs = [],
		public array $config = [],
		public array $metadata = [],
	) {
	}
}
