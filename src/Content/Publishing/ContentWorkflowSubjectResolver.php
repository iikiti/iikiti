<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\Template;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\UnknownDbObject;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Service\DigitalAssetAccessPolicy;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use iikiti\CMS\Workflow\Subject\WorkflowSubjectResolverInterface;

final readonly class ContentWorkflowSubjectResolver implements WorkflowSubjectResolverInterface
{
	public const KEY = 'content_target';

	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentPublishingTypeRegistry $types,
		private RevisionTargetRegistry $revisionTargets,
		private WorkflowAccessPolicy $accessPolicy,
		private PermissionChecker $permissionChecker,
		private ?DigitalAssetAccessPolicy $assetAccessPolicy = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function resolve(string $subjectId): ?object
	{
		$parts = explode(':', $subjectId, 2);
		if (2 !== count($parts) || '' === $parts[0] || !ctype_digit($parts[1]) || (int) $parts[1] < 1) {
			return null;
		}

		$rawType = $this->types->normalizeTypeAlias($parts[0]);
		$id = (int) $parts[1];
		$typeDef = $this->types->get($rawType);
		if (null === $typeDef) {
			return null;
		}

		if ('site_home' === $rawType) {
			$repo = $this->entityManager->getRepository(Site::class);
			$object = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false, 'cache' => false]);
			if (!$object instanceof Site) {
				return null;
			}
			$revisionTarget = $this->revisionTargets->get('site_home');

			return new ContentWorkflowSubject('site_home', $id, $object, $typeDef, $revisionTarget);
		}

		$class = $typeDef->entityClass ?? DbObject::class;
		/** @var ObjectRepository<DbObject> $repo */
		$repo = $this->entityManager->getRepository($class);
		$object = $repo->find($id, null, null, ['filterBySite' => false, 'filterByPublished' => false, 'cache' => false]);
		if (!$object instanceof DbObject || $object instanceof UnknownDbObject) {
			return null;
		}

		$revisionType = match (true) {
			'template' === $rawType || $object instanceof Template => 'template',
			'reusableblock' === $rawType || $object instanceof ReusableBlock => 'reusable_block',
			null !== $this->revisionTargets->get($rawType) => $rawType,
			null !== $this->revisionTargets->get('object') && in_array($rawType, ['page', 'object'], true) => 'object',
			default => null,
		};
		$revisionTarget = null !== $revisionType ? $this->revisionTargets->get($revisionType) : null;

		return new ContentWorkflowSubject($typeDef->objectType, $id, $object, $typeDef, $revisionTarget);
	}

	#[\Override]
	public function isAllowedInSite(object $subject, Site $site): bool
	{
		if (!$subject instanceof ContentWorkflowSubject) {
			return false;
		}

		$siteId = $site->getId();
		if (null === $siteId) {
			return false;
		}

		if ('site_home' === $subject->objectType) {
			return $subject->objectId === (int) $siteId;
		}
		if ($subject->object instanceof AbstractDigitalAsset) {
			return $subject->object->grantsAccessTo($site);
		}

		$objectSiteId = (int) $subject->object->getSiteId();
		if (0 === $objectSiteId && in_array($subject->objectType, ['template', 'reusableblock'], true)) {
			return true;
		}

		return $objectSiteId === (int) $siteId;
	}

	/** @param 'read'|'write'|'publish' $action */
	public function authorizeActor(User $actor, ContentWorkflowSubject $subject, string $action): bool
	{
		if ($this->accessPolicy->isGlobalAdmin($actor)) {
			return true;
		}

		if ($subject->object instanceof AbstractDigitalAsset) {
			return null !== $this->assetAccessPolicy && $this->assetAccessPolicy->canManageAsset($actor, $subject->object);
		}

		if (0 === (int) $subject->object->getSiteId() && 'site_home' !== $subject->objectType) {
			return false;
		}

		if (null !== $subject->revisionTarget) {
			return $subject->revisionTarget->authorize($actor, $subject->object, $action);
		}

		return $this->permissionChecker->canAccess(
			$actor,
			$subject->typeDefinition->permissionObjectType,
			$action,
			$subject->object,
		);
	}
}
