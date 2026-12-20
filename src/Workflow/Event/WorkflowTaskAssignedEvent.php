<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Event;

use iikiti\CMS\Entity\Workflow\WorkflowTask;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a durable {@see WorkflowTask} is created and assigned to a
 * user or role (excluding supplemental tasks owned by another producer such as
 * `editorial_comment:`).
 */
final class WorkflowTaskAssignedEvent extends Event
{
	public function __construct(
		public readonly WorkflowTask $task,
		public readonly ?int $actorUserId = null,
		public readonly ?string $workflowKey = null,
	) {
	}
}
