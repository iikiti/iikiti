<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignment;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignmentContext;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignmentResolverInterface;

final readonly class ContentStalenessTaskAssignmentResolver implements WorkflowTaskAssignmentResolverInterface
{
	public const KEY = 'content_health.staleness_reviewer';

	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function resolve(WorkflowTaskAssignmentContext $context): WorkflowTaskAssignment
	{
		$ctx = $context->instance->getContext();
		$assigneeUserId = isset($ctx['assigneeUserId']) && is_numeric($ctx['assigneeUserId']) ? (int) $ctx['assigneeUserId'] : null;
		if (null !== $assigneeUserId && $assigneeUserId > 0) {
			$user = $this->entityManager->find(User::class, $assigneeUserId);
			$siteId = null !== $context->site && null !== $context->site->getId() ? (int) $context->site->getId() : null;
			if ($user instanceof User && (null === $siteId || [] !== $user->getRegistrationRoles($siteId))) {
				return new WorkflowTaskAssignment(user: $user);
			}
		}

		$roleKey = is_string($ctx['assigneeRoleKey'] ?? null) && '' !== trim($ctx['assigneeRoleKey']) ?
			strtoupper(trim($ctx['assigneeRoleKey'])) :
			'ROLE_EDITOR';

		if (null !== $context->site) {
			$role = $this->entityManager->getRepository(Role::class)->findOneBy(['value' => $roleKey]);
			if ($role instanceof Role) {
				return new WorkflowTaskAssignment(role: $role);
			}
		}

		$fallbackRole = $this->entityManager->getRepository(Role::class)->findOneBy(['value' => 'ROLE_EDITOR']);
		if ($fallbackRole instanceof Role && null !== $context->site) {
			return new WorkflowTaskAssignment(role: $fallbackRole);
		}

		return new WorkflowTaskAssignment();
	}
}
