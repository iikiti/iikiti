<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\ApiResource\AuditLogResource;
use iikiti\CMS\Audit\AuditLogFilter;
use iikiti\CMS\Entity\AuditLogEntry;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\AuditLogEntryRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Provides filtered, tenant-isolated audit log entries for the admin UI.
 *
 * @implements ProviderInterface<AuditLogResource|TraversablePaginator<AuditLogResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
readonly class AuditLogProvider implements ProviderInterface
{
	public function __construct(
		private AuditLogEntryRepository $auditLogRepository,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
		private ?Security $security = null,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
	) {
	}

	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
	{
		$filters = $context['filters'] ?? [];
		$page = max(1, (int) ($filters['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($filters['itemsPerPage'] ?? $this->pageSize)));
		$offset = ($page - 1) * $itemsPerPage;

		$enforcedSiteId = $this->resolveEnforcedSiteId();
		try {
			$filter = AuditLogFilter::fromArray($filters, $enforcedSiteId);
		} catch (\InvalidArgumentException $e) {
			throw new BadRequestHttpException($e->getMessage(), $e);
		}

		$qb = $this->auditLogRepository->createQueryBuilder('l')->andWhere('l.parent IS NULL');
		$countQb = $this->auditLogRepository->createQueryBuilder('l')->select('COUNT(l.id)')->andWhere('l.parent IS NULL');

		foreach ([$qb, $countQb] as $builder) {
			if (null !== $filter->siteId) {
				$builder->andWhere('l.siteId = :siteId')->setParameter('siteId', $filter->siteId);
			}
			if (null !== $filter->from) {
				$builder->andWhere('l.createdAt >= :fromDate')->setParameter('fromDate', $filter->from);
			}
			if (null !== $filter->to) {
				$builder->andWhere('l.createdAt <= :toDate')->setParameter('toDate', $filter->to);
			}
			if (null !== $filter->actorType) {
				$builder->andWhere('l.actorType = :actorType')->setParameter('actorType', $filter->actorType);
			}
			if (null !== $filter->action || null !== $filter->objectType || null !== $filter->objectId) {
				$parentParts = [];
				$subParts = ['sub.parent = l'];
				if (null !== $filter->action) {
					$parentParts[] = 'l.action = :action';
					$subParts[] = 'sub.action = :action';
					$builder->setParameter('action', $filter->action);
				}
				if (null !== $filter->objectType) {
					$parentParts[] = 'l.objectType = :objectType';
					$subParts[] = 'sub.objectType = :objectType';
					$builder->setParameter('objectType', $filter->objectType);
				}
				if (null !== $filter->objectId) {
					$parentParts[] = 'l.objectId = :objectId';
					$subParts[] = 'sub.objectId = :objectId';
					$builder->setParameter('objectId', $filter->objectId);
				}

				$parentExpr = '('.implode(' AND ', $parentParts).')';
				if ($filter->includeSubEvents) {
					$subExpr = sprintf(
						'EXISTS (SELECT 1 FROM %s sub WHERE %s)',
						AuditLogEntry::class,
						implode(' AND ', $subParts),
					);
					$builder->andWhere(sprintf('(%s OR %s)', $parentExpr, $subExpr));
				} else {
					$builder->andWhere($parentExpr);
				}
			}
			if (null !== $filter->actorId) {
				$builder->andWhere('l.userId = :userId')->setParameter('userId', $filter->actorId);
			}
			if (null !== $filter->ipAddress) {
				$builder->andWhere('l.ipAddress = :ipAddress')->setParameter('ipAddress', $filter->ipAddress);
			}
			if (null !== $filter->search) {
				$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($filter->search));
				$builder->andWhere('(LOWER(COALESCE(l.summary, \'\')) LIKE :search OR LOWER(COALESCE(l.usernameSnapshot, \'\')) LIKE :search)')->
					setParameter('search', '%'.$escaped.'%');
			}
		}

		$qb->orderBy('l.createdAt', 'DESC')->
			addOrderBy('l.id', 'DESC')->
			setMaxResults($itemsPerPage)->
			setFirstResult($offset);

		/** @var list<AuditLogEntry> $results */
		$results = $qb->getQuery()->getResult();
		$total = (int) $countQb->getQuery()->getSingleScalarResult();

		$items = array_map(
			static fn (AuditLogEntry $entry): AuditLogResource => AuditLogResource::fromEntity($entry, true),
			$results,
		);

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
		if ($user instanceof User && true === $this->siteAccessPolicy?->isGlobalAdmin($user)) {
			return null;
		}
		if (!$user instanceof User || !SiteRegistry::hasCurrent()) {
			throw new AccessDeniedHttpException('Site context is required to view audit logs.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = $site->getId();
		if (null === $siteId || (int) $siteId <= 0 || true !== $this->siteAccessPolicy?->canManageSite($user, $site, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			throw new AccessDeniedHttpException('You do not have permission to view audit logs for this site.');
		}

		return (int) $siteId;
	}
}
