<?php

declare(strict_types=1);

namespace iikiti\Extension\DamEnrichment\Workflow;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Role;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignment;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignmentContext;
use iikiti\CMS\Workflow\Task\WorkflowTaskAssignmentResolverInterface;
use iikiti\Extension\DamEnrichment\Service\DamEnrichmentConfigResolver;

/**
 * Assigns `dam-enrichment-review` inbox tasks to the configured site role
 * (`reviewerRoleKey`, default `ROLE_SITE_MANAGER`). When an asset has no site
 * grants (`$context->site === null`) or is shared across multiple sites, falls
 * back to a direct User assignment who passes {@see DigitalAssetAccessPolicy::canManageAsset()}.
 */
final class DamEnrichmentTaskAssignmentResolver implements WorkflowTaskAssignmentResolverInterface
{
	public const KEY = 'dam_enrichment.reviewer';

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DamEnrichmentConfigResolver $configResolver,
		private readonly DigitalAssetAccessPolicy $accessPolicy,
	) {
	}

	public function getKey(): string
	{
		return self::KEY;
	}

	public function resolve(WorkflowTaskAssignmentContext $context): WorkflowTaskAssignment
	{
		if (null !== $context->site) {
			$config = $this->configResolver->resolve();
			$role = $this->entityManager->getRepository(Role::class)->findOneBy(['value' => $config->reviewerRoleKey]);
			if ($role instanceof Role) {
				return new WorkflowTaskAssignment(role: $role);
			}
		}

		// Site-less or multi-site asset fallback: assign directly to creator (if still authorized) or a global admin.
		if ($context->subject instanceof AbstractDigitalAsset) {
			$creatorId = $context->subject->getCreatorId();
			if ($creatorId > 0) {
				$creator = $this->entityManager->find(User::class, $creatorId);
				if ($creator instanceof User && $this->accessPolicy->canManageAsset($creator, $context->subject)) {
					return new WorkflowTaskAssignment(user: $creator);
				}
			}
		}

		foreach ($this->entityManager->getRepository(User::class)->findBy([], ['id' => 'ASC'], 100) as $candidate) {
			if ($this->accessPolicy->isGlobalAdmin($candidate)) {
				return new WorkflowTaskAssignment(user: $candidate);
			}
		}

		throw new \LogicException('No eligible reviewer role or global admin user could be resolved for the AI DAM enrichment task.');
	}
}
