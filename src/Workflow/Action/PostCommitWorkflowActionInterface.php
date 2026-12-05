<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Action;

/**
 * Optional interface for {@see WorkflowTransitionActionInterface} implementations
 * that need to dispatch side-effect events (such as webhooks) strictly after
 * WorkflowInstanceManager commits its database transaction.
 */
interface PostCommitWorkflowActionInterface
{
	/**
	 * Invoked immediately after the workflow transition transaction commits.
	 */
	public function afterCommit(): void;

	/**
	 * Clears any buffered post-commit state when a transaction rolls back or ends.
	 */
	public function clearPendingPostCommit(): void;
}
