<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Task;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Workflow\Event\WorkflowTaskAssignedEvent;
use iikiti\CMS\Workflow\Graph\WorkflowGraph;
use iikiti\CMS\Workflow\Graph\WorkflowGraphCompiler;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Runtime\WorkflowTransitionResult;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class WorkflowTaskSynchronizer
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly WorkflowGraphCompiler $graphCompiler,
		private readonly WorkflowTaskAssignmentRegistry $assignmentResolvers,
		private readonly WorkflowAccessPolicy $accessPolicy,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
	) {
	}

	public function hasAssignmentResolver(string $key): bool
	{
		return null !== $this->assignmentResolvers->get($key);
	}

	public function createInitialTasks(WorkflowInstance $instance, ?User $actor = null, ?object $subject = null): int
	{
		$graph = $this->graph($instance);
		$count = 0;
		foreach ($instance->getMarking() as $place => $tokens) {
			if (!$this->isHumanTask($graph, $place)) {
				continue;
			}
			for ($tokenIndex = 0; $tokenIndex < $tokens; ++$tokenIndex) {
				$this->createTask($instance, $graph, $place, $tokenIndex, $actor, $subject);
				++$count;
			}
		}

		return $count;
	}

	public function synchronize(WorkflowInstance $instance, WorkflowTransitionResult $result, ?User $actor = null, ?object $subject = null): int
	{
		$graph = $this->graph($instance);
		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy(['instance' => $instance]);
		$nextTokenIndexes = [];
		foreach ($tasks as $task) {
			$place = $task->getPlaceKey();
			$nextTokenIndexes[$place] = max($nextTokenIndexes[$place] ?? 0, $task->getTokenIndex() + 1);
		}

		$created = 0;
		foreach ($result->transitions as $transition) {
			$isBackward = in_array($transition->metadata['navigation'] ?? 'forward', ['back', 'abort', 'cancel'], true);
			foreach (array_count_values($transition->from) as $place => $tokenCount) {
				// Clean up supplemental tasks attached to this place before checking
				// whether the place itself owns a primary human task.
				foreach ($tasks as $task) {
					if ($task->getParentPlaceKey() !== $place || !in_array($task->getStatus(), ['open', 'claimed'], true)) {
						continue;
					}
					if ($isBackward) {
						$task->cancel();
					} else {
						$task->complete();
					}
				}

				if (!$this->isHumanTask($graph, $place)) {
					continue;
				}
				$remaining = $tokenCount;
				foreach ($tasks as $task) {
					if ($task->getPlaceKey() !== $place || $task->isSupplemental() || !in_array($task->getStatus(), ['open', 'claimed'], true)) {
						continue;
					}
					$task->complete();
					--$remaining;
					if (0 === $remaining) {
						break;
					}
				}
				if ($remaining > 0) {
					throw new \LogicException(sprintf('Workflow instance is missing %d active task(s) for place "%s".', $remaining, $place));
				}
			}

			foreach (array_count_values($transition->to) as $place => $tokenCount) {
				if (!$this->isHumanTask($graph, $place)) {
					continue;
				}
				for ($token = 0; $token < $tokenCount; ++$token) {
					$tokenIndex = $nextTokenIndexes[$place] ?? 0;
					$nextTokenIndexes[$place] = $tokenIndex + 1;
					$task = $this->createTask($instance, $graph, $place, $tokenIndex, $actor, $subject);
					$tasks[] = $task;
					++$created;
				}
			}
		}

		return $created;
	}

	/**
	 * Creates or returns an idempotent user-assigned supplemental task tied to an
	 * active parent place (e.g., an editorial review @mention during `in_review`).
	 */
	public function syncSupplementalTask(
		WorkflowInstance $instance,
		string $parentPlaceKey,
		string $taskPlaceKey,
		string $sourceKey,
		User $assignee,
		string $label,
	): WorkflowTask {
		if ('active' !== $instance->getExecutionState()) {
			throw new \LogicException('Supplemental workflow tasks can only be synced for active workflow instances.');
		}
		if (($instance->getMarking()[$parentPlaceKey] ?? 0) <= 0) {
			throw new \LogicException(sprintf('Workflow instance is not currently in parent place "%s".', $parentPlaceKey));
		}
		$site = $instance->getSite();
		if (null !== $site && !$this->accessPolicy->isGlobalAdmin($assignee) && !$assignee->registeredToSite($site->getId())) {
			throw new \InvalidArgumentException('Workflow task user is not registered to the workflow site.');
		}

		$repository = $this->entityManager->getRepository(WorkflowTask::class);
		$existing = $repository->findOneBy([
			'instance' => $instance,
			'sourceKey' => $sourceKey,
			'status' => ['open', 'claimed'],
		]);
		if ($existing instanceof WorkflowTask) {
			return $existing;
		}

		$existingPlaceTasks = $repository->findBy([
			'instance' => $instance,
			'placeKey' => $taskPlaceKey,
		]);
		$nextTokenIndex = 0;
		foreach ($existingPlaceTasks as $placeTask) {
			$nextTokenIndex = max($nextTokenIndex, $placeTask->getTokenIndex() + 1);
		}

		$task = new WorkflowTask(
			$instance,
			$taskPlaceKey,
			$nextTokenIndex,
			$label,
			$site,
			$assignee,
			null,
			$parentPlaceKey,
			$sourceKey,
		);

		$instanceId = $instance->getId();
		$assigneeId = $assignee->getId();
		if (null !== $instanceId && null !== $assigneeId) {
			// Use DBAL INSERT ... ON CONFLICT DO NOTHING so concurrent duplicates
			// never trigger an ORM flush() exception that permanently closes the EntityManager.
			$conn = $this->entityManager->getConnection();
			$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
			$inserted = $conn->executeStatement(
				"INSERT INTO workflow_tasks (instance_id, site_id, place_key, parent_place_key, source_key, token_index, assignee_user_id, assignee_role_id, claimed_by_user_id, status, label, lock_version, created_at, updated_at)
				 VALUES (:instanceId, :siteId, :placeKey, :parentPlaceKey, :sourceKey, :tokenIndex, :assigneeUserId, NULL, NULL, 'open', :label, 1, :now, :now)
				 ON CONFLICT (instance_id, source_key) WHERE source_key IS NOT NULL AND status IN ('open', 'claimed') DO NOTHING",
				[
					'instanceId' => (int) $instanceId,
					'siteId' => null !== $site && null !== $site->getId() ? (int) $site->getId() : null,
					'placeKey' => $taskPlaceKey,
					'parentPlaceKey' => $parentPlaceKey,
					'sourceKey' => $sourceKey,
					'tokenIndex' => $nextTokenIndex,
					'assigneeUserId' => (int) $assigneeId,
					'label' => $task->getLabel(),
					'now' => $now,
				],
			);

			$synced = $repository->findOneBy([
				'instance' => $instance,
				'sourceKey' => $sourceKey,
				'status' => ['open', 'claimed'],
			]);
			if ($synced instanceof WorkflowTask) {
				if ($inserted > 0 && !str_starts_with($sourceKey, 'editorial_comment:')) {
					$this->eventDispatcher?->dispatch(new WorkflowTaskAssignedEvent($synced, null, $instance->getDefinitionVersion()->getDefinition()->getKey()));
				}

				return $synced;
			}
		}

		// Unit-test path for unpersisted in-memory instances without DB IDs.
		$this->entityManager->persist($task);
		$this->entityManager->flush();

		return $task;
	}

	/**
	 * Marks all open/claimed supplemental tasks on an instance matching the given
	 * source key prefix as completed.
	 */
	public function completeSupplementalTasksByPrefix(WorkflowInstance $instance, string $sourceKeyPrefix): int
	{
		if ('' === $sourceKeyPrefix) {
			return 0;
		}
		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'instance' => $instance,
			'status' => ['open', 'claimed'],
		]);
		$completed = 0;
		foreach ($tasks as $task) {
			$sourceKey = $task->getSourceKey();
			if (null === $sourceKey || !str_starts_with($sourceKey, $sourceKeyPrefix)) {
				continue;
			}
			$task->complete();
			++$completed;
		}

		return $completed;
	}

	private function graph(WorkflowInstance $instance): WorkflowGraph
	{
		return $this->graphCompiler->compile($instance->getDefinitionVersion()->getGraph());
	}

	private function isHumanTask(WorkflowGraph $graph, string $place): bool
	{
		return is_array($graph->placeMetadata($place)['humanTask'] ?? null);
	}

	private function createTask(
		WorkflowInstance $instance,
		WorkflowGraph $graph,
		string $place,
		int $tokenIndex,
		?User $actor,
		?object $subject,
	): WorkflowTask {
		$metadata = $graph->placeMetadata($place);
		$humanTask = $metadata['humanTask'];
		$context = new WorkflowTaskAssignmentContext($instance, $place, $metadata, $instance->getSite(), $actor, $subject);
		$assignmentKey = $humanTask['assignmentKey'] ?? null;
		if (is_string($assignmentKey)) {
			$resolver = $this->assignmentResolvers->get($assignmentKey);
			if (null === $resolver) {
				throw new \LogicException(sprintf('Workflow task assignment resolver "%s" is not registered.', $assignmentKey));
			}
			$assignment = $resolver->resolve($context);
		} elseif (isset($humanTask['userId'])) {
			$user = $this->entityManager->find(User::class, $humanTask['userId']);
			if (!$user instanceof User) {
				throw new \InvalidArgumentException(sprintf('Workflow task user "%s" does not exist.', (string) $humanTask['userId']));
			}
			$assignment = new WorkflowTaskAssignment(user: $user);
		} else {
			$roleKey = $humanTask['roleKey'] ?? null;
			$role = is_string($roleKey) ? $this->entityManager->getRepository(Role::class)->findOneBy(['value' => $roleKey]) : null;
			if (!$role instanceof Role) {
				throw new \InvalidArgumentException(sprintf('Workflow task role "%s" does not exist.', is_string($roleKey) ? $roleKey : ''));
			}
			$assignment = new WorkflowTaskAssignment(role: $role);
		}
		if (null !== $assignment->user && null !== $instance->getSite() && !$this->accessPolicy->isGlobalAdmin($assignment->user) && !$assignment->user->registeredToSite($instance->getSite()->getId())) {
			throw new \InvalidArgumentException('Workflow task user is not registered to the workflow site.');
		}

		$label = $humanTask['label'] ?? $metadata['label'] ?? $place;
		if (!is_string($label)) {
			throw new \LogicException(sprintf('Workflow task label for place "%s" is invalid.', $place));
		}
		$task = new WorkflowTask(
			$instance,
			$place,
			$tokenIndex,
			$label,
			$instance->getSite(),
			$assignment->user,
			$assignment->role,
		);
		$this->entityManager->persist($task);
		$actorId = null !== $actor && null !== $actor->getId() ? (int) $actor->getId() : null;
		$this->eventDispatcher?->dispatch(new WorkflowTaskAssignedEvent($task, $actorId, $instance->getDefinitionVersion()->getDefinition()->getKey()));

		return $task;
	}
}
