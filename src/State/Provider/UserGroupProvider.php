<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\UserGroupResource;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserGroupRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides user group data for the admin UI with site-scoping and live member counts.
 *
 * @implements ProviderInterface<UserGroupResource|TraversablePaginator<UserGroupResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class UserGroupProvider implements ProviderInterface
{
	public function __construct(
		private UserGroupRepository $userGroupRepository,
		private ?UserGroupMembershipService $membershipService = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?Security $security = null,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$isGlobalAdmin = $this->isCurrentUserGlobalAdmin();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;

		$groupId = $uriVariables['id'] ?? null;

		if (null !== $groupId) {
			$group = $this->userGroupRepository->find($groupId, null, null, ['filterBySite' => false]);
			if (!$group instanceof UserGroup) {
				return null;
			}
			$groupSiteId = (int) $group->getSiteId();
			if (!$isGlobalAdmin && 0 !== $groupSiteId && $groupSiteId !== $currentSiteId) {
				throw new AccessDeniedHttpException('User group belongs to another site.');
			}

			$id = $group->getId();
			$counts = null !== $id && null !== $this->membershipService ?
				$this->membershipService->getMemberCountsForGroups([(int) $id]) :
				[];

			return UserGroupResource::fromEntity($group, null !== $id ? ($counts[(int) $id] ?? 0) : 0);
		}

		$page = max(1, (int) ($context['filters']['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($context['filters']['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		$qb = $this->userGroupRepository->createQueryBuilder('g');
		$countQb = $this->userGroupRepository->createQueryBuilder('g')->select('COUNT(g.id)');

		if (!$isGlobalAdmin) {
			$qb->andWhere('g.site IN (:allowedSiteIds)')->
				setParameter('allowedSiteIds', array_values(array_unique([0, $currentSiteId])));
			$countQb->andWhere('g.site IN (:allowedSiteIds)')->
				setParameter('allowedSiteIds', array_values(array_unique([0, $currentSiteId])));
		}

		$qb->orderBy('g.id', \SortDirection::Ascending)->
			setMaxResults($itemsPerPage)->
			setFirstResult($offset);

		/** @var list<UserGroup> $results */
		$results = $qb->getQuery()->getResult();
		$total = (int) $countQb->getQuery()->getSingleScalarResult();

		$groupIds = array_values(array_filter(
			array_map(static fn (UserGroup $g): ?int => null !== $g->getId() ? (int) $g->getId() : null, $results),
			static fn (?int $id): bool => null !== $id,
		));
		$counts = null !== $this->membershipService ?
			$this->membershipService->getMemberCountsForGroups($groupIds) :
			[];

		$items = array_map(
			static fn (UserGroup $group): UserGroupResource => UserGroupResource::fromEntity(
				$group,
				null !== $group->getId() ? ($counts[(int) $group->getId()] ?? 0) : 0,
			),
			$results,
		);

		return new TraversablePaginator(
			new \ArrayIterator($items),
			(float) $page,
			(float) $itemsPerPage,
			(float) $total,
		);
	}

	private function isCurrentUserGlobalAdmin(): bool
	{
		$user = $this->security?->getUser();

		return $user instanceof User && true === $this->siteAccessPolicy?->isGlobalAdmin($user);
	}
}
