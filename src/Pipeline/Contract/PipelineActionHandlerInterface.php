<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Contract;

use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;

interface PipelineActionHandlerInterface
{
	public function execute(PipelineNodeContext $context): PipelineNodeResult;
}
