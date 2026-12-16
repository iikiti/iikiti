<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.definition_provider')]
interface PipelineDefinitionProviderInterface
{
	/**
	 * @return list<PipelineDefinitionDescriptor>
	 */
	public function getDefinitions(): array;
}
