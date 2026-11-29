<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Action;

use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Workflow\Action\PreTransactionWorkflowActionInterface;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;

abstract readonly class AbstractContentPublishingAction implements WorkflowTransitionActionInterface, PreTransactionWorkflowActionInterface
{
	public function __construct(private ContentPublishingActionHandler $handler)
	{
	}

	#[\Override]
	public function prepareBeforeTransaction(WorkflowInstance $instance, string $transitionName, ?object $subject): void
	{
		$this->handler->prepareBeforeTransaction($instance, $subject);
	}

	#[\Override]
	public function execute(WorkflowActionContext $context): void
	{
		$this->handler->handle($this->getKey(), $context);
	}
}
