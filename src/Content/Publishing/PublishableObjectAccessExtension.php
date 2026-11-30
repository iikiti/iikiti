<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use ApiPlatform\Doctrine\Orm\Extension\QueryCollectionExtensionInterface;
use ApiPlatform\Doctrine\Orm\Extension\QueryItemExtensionInterface;
use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use ApiPlatform\Metadata\Operation;
use Doctrine\ORM\QueryBuilder;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Enforces published-state and workflow-state access control on API Platform
 * queries for publishable DbObject resources.
 */
final readonly class PublishableObjectAccessExtension implements QueryCollectionExtensionInterface, QueryItemExtensionInterface
{
	public function __construct(
		private ContentPublishingTypeRegistry $types,
		private PublishedContentContext $publishedContext,
		private PermissionChecker $permissionChecker,
		private WorkflowAccessPolicy $workflowAccess,
		private Security $security,
	) {
	}

	#[\Override]
	public function applyToCollection(
		QueryBuilder $queryBuilder,
		QueryNameGeneratorInterface $queryNameGenerator,
		string $resourceClass,
		?Operation $operation = null,
		array $context = [],
	): void {
		if (!is_subclass_of($resourceClass, DbObject::class) && DbObject::class !== $resourceClass) {
			return;
		}
		if (!$this->isPublishableClass($resourceClass)) {
			return;
		}

		$user = $this->security->getUser();
		$alias = $queryBuilder->getRootAliases()[0] ?? 'o';

		if (!$user instanceof User) {
			$this->applyLiveSql($queryBuilder, $alias);

			return;
		}

		if ($this->workflowAccess->isGlobalAdmin($user) || $this->canWriteResource($user, $resourceClass)) {
			return;
		}

		// Authenticated non-editors: mark context user-scoped so ApiPlatformCacheExtension skips shared caching.
		$this->publishedContext->setUserScoped(true, 'user:'.(string) ($user->getId() ?? '0'));
		$creatorId = $user->getId();
		if (null !== $creatorId) {
			$queryBuilder->andWhere(sprintf('(%1$s.isPublished IS NULL OR (%1$s.isPublished = :_apiPublished AND (%1$s.unpublishAt IS NULL OR %1$s.unpublishAt > :_apiNow)) OR %1$s.creator_id = :_apiCreator)', $alias))
				->setParameter('_apiPublished', true)
				->setParameter('_apiNow', new \DateTimeImmutable('now', new \DateTimeZone('UTC')))
				->setParameter('_apiCreator', $creatorId);
		} else {
			$this->applyLiveSql($queryBuilder, $alias);
		}
	}

	#[\Override]
	public function applyToItem(
		QueryBuilder $queryBuilder,
		QueryNameGeneratorInterface $queryNameGenerator,
		string $resourceClass,
		array $identifiers,
		?Operation $operation = null,
		array $context = [],
	): void {
		if (!is_subclass_of($resourceClass, DbObject::class) && DbObject::class !== $resourceClass) {
			return;
		}
		if (!$this->isPublishableClass($resourceClass)) {
			return;
		}

		$user = $this->security->getUser();
		if (!$user instanceof User) {
			$this->applyLiveSql($queryBuilder, $queryBuilder->getRootAliases()[0] ?? 'o');

			return;
		}

		if (!$this->workflowAccess->isGlobalAdmin($user) && !$this->canWriteResource($user, $resourceClass)) {
			$this->publishedContext->setUserScoped(true, 'user:'.(string) ($user->getId() ?? '0'));
		}
	}

	private function applyLiveSql(QueryBuilder $qb, string $alias): void
	{
		$qb->andWhere(sprintf('(%1$s.isPublished IS NULL OR (%1$s.isPublished = :_apiPublished AND (%1$s.unpublishAt IS NULL OR %1$s.unpublishAt > :_apiNow)))', $alias))
			->setParameter('_apiPublished', true)
			->setParameter('_apiNow', new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
	}

	private function isPublishableClass(string $resourceClass): bool
	{
		foreach ($this->types->all() as $typeDef) {
			if ($typeDef->entityClass === $resourceClass) {
				return true;
			}
		}

		return DbObject::class === $resourceClass;
	}

	private function canWriteResource(User $user, string $resourceClass): bool
	{
		foreach ($this->types->all() as $typeDef) {
			if ($typeDef->entityClass === $resourceClass) {
				return $this->permissionChecker->canAccess($user, $typeDef->permissionObjectType, 'write');
			}
		}

		return false;
	}
}
