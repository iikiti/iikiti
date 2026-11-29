<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Workflow\WorkflowInstance;
use iikiti\CMS\Entity\Workflow\WorkflowTask;
use iikiti\CMS\Repository\Content\ContentPublishingStateRepository;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyContext;
use iikiti\CMS\Workflow\Policy\WorkflowPolicyInterface;

/**
 * Base workflow policy (`core.content_publishing`) for all editorial publishing
 * workflows. Enforces subject validity, active-instance binding, policy-allowed
 * definition checks, site scoping, and human-task ownership.
 */
final readonly class ContentPublishingWorkflowPolicy implements WorkflowPolicyInterface
{
	public function __construct(
		private ContentWorkflowSubjectResolver $subjectResolver,
		private ContentWorkflowPolicyResolver $policyResolver,
		private ContentPublishingStateRepository $states,
		private WorkflowAccessPolicy $accessPolicy,
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return ContentPublishingGraphFactory::POLICY_KEY;
	}

	#[\Override]
	public function isAllowed(WorkflowPolicyContext $context): bool
	{
		if ($context->automatic) {
			return true;
		}
		$instance = $context->instance;
		$subject = $context->subject;
		if (!$instance instanceof WorkflowInstance || !$subject instanceof ContentWorkflowSubject) {
			return false;
		}

		$state = $this->states->findByObjectId($subject->objectId);
		if (null !== $state && null !== $state->getActiveWorkflowInstance() && (int) $state->getActiveWorkflowInstance()->getId() !== (int) $instance->getId()) {
			return false;
		}

		$definition = $instance->getDefinitionVersion()->getDefinition();
		if (!$this->policyResolver->isDefinitionAllowedForTarget($definition, $subject->getEffectiveSiteId(), $subject->objectType, $state)) {
			return false;
		}

		$actor = $context->actor;
		if (null === $actor) {
			// System scheduler transitions are only allowed via explicit scheduler-capable guard keys.
			return null !== $context->transition &&
				in_array('core.content_publishing.publish_or_scheduler', $context->transition->getFroms() !== [] ? ($instance->getDefinitionVersion()->getGraph()['transitions'] ?? []) : [], true)
				|| $this->transitionAllowsScheduler($instance, $context->transition?->getName());
		}

		$site = $instance->getSite();
		if (null !== $site && !$this->subjectResolver->isAllowedInSite($subject, $site)) {
			return false;
		}

		if ($this->accessPolicy->isGlobalAdmin($actor)) {
			return true;
		}
		if (null !== $site && $this->accessPolicy->canManageSite($actor, $site)) {
			return true;
		}

		if (null === $context->transition) {
			return $this->subjectResolver->authorizeActor($actor, $subject, 'write');
		}

		// If leaving a humanTask place, require task ownership (or publish permission on the subject).
		$graph = $instance->getDefinitionVersion()->getGraph();
		$placesById = [];
		foreach ($graph['places'] ?? [] as $place) {
			if (is_array($place) && is_string($place['id'] ?? null)) {
				$placesById[$place['id']] = $place['metadata'] ?? [];
			}
		}
		foreach ($context->transition->getFroms() as $fromPlace) {
			if (isset($placesById[$fromPlace]['humanTask'])) {
				if ($this->actorOwnsActiveTask($actor, $instance, $fromPlace)) {
					return true;
				}

				return $this->subjectResolver->authorizeActor($actor, $subject, 'publish');
			}
		}

		return $this->subjectResolver->authorizeActor($actor, $subject, 'write');
	}

	private function transitionAllowsScheduler(WorkflowInstance $instance, ?string $transitionName): bool
	{
		if (null === $transitionName) {
			return false;
		}
		foreach ($instance->getDefinitionVersion()->getGraph()['transitions'] ?? [] as $transition) {
			if (($transition['name'] ?? null) === $transitionName) {
				$guards = $transition['metadata']['guardKeys'] ?? [];

				return is_array($guards) && in_array('core.content_publishing.publish_or_scheduler', $guards, true);
			}
		}

		return false;
	}

	private function actorOwnsActiveTask(\iikiti\CMS\Entity\Object\User $actor, WorkflowInstance $instance, string $place): bool
	{
		$site = $instance->getSite();
		$tasks = $this->entityManager->getRepository(WorkflowTask::class)->findBy([
			'instance' => $instance,
			'placeKey' => $place,
			'status' => ['open', 'claimed'],
		]);
		foreach ($tasks as $task) {
			if ($task->getAssigneeUser()?->getId() === $actor->getId() && 'open' === $task->getStatus()) {
				return true;
			}
			if (null !== $task->getAssigneeRole() && null !== $site && $task->getClaimedBy()?->getId() === $actor->getId() && 'claimed' === $task->getStatus()) {
				return $this->accessPolicy->canActAsSiteRole($actor, $site, (string) $task->getAssigneeRoleKey());
			}
		}

		return false;
	}
}
