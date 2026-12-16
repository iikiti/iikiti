<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineLockPolicy;

final readonly class PipelineDefinitionDescriptor
{
	public function __construct(
		public string $definitionKey,
		public string $slug,
		public string $name,
		public string $category,
		public PipelineExecutionMode $executionMode,
		public PipelineGraph $graph,
		public string $ownerType = 'core',
		public ?string $ownerPlugin = null,
		public string $description = '',
		public PipelineLockPolicy $lockPolicy = new PipelineLockPolicy(deletable: false),
		public ?string $policyKey = null,
		public bool $enabledByDefault = true,
	) {
	}
}
