<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\ApiResource\UserResource;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides user data for the admin UI.
 *
 * @implements ProviderInterface<UserResource|TraversablePaginator<UserResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class UserProvider implements ProviderInterface
{
	public function __construct(
		private UserRepository $userRepository,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?EntityManagerInterface $entityManager = null,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$enforcedSiteId = $this->resolveEnforcedSiteId();
		$userId = $uriVariables['id'] ?? null;

		if (null !== $userId) {
			$user = $this->userRepository->find($userId);
			if (null === $user) {
				return null;
			}
			if (null !== $enforcedSiteId && !$user->registeredToSite($enforcedSiteId)) {
				return null;
			}

			return UserResource::fromEntity($user);
		}

		$page = max(1, (int) ($context['filters']['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($context['filters']['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		if (null !== $enforcedSiteId && null !== $this->entityManager) {
			$conn = $this->entityManager->getConnection();
			$siteKeyPattern = '%"'.$enforcedSiteId.'":%';
			$total = (int) $conn->fetchOne(
				"SELECT COUNT(DISTINCT p.object_id) FROM object_properties p INNER JOIN object_lookup o ON o.id = p.object_id WHERE o.type = 'user' AND p.name = 'roles' AND CAST(p.value AS TEXT) LIKE :pattern",
				['pattern' => $siteKeyPattern],
			);
			/** @var list<int|string> $rawIds */
			$rawIds = $conn->fetchFirstColumn(
				"SELECT DISTINCT p.object_id FROM object_properties p INNER JOIN object_lookup o ON o.id = p.object_id WHERE o.type = 'user' AND p.name = 'roles' AND CAST(p.value AS TEXT) LIKE :pattern ORDER BY p.object_id ASC LIMIT :limit OFFSET :offset",
				['pattern' => $siteKeyPattern, 'limit' => $itemsPerPage, 'offset' => $offset],
				['limit' => \Doctrine\DBAL\ParameterType::INTEGER, 'offset' => \Doctrine\DBAL\ParameterType::INTEGER],
			);
			$ids = array_map(static fn (int|string $id): int => (int) $id, $rawIds);
			$results = [] === $ids ? [] : $this->userRepository->findBy(['id' => $ids], ['id' => 'ASC']);
		} else {
			$qb = $this->userRepository->createQueryBuilder('u');
			$qb->orderBy('u.id', 'ASC')->
				setMaxResults($itemsPerPage)->
				setFirstResult($offset);

			$results = $qb->getQuery()->getResult();
			$total = $this->userRepository->count([]);
		}

		$items = array_map(static fn (User $user): UserResource => UserResource::fromEntity($user), $results);

		return new TraversablePaginator(
			new \ArrayIterator($items),
			(float) $page,
			(float) $itemsPerPage,
			(float) $total,
		);
	}

	private function resolveEnforcedSiteId(): ?int
	{
		$user = $this->security?->getUser();
		if (!$user instanceof User || null === $this->siteAccessPolicy) {
			throw new AccessDeniedHttpException('Authentication and site access policy are required to view users.');
		}
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return null;
		}
		if (!SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required to view users.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || (int) $siteId <= 0 || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw new AccessDeniedHttpException('You do not have permission to view users for this site.');
		}

		return (int) $siteId;
	}
}
