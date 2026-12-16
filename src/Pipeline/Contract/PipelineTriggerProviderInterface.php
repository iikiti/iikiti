<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.trigger_provider')]
interface PipelineTriggerProviderInterface
{
	/**
	 * @return list<PipelineTriggerDescriptor>
	 */
	public function getTriggers(): array;
}
