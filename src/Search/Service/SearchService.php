<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Service;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Search\Entity\SearchFilter;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Enum\SearchIndexType;
use iikiti\CMS\Search\Event\FilterSearchEvent;
use iikiti\CMS\Search\Event\SearchEvent;
use iikiti\CMS\Search\Event\SearchEvents;
use iikiti\CMS\Search\Repository\SearchFilterRepository;
use iikiti\CMS\Search\Repository\SearchIndexRepository;
use iikiti\CMS\Search\Strategy\ContextAwareAutocompleteInterface;
use iikiti\CMS\Search\Strategy\SearchEngineRegistry;
use iikiti\CMS\Search\Strategy\SearchFilterRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\CMS\Value\IntranetSiteConfig;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Orchestrates search queries across the configured indexes.
 *
 * The SearchService resolves the active SearchIndex configuration for the
 * current site, applies visible filters, dispatches lifecycle events so
 * plugins can participate, and delegates to the appropriate
 * {@see \iikiti\CMS\Search\Strategy\SearchEngineInterface} implementation.
 */
final class SearchService
{
	/** @var list<string> */
	public const DEFAULT_PUBLIC_ALLOWED_TYPES = [
		'page',
		'uploadeddigitalasset',
		'externaldigitalasset',
	];

	/** @var list<string> */
	public const SENSITIVE_DENIED_TYPES = [
		'user',
		'apitoken',
		'application',
		'site',
	];

	public function __construct(
		private readonly SearchEngineRegistry $engineRegistry,
		private readonly SearchIndexRepository $indexRepository,
		private readonly SearchFilterRepository $filterRepository,
		private readonly SearchFilterRegistry $filterRegistry,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly Security $security,
		#[Autowire('%iikiti_search.enabled%')]
		private readonly bool $enabled = true,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
		private readonly ?IntranetPrincipalResolver $principalResolver = null,
		private readonly ?UserGroupMembershipService $membershipService = null,
	) {
	}

	/**
	 * Search using the configuration matching the given slug for the
	 * current site (or the global fallback).
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchBySlug(string $slug, string $query, array $options = []): SearchResult
	{
		$index = $this->resolveIndex($slug);
		if (null === $index) {
			return new SearchResult();
		}

		return $this->searchWithIndex($index, $query, SearchParams::fromOptions($options));
	}

	/**
	 * Search the default front-end index for the current site.
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchFrontend(string $query, array $options = []): SearchResult
	{
		return $this->searchBySlug('frontend', $query, $options);
	}

	/**
	 * Search the system admin index (system-locked, non-deletable).
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchAdmin(string $query, array $options = [], bool $includeAllSites = false): SearchResult
	{
		return $this->searchAdminBySlug('admin', $query, $options, $includeAllSites);
	}

	/**
	 * Search any configured index with admin privileges.
	 *
	 * `$includeAllSites` is clamped against `SiteAccessPolicy::isGlobalAdmin()`
	 * as defense-in-depth so site-scoped admins remain strictly isolated.
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchAdminBySlug(string $slug, string $query, array $options = [], bool $includeAllSites = false): SearchResult
	{
		if (!$this->security->isGranted('ROLE_ADMIN')) {
			return new SearchResult();
		}

		$index = $this->resolveIndex($slug);
		if (null === $index) {
			return new SearchResult();
		}

		$allowCrossSite = $includeAllSites && $this->isCurrentUserGlobalAdmin();

		return $this->searchWithIndex(
			$index,
			$query,
			SearchParams::fromOptions($options),
			includePrivateAssets: true,
			includeAllSites: $allowCrossSite,
		);
	}

	/**
	 * Search a specific index configuration by ID.
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchByIndex(int|string $indexId, string $query, array $options = []): SearchResult
	{
		$index = $this->indexRepository->find($indexId);
		if (null === $index) {
			return new SearchResult();
		}

		return $this->searchWithIndex($index, $query, SearchParams::fromOptions($options));
	}

	private function searchWithIndex(
		SearchIndex $index,
		string $query,
		SearchParams $params,
		bool $includePrivateAssets = false,
		bool $includeAllSites = false,
	): SearchResult {
		if (!$this->enabled) {
			return new SearchResult();
		}

		$siteId = $this->resolveCurrentSiteId();
		$allowedTypes = $params->allowedTypes;
		if (!$includePrivateAssets || SearchIndexType::Frontend === $index->getType()) {
			$allowedTypes = $this->resolvePublicAllowedTypes($index, $allowedTypes);
		}

		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$intranetConfig = IntranetSiteConfig::fromSite($currentSite);
		$viewer = null !== $this->principalResolver ?
			$this->principalResolver->resolveAuthenticatedUser() :
			(($u = $this->security->getUser()) instanceof User ? $u : null);
		$viewerAuthenticated = $viewer instanceof User;
		$viewerIsSiteAdmin = $includePrivateAssets || ($viewer instanceof User && (
			true === $this->siteAccessPolicy?->isGlobalAdmin($viewer) ||
			(null !== $currentSite && true === $this->siteAccessPolicy?->canManageSite($viewer, $currentSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))
		));
		$viewerGroupIds = $viewer instanceof User && null !== $viewer->getId() && null !== $this->membershipService ?
			$this->membershipService->getEffectiveGroupIdsForUser((int) $viewer->getId()) :
			[];

		$params = $params->withAssetAccess(
			$siteId,
			$includePrivateAssets,
			$includeAllSites,
			$allowedTypes,
			$viewerAuthenticated,
			$viewerIsSiteAdmin,
			$viewerGroupIds,
			$intranetConfig->defaultAccessMode,
			$intranetConfig->defaultAllowedGroupIds,
		);

		// Resolve active filters for this index + user context
		$filters = $this->filterRepository->findEnabledByIndex($index->getId() ?? 0);
		$resolvedConfigs = $this->filterRegistry->resolveForContext($filters, true);
		$resolvedFilterEntities = array_map(
			static fn (array $item): SearchFilter => $item['config'],
			$resolvedConfigs
		);

		// Allow plugins to modify filters and values
		$filterEvent = new FilterSearchEvent($index, $params->filters, $resolvedFilterEntities);
		$this->eventDispatcher->dispatch($filterEvent, SearchEvents::FILTER_RESOLVE);

		// Dispatch pre-search event — listeners can short-circuit
		$searchEvent = new SearchEvent($index, $query, $params);
		$this->eventDispatcher->dispatch($searchEvent, SearchEvents::SEARCH);

		if ($searchEvent->isHandled() || [] !== $searchEvent->getResult()->hits) {
			return $searchEvent->getResult();
		}

		// Delegate to the engine
		$engine = $this->engineRegistry->resolveForConfig($index);

		return $engine->search($index, $searchEvent->getParams(), $searchEvent->getQuery());
	}

	/**
	 * Autocomplete suggestions for the front-end index.
	 *
	 * @return list<array{id:int|string, type:string, label:string}>
	 */
	public function autocomplete(string $query, int $limit = 10): array
	{
		if (!$this->enabled) {
			return [];
		}

		$index = $this->resolveIndex('frontend');
		if (null === $index) {
			return [];
		}

		$siteId = $this->resolveCurrentSiteId();
		$currentSite = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$intranetConfig = IntranetSiteConfig::fromSite($currentSite);
		$viewer = null !== $this->principalResolver ?
			$this->principalResolver->resolveAuthenticatedUser() :
			(($u = $this->security->getUser()) instanceof User ? $u : null);
		$viewerAuthenticated = $viewer instanceof User;
		$viewerIsSiteAdmin = $viewer instanceof User && (
			true === $this->siteAccessPolicy?->isGlobalAdmin($viewer) ||
			(null !== $currentSite && true === $this->siteAccessPolicy?->canManageSite($viewer, $currentSite, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']))
		);
		$viewerGroupIds = $viewer instanceof User && null !== $viewer->getId() && null !== $this->membershipService ?
			$this->membershipService->getEffectiveGroupIdsForUser((int) $viewer->getId()) :
			[];

		$params = (new SearchParams(limit: $limit))->withAssetAccess(
			$siteId,
			false,
			false,
			$this->resolvePublicAllowedTypes($index, null),
			$viewerAuthenticated,
			$viewerIsSiteAdmin,
			$viewerGroupIds,
			$intranetConfig->defaultAccessMode,
			$intranetConfig->defaultAllowedGroupIds,
		);

		$engine = $this->engineRegistry->resolveForConfig($index);
		if ($engine instanceof ContextAwareAutocompleteInterface) {
			return $engine->autocompleteWithParams($index, $query, $limit, $params);
		}

		return $engine->autocomplete($index, $query, $limit);
	}

	/**
	 * Get the names of filters visible to the front-end for a given index.
	 *
	 * @return list<array{name:string,label:string}>
	 */
	public function getPublicFilterNames(string $slug): array
	{
		$index = $this->resolveIndex($slug);
		if (null === $index) {
			return [];
		}

		$filters = $this->filterRepository->findEnabledByIndex($index->getId() ?? 0);
		$resolved = $this->filterRegistry->resolveForContext($filters, false);

		$result = [];
		foreach ($resolved as $item) {
			$filter = $item['config'];
			$result[] = [
				'name' => $filter->getName(),
				'label' => $filter->getLabel(),
			];
		}

		return $result;
	}

	private function resolveIndex(string $slug): ?SearchIndex
	{
		return $this->indexRepository->findBySlug($slug, $this->resolveCurrentSiteId());
	}

	private function resolveCurrentSiteId(): int|string|null
	{
		try {
			if (SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()) {
				return SiteRegistry::getCurrent()->getId();
			}
		} catch (\Throwable) {
			// No current site (e.g. CLI)
		}

		return null;
	}

	private function isCurrentUserGlobalAdmin(): bool
	{
		if (null === $this->siteAccessPolicy) {
			return false;
		}

		$user = $this->security->getUser();

		return $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);
	}

	/**
	 * @param list<string>|null $requestedTypes
	 *
	 * @return list<string>
	 */
	private function resolvePublicAllowedTypes(SearchIndex $index, ?array $requestedTypes): array
	{
		$configured = $index->getOption('public_types');
		$baseTypes = self::DEFAULT_PUBLIC_ALLOWED_TYPES;
		if (is_array($configured) && [] !== $configured) {
			$candidate = [];
			foreach ($configured as $type) {
				if (is_string($type) && '' !== trim($type)) {
					$candidate[] = strtolower(trim($type));
				}
			}
			if ([] !== $candidate) {
				$baseTypes = array_values(array_unique($candidate));
			}
		}

		$baseTypes = array_values(array_diff($baseTypes, self::SENSITIVE_DENIED_TYPES));
		if (null === $requestedTypes) {
			return $baseTypes;
		}

		return array_values(array_intersect($baseTypes, $requestedTypes));
	}
}
