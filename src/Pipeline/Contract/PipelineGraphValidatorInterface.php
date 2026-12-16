<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Model\PipelineGraph;
use iikiti\CMS\Pipeline\Model\PipelineValidationError;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.graph_validator')]
interface PipelineGraphValidatorInterface
{
	public function supports(?string $policyKey, PipelineExecutionMode $mode): bool;

	/**
	 * @return list<PipelineValidationError>
	 */
	public function validate(PipelineGraph $graph, PipelineExecutionMode $mode, ?string $policyKey = null): array;
}
