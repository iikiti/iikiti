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
use iikiti\CMS\Search\Merchandising\SearchMerchandisingResolver;
use iikiti\CMS\Search\Merchandising\SearchMerchandisingResultMerger;
use iikiti\CMS\Search\Merchandising\SearchPinnedHitLoader;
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
		private readonly ?SearchViewerContextResolver $viewerContextResolver = null,
		private readonly ?SearchMerchandisingResolver $merchandisingResolver = null,
		private readonly ?SearchPinnedHitLoader $pinnedHitLoader = null,
		private readonly SearchMerchandisingResultMerger $merchandisingMerger = new SearchMerchandisingResultMerger(),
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

	/**
	 * Internal-only anonymous public-visibility simulation for the Admin Merchandising
	 * Preview & Explain endpoint. Forces an unauthenticated, non-admin viewer context
	 * so admins observe exact public visibility including `section_effective_access`.
	 *
	 * @param array<string,mixed> $options
	 */
	public function searchMerchandisingPreview(
		string $slug,
		string $query,
		array $options = [],
		?\DateTimeImmutable $previewAt = null,
	): SearchResult {
		$index = $this->resolveIndex($slug);
		if (null === $index || SearchIndexType::Admin === $index->getType() || 'admin' === strtolower($index->getSlug())) {
			return new SearchResult();
		}

		$params = SearchParams::fromOptions($options)->withAnonymousPreview($previewAt, includeScoreDetails: true);

		return $this->searchWithIndex(
			$index,
			$query,
			$params,
			includePrivateAssets: false,
			includeAllSites: false,
			forceAnonymousViewer: true,
		);
	}

	private function searchWithIndex(
		SearchIndex $index,
		string $query,
		SearchParams $params,
		bool $includePrivateAssets = false,
		bool $includeAllSites = false,
		bool $forceAnonymousViewer = false,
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
		if ($forceAnonymousViewer) {
			$sitePolicy = $currentSite instanceof \iikiti\CMS\Entity\Object\Site
				? IntranetSiteConfig::fromSite($currentSite)
				: new IntranetSiteConfig();
			$viewerContext = new SearchViewerContext(
				viewer: null,
				authenticated: false,
				isSiteAdmin: false,
				groupIds: [],
				siteDefaultAccessMode: $sitePolicy->defaultAccessMode,
				siteDefaultGroupIds: $sitePolicy->defaultAllowedGroupIds,
			);
		} else {
			$viewerResolver = $this->viewerContextResolver ?? new SearchViewerContextResolver(
				$this->security,
				$this->siteAccessPolicy,
				$this->principalResolver,
				$this->membershipService,
			);
			$viewerContext = $viewerResolver->resolve($currentSite, $includePrivateAssets);
		}

		$params = $params->withAssetAccess(
			$siteId,
			$includePrivateAssets,
			$includeAllSites,
			$allowedTypes,
			$viewerContext->authenticated,
			$viewerContext->isSiteAdmin,
			$viewerContext->groupIds,
			$viewerContext->siteDefaultAccessMode,
			$viewerContext->siteDefaultGroupIds,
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

		$requestedLimit = max(1, $params->limit ?? 20);
		$requestedOffset = max(0, $params->offset ?? 0);
		$effectiveQuery = $query;
		$merchandisingPlan = null;
		$eligiblePins = [];
		$skippedPins = [];
		$discardOrganic = false;
		$organicOffset = $requestedOffset;

		// Resolve merchandising plan and eligible pins BEFORE SearchEvents::SEARCH
		// so both lexical FTS and hybrid/semantic subscribers share one pipeline.
		if (null !== $this->merchandisingResolver) {
			$merchandisingPlan = $this->merchandisingResolver->resolve($index, $params, $query);
			if (null !== $merchandisingPlan) {
				$effectiveQuery = $merchandisingPlan->effectiveQuery;
				if ([] !== $merchandisingPlan->pins && null !== $this->pinnedHitLoader) {
					$loadedPins = $this->pinnedHitLoader->load($index, $params, $merchandisingPlan->pins);
					$eligiblePins = $loadedPins['eligible'];
					$skippedPins = $loadedPins['skipped'];
				}

				$excludedTargets = $merchandisingPlan->hiddenTargets;
				foreach ($eligiblePins as $pin) {
					$excludedTargets[] = [
						'objectType' => $pin['objectType'],
						'objectId' => $pin['objectId'],
					];
				}

				$window = $this->merchandisingMerger->computeOrganicWindow($requestedLimit, $requestedOffset, $eligiblePins);
				$organicOffset = $window['organicOffset'];
				$discardOrganic = $window['discardOrganic'];

				$params = $params->withMerchandising(
					$merchandisingPlan,
					$excludedTargets,
					$window['organicLimit'],
					$organicOffset,
				);
			}
		}

		// Dispatch pre-search event — listeners (e.g. HybridSearchSubscriber) can short-circuit
		$searchEvent = new SearchEvent($index, $effectiveQuery, $params);
		$this->eventDispatcher->dispatch($searchEvent, SearchEvents::SEARCH);

		if ($searchEvent->isHandled() || [] !== $searchEvent->getResult()->hits) {
			$organicResult = $searchEvent->getResult();
		} else {
			$engine = $this->engineRegistry->resolveForConfig($index);
			$organicResult = $engine->search($index, $searchEvent->getParams(), $searchEvent->getQuery());
		}

		if (null === $merchandisingPlan) {
			return $organicResult;
		}

		// Empty-page COUNT(*) OVER() fallback: if offset exceeded organicTotal,
		// fetch offset=0, limit=1 to obtain the exact organicTotal so total and
		// clamped tail pins are never undercounted.
		$overrideOrganicTotal = null;
		if ([] === $organicResult->hits && $organicOffset > 0 && [] !== $eligiblePins) {
			$countParams = $searchEvent->getParams()->withMerchandising(
				$merchandisingPlan,
				$searchEvent->getParams()->merchandisingExcludedTargets,
				1,
				0,
			);
			$countEvent = new SearchEvent($index, $searchEvent->getQuery(), $countParams);
			$this->eventDispatcher->dispatch($countEvent, SearchEvents::SEARCH);
			if ($countEvent->isHandled() || [] !== $countEvent->getResult()->hits) {
				$overrideOrganicTotal = $countEvent->getResult()->total;
			} else {
				$engine = $this->engineRegistry->resolveForConfig($index);
				$overrideOrganicTotal = $engine->search($index, $countEvent->getParams(), $countEvent->getQuery())->total;
			}
		}

		return $this->merchandisingMerger->merge(
			organicResult: $organicResult,
			plan: $merchandisingPlan,
			eligiblePins: $eligiblePins,
			skippedPins: $skippedPins,
			requestedLimit: $requestedLimit,
			requestedOffset: $requestedOffset,
			discardOrganic: $discardOrganic,
			includeDebug: $params->includeScoreDetails,
			overrideOrganicTotal: $overrideOrganicTotal,
		);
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
		$viewerResolver = $this->viewerContextResolver ?? new SearchViewerContextResolver(
			$this->security,
			$this->siteAccessPolicy,
			$this->principalResolver,
			$this->membershipService,
		);
		$viewerContext = $viewerResolver->resolve($currentSite, false);

		$params = new SearchParams(limit: $limit)->withAssetAccess(
			$siteId,
			false,
			false,
			$this->resolvePublicAllowedTypes($index, null),
			$viewerContext->authenticated,
			$viewerContext->isSiteAdmin,
			$viewerContext->groupIds,
			$viewerContext->siteDefaultAccessMode,
			$viewerContext->siteDefaultGroupIds,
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
