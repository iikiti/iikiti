<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Action;

use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Workflow\Action\PostCommitWorkflowActionInterface;
use iikiti\CMS\Workflow\Action\PreTransactionWorkflowActionInterface;
use iikiti\CMS\Workflow\Action\WorkflowActionContext;
use iikiti\CMS\Workflow\Action\WorkflowTransitionActionInterface;

abstract readonly class AbstractContentPublishingAction implements WorkflowTransitionActionInterface, PreTransactionWorkflowActionInterface, PostCommitWorkflowActionInterface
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

	#[\Override]
	public function afterCommit(): void
	{
		$this->handler->afterCommit();
	}

	#[\Override]
	public function clearPendingPostCommit(): void
	{
		$this->handler->clearPendingPostCommit();
	}
}
