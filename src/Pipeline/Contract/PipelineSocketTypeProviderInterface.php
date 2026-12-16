<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Socket\PipelineSocketTypeDescriptor;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

#[AutoconfigureTag('iikiti.pipeline.socket_type_provider')]
interface PipelineSocketTypeProviderInterface
{
	/**
	 * @return list<PipelineSocketTypeDescriptor>
	 */
	public function getSocketTypes(): array;
}
