<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\TraversablePaginator;
use ApiPlatform\State\ProviderInterface;
use iikiti\CMS\Api\SortParamParser;
use iikiti\CMS\ApiResource\FirewallVisitorResource;
use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use iikiti\CMS\Security\Firewall\Admin\FirewallSiteScope;
use iikiti\CMS\Security\Firewall\FirewallAdminScopeGuard;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Provides paginated, multi-sortable visitor IP records for the Firewall admin UI.
 *
 * @implements ProviderInterface<TraversablePaginator<FirewallVisitorResource>>
 */
#[AutoconfigureTag('api_platform.state_provider')]
final readonly class FirewallVisitorProvider implements ProviderInterface
{
	private const array SORT_ALLOWLIST = [
		'id' => 'v.id',
		'siteId' => 'v.siteId',
		'ipAddress' => 'v.ipAddress',
		'hostname' => 'v.hostname',
		'hostnameStatus' => 'v.hostnameStatus',
		'hitCount' => 'v.hitCount',
		'firstSeenAt' => 'v.firstSeenAt',
		'lastSeenAt' => 'v.lastSeenAt',
		'lastAction' => 'v.lastAction',
	];

	public function __construct(
		private FirewallVisitorRepository $visitors,
		#[Autowire('%api/default_pagination_page_size%')]
		private int $pageSize = 25,
		private ?FirewallAdminScopeGuard $scopeGuard = null,
	) {
	}

	/** @return TraversablePaginator<FirewallVisitorResource> */
	#[\Override]
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): TraversablePaginator
	{
		($this->scopeGuard ?? new FirewallAdminScopeGuard())->assertScopeAccess($uriVariables);

		$filters = is_array($context['filters'] ?? null) ? $context['filters'] : [];
		if (array_key_exists('siteId', $uriVariables)) {
			$resolved = FirewallSiteScope::assertCurrent($uriVariables)->getId();
			$siteId = null !== $resolved ? (int) $resolved : 0;
		} else {
			$rawSiteId = $filters['siteId'] ?? null;
			$siteId = is_numeric($rawSiteId) ? (int) $rawSiteId : null;
		}

		$page = max(1, (int) ($filters['page'] ?? 1));
		$itemsPerPage = max(1, min(100, (int) ($filters['itemsPerPage'] ?? $this->pageSize)));
		$search = is_string($filters['search'] ?? null) ? $filters['search'] : null;
		$status = is_string($filters['status'] ?? null) ? $filters['status'] : null;

		$sorts = SortParamParser::parse(
			$filters['sort'] ?? null,
			self::SORT_ALLOWLIST,
			[['field' => 'lastSeenAt', 'column' => 'v.lastSeenAt', 'direction' => 'DESC']],
			['field' => 'id', 'column' => 'v.id', 'direction' => 'ASC'],
		);

		$result = $this->visitors->findPaginated($siteId, $page, $itemsPerPage, $sorts, $search, $status);
		$resources = array_map($this->toResource(...), $result['items']);

		return new TraversablePaginator(
			new \ArrayIterator($resources),
			(float) $page,
			(float) $itemsPerPage,
			(float) $result['total'],
		);
	}

	private function toResource(FirewallVisitor $visitor): FirewallVisitorResource
	{
		return new FirewallVisitorResource(
			id: $visitor->getId(),
			siteId: $visitor->getSiteId(),
			ipAddress: $visitor->getIpAddress(),
			ipChain: $visitor->getIpChain(),
			hostname: $visitor->getHostname(),
			hostnameStatus: $visitor->getHostnameStatus(),
			hostnameVerified: $visitor->isHostnameVerified(),
			hostnameResolvedAt: $visitor->getHostnameResolvedAt()?->format(\DateTimeInterface::ATOM),
			firstSeenAt: $visitor->getFirstSeenAt()->format(\DateTimeInterface::ATOM),
			lastSeenAt: $visitor->getLastSeenAt()->format(\DateTimeInterface::ATOM),
			hitCount: $visitor->getHitCount(),
			lastPath: $visitor->getLastPath(),
			lastMethod: $visitor->getLastMethod(),
			lastAction: $visitor->getLastAction(),
		);
	}
}
