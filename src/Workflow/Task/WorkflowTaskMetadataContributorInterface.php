<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Task;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Allows core and plugins to attach batch-computed metadata (e.g., unresolved
 * review thread counts) to serialized workflow tasks without N+1 queries.
 */
#[AutoconfigureTag('iikiti.workflow.task_metadata_contributor')]
interface WorkflowTaskMetadataContributorInterface
{
	/**
	 * @param list<WorkflowTask> $tasks
	 *
	 * @return array<int, array<string, mixed>> Metadata keyed by integer task ID
	 */
	public function contribute(array $tasks, User $actor): array;
}
