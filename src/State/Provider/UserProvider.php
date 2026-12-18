<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Api\SortParamParser;
use iikiti\CMS\ApiResource\UserResource;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Provides user data for the admin UI with server-side pagination and multi-column sorting.
 *
 * @implements ProviderInterface<UserResource|TraversablePaginator<UserResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class UserProvider implements ProviderInterface
{
	private const array SORT_ALLOWLIST = [
		'id' => 'o.id',
		'username' => "LOWER(p_user.value #>> '{}')",
		'lastLoginAt' => "p_login.value #>> '{}'",
		'createdDate' => 'o.created_date',
	];

	public function __construct(
		private UserRepository $userRepository,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
		private ?Security $security = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?EntityManagerInterface $entityManager = null,
		private ?DatabaseTableNameResolver $tableNames = null,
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

		$filters = is_array($context['filters'] ?? null) ? $context['filters'] : [];
		$page = max(1, (int) ($filters['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($filters['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		$sorts = SortParamParser::parse(
			$filters['sort'] ?? null,
			self::SORT_ALLOWLIST,
			[['field' => 'id', 'column' => 'o.id', 'direction' => 'ASC']],
			['field' => 'id', 'column' => 'o.id', 'direction' => 'ASC'],
		);

		if (null !== $this->entityManager) {
			[$results, $total] = $this->fetchSortedUsers($this->entityManager, $enforcedSiteId, $sorts, $itemsPerPage, $offset);
		} else {
			if (null !== $enforcedSiteId) {
				throw new AccessDeniedHttpException('Entity manager is required for site-scoped user queries.');
			}
			$qb = $this->userRepository->createQueryBuilder('u');
			$qb->orderBy('u.id', \SortDirection::Ascending)->
				setMaxResults($itemsPerPage)->
				setFirstResult($offset);

			/** @var list<User> $results */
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

	/**
	 * Selects sorted user IDs via DBAL (extracting PostgreSQL JSON properties with `#>> '{}'`
	 * and `NULLS LAST`), then batch-loads entities and restores exact SQL sort order in PHP.
	 *
	 * @param list<array{field: string, column: string, direction: 'ASC'|'DESC'}> $sorts
	 *
	 * @return array{0: list<User>, 1: int}
	 */
	private function fetchSortedUsers(EntityManagerInterface $entityManager, ?int $enforcedSiteId, array $sorts, int $itemsPerPage, int $offset): array
	{
		$conn = $entityManager->getConnection();
		$lookupTable = $this->tableNames?->resolve('object_lookup') ?? 'object_lookup';
		$propsTable = $this->tableNames?->resolve('object_properties') ?? 'object_properties';

		$joins = [];
		$where = ["o.type = 'user'"];
		$params = [];

		if (null !== $enforcedSiteId) {
			$joins[] = sprintf("INNER JOIN %s p_roles ON p_roles.object_id = o.id AND p_roles.name = 'roles'", $propsTable);
			$where[] = 'CAST(p_roles.value AS TEXT) LIKE :pattern';
			$params['pattern'] = '%"'.$enforcedSiteId.'":%';
		}

		$needsUsername = false;
		$needsLastLogin = false;
		$orderClauses = [];
		foreach ($sorts as $sort) {
			if ('username' === $sort['field']) {
				$needsUsername = true;
			}
			if ('lastLoginAt' === $sort['field']) {
				$needsLastLogin = true;
			}
			$nullsClause = in_array($sort['field'], ['username', 'lastLoginAt'], true) ? ' NULLS LAST' : '';
			$orderClauses[] = sprintf('%s %s%s', $sort['column'], $sort['direction'], $nullsClause);
		}

		$countSql = sprintf(
			'SELECT COUNT(DISTINCT o.id) FROM %s o %s WHERE %s',
			$lookupTable,
			implode(' ', $joins),
			implode(' AND ', $where),
		);
		$total = (int) $conn->fetchOne($countSql, $params);
		if (0 === $total) {
			return [[], 0];
		}

		if ($needsUsername) {
			$joins[] = sprintf(
				"LEFT JOIN LATERAL (SELECT value FROM %s WHERE object_id = o.id AND name = 'username' ORDER BY id DESC LIMIT 1) p_user ON TRUE",
				$propsTable,
			);
		}
		if ($needsLastLogin) {
			$joins[] = sprintf(
				"LEFT JOIN LATERAL (SELECT value FROM %s WHERE object_id = o.id AND name = 'last_login_at' ORDER BY id DESC LIMIT 1) p_login ON TRUE",
				$propsTable,
			);
		}

		$idSql = sprintf(
			'SELECT o.id FROM %s o %s WHERE %s ORDER BY %s LIMIT :limit OFFSET :offset',
			$lookupTable,
			implode(' ', $joins),
			implode(' AND ', $where),
			implode(', ', $orderClauses),
		);

		$idParams = $params;
		$idParams['limit'] = $itemsPerPage;
		$idParams['offset'] = $offset;
		$idTypes = [
			'limit' => ParameterType::INTEGER,
			'offset' => ParameterType::INTEGER,
		];

		/** @var list<int|string> $rawIds */
		$rawIds = $conn->fetchFirstColumn($idSql, $idParams, $idTypes);
		$ids = array_values(array_unique(array_map(static fn (int|string $id): int => (int) $id, $rawIds)));
		if ([] === $ids) {
			return [[], $total];
		}

		$loaded = $this->userRepository->findBy(['id' => $ids]);
		$byId = [];
		foreach ($loaded as $user) {
			$uid = $user->getId();
			if (null !== $uid) {
				$byId[(int) $uid] = $user;
			}
		}

		$ordered = [];
		foreach ($ids as $id) {
			if (isset($byId[$id])) {
				$ordered[] = $byId[$id];
			}
		}

		return [$ordered, $total];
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
