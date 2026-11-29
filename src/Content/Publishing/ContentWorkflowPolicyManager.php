<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Content\ContentWorkflowPolicy;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Repository\Content\ContentWorkflowPolicyRepository;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Manages site- and global-level editorial workflow policies (`content_workflow_policies`).
 */
final readonly class ContentWorkflowPolicyManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentWorkflowPolicyRepository $policies,
		private ContentWorkflowPolicyResolver $resolver,
		private ContentPublishingTypeRegistry $types,
		private WorkflowAccessPolicy $accessPolicy,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForSite(User $actor, int $siteId): array
	{
		if (0 === $siteId && !$this->accessPolicy->isGlobalAdmin($actor)) {
			throw new AccessDeniedHttpException('Only global administrators can view global policies.');
		}
		if ($siteId > 0) {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site) {
				throw new NotFoundHttpException('Site not found.');
			}
			if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
				throw new AccessDeniedHttpException('You cannot manage policies for this site.');
			}
		}

		$rows = $this->policies->findForSiteAndGlobal($siteId);

		return array_map(fn (ContentWorkflowPolicy $p): array => $this->serialize($p), $rows);
	}

	/**
	 * @param list<int> $allowedDefinitionIds
	 *
	 * @return array<string,mixed>
	 */
	public function upsert(
		User $actor,
		int $siteId,
		string $objectType,
		int $defaultDefinitionId,
		array $allowedDefinitionIds,
		bool $allowEditorSelection,
	): array {
		$normalizedType = '*' === trim($objectType) ? '*' : $this->types->normalizeTypeAlias($objectType);
		if ('*' !== $normalizedType && !$this->types->has($normalizedType)) {
			throw new BadRequestHttpException(sprintf('Unknown publishable object type "%s".', $objectType));
		}

		$site = null;
		if (0 === $siteId) {
			if (!$this->accessPolicy->isGlobalAdmin($actor)) {
				throw new AccessDeniedHttpException('Only global administrators can update global policies.');
			}
		} else {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site) {
				throw new NotFoundHttpException('Site not found.');
			}
			if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
				throw new AccessDeniedHttpException('You cannot manage policies for this site.');
			}
		}

		$defaultDef = $this->entityManager->find(WorkflowDefinition::class, $defaultDefinitionId);
		if (!$defaultDef instanceof WorkflowDefinition || !$this->resolver->isUsableForSite($defaultDef, $site)) {
			throw new BadRequestHttpException('Default workflow definition is invalid or unavailable for this site.');
		}

		$validAllowed = [(int) $defaultDef->getId()];
		foreach ($allowedDefinitionIds as $id) {
			$intId = (int) $id;
			if ($intId < 1 || in_array($intId, $validAllowed, true)) {
				continue;
			}
			$def = $this->entityManager->find(WorkflowDefinition::class, $intId);
			if ($def instanceof WorkflowDefinition && $this->resolver->isUsableForSite($def, $site)) {
				$validAllowed[] = $intId;
			}
		}

		$policy = $this->policies->findOneBySiteAndType($siteId, $normalizedType);
		if (null === $policy) {
			$policy = new ContentWorkflowPolicy($siteId, $normalizedType, $defaultDef, $validAllowed, $allowEditorSelection, $actor->getId());
			$this->entityManager->persist($policy);
		} else {
			$policy->setDefaultWorkflowDefinition($defaultDef);
			$policy->setAllowedWorkflowDefinitionIds($validAllowed);
			$policy->setAllowEditorSelection($allowEditorSelection);
			$policy->setUpdatedByUserId($actor->getId());
		}

		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Updated editorial workflow policy for site %d type %s', $siteId, $normalizedType),
			action: 'updated_configuration',
			objectType: 'ContentWorkflowPolicy',
			objectId: $policy->getId(),
			details: ['siteId' => $siteId, 'objectType' => $normalizedType, 'defaultDefinitionId' => $defaultDefinitionId],
		);

		return $this->serialize($policy);
	}

	public function delete(User $actor, int $siteId, string $objectType): void
	{
		$normalizedType = '*' === trim($objectType) ? '*' : $this->types->normalizeTypeAlias($objectType);
		if (0 === $siteId && '*' === $normalizedType) {
			throw new BadRequestHttpException('The global default editorial workflow policy cannot be deleted.');
		}
		if (0 === $siteId && !$this->accessPolicy->isGlobalAdmin($actor)) {
			throw new AccessDeniedHttpException('Only global administrators can delete global policies.');
		}
		if ($siteId > 0) {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site || (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site))) {
				throw new AccessDeniedHttpException('You cannot delete policies for this site.');
			}
		}

		$policy = $this->policies->findOneBySiteAndType($siteId, $normalizedType);
		if (null === $policy) {
			throw new NotFoundHttpException('Workflow policy not found.');
		}

		$this->entityManager->remove($policy);
		$this->entityManager->flush();
	}

	/** @return array<string,mixed> */
	public function serialize(ContentWorkflowPolicy $policy): array
	{
		$def = $policy->getDefaultWorkflowDefinition();

		return [
			'id' => $policy->getId(),
			'siteId' => $policy->getSiteId(),
			'objectType' => $policy->getObjectType(),
			'defaultWorkflowDefinitionId' => $def->getId(),
			'defaultWorkflowKey' => $def->getKey(),
			'defaultWorkflowName' => $def->getName(),
			'allowedWorkflowDefinitionIds' => $policy->getAllowedWorkflowDefinitionIds(),
			'allowEditorSelection' => $policy->isAllowEditorSelection(),
			'updatedAt' => $policy->getUpdatedAt()->format(\DateTimeInterface::ATOM),
		];
	}
}
