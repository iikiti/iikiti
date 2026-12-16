<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.action_provider')]
interface PipelineActionProviderInterface
{
	/**
	 * @return list<PipelineActionDescriptor>
	 */
	public function getActions(): array;

	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface;
}
