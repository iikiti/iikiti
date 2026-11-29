<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Action;

use iikiti\CMS\Entity\Workflow\WorkflowInstance;

/**
 * Optional interface for {@see WorkflowTransitionActionInterface} implementations
 * that need to perform non-transactional preparation (such as PostgreSQL partition
 * DDL via SitePartitionManager) before WorkflowInstanceManager opens a DB transaction.
 */
interface PreTransactionWorkflowActionInterface
{
	public function prepareBeforeTransaction(WorkflowInstance $instance, string $transitionName, ?object $subject): void;
}
