<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\SiteGroupResource;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides site group data for the admin UI.
 *
 * @implements ProviderInterface<SiteGroupResource|TraversablePaginator<SiteGroupResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class SiteGroupProvider implements ProviderInterface
{
	public function __construct(
		private SiteGroupRepository $siteGroupRepository,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators can view site groups.');
		}
		$groupId = $uriVariables['id'] ?? null;

		if (null !== $groupId) {
			$group = $this->siteGroupRepository->find($groupId);

			return null === $group ? null : SiteGroupResource::fromEntity($group);
		}

		$page = max(1, (int) ($context['filters']['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($context['filters']['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		$qb = $this->siteGroupRepository->createQueryBuilder('g');
		$qb->orderBy('g.id', \SortDirection::Ascending)->
			setMaxResults($itemsPerPage)->
			setFirstResult($offset);

		$results = $qb->getQuery()->getResult();
		$total = $this->siteGroupRepository->count([]);

		$items = array_map(
			static fn (SiteGroup $group): SiteGroupResource => SiteGroupResource::fromEntity($group),
			$results,
		);

		return new TraversablePaginator(
			new \ArrayIterator($items),
			(float) $page,
			(float) $itemsPerPage,
			(float) $total,
		);
	}
}
