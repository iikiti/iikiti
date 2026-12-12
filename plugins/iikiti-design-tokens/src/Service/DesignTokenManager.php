<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Cache\Edge\CacheTagInvalidator;
use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\DigitalAsset\Usage\AssetUsageIndexInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;

/**
 * Orchestrates DesignTokenSet persistence, WCAG AA enforcement, DAM usage
 * indexing, per-site CSS compilation, and cache/edge invalidation.
 */
final readonly class DesignTokenManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DesignTokenSetRepository $tokenSets,
		private SiteRepository $sites,
		private SiteGroupRepository $siteGroups,
		private DesignTokenValidator $validator,
		private DesignTokenResolver $resolver,
		private WcagContrastChecker $contrastChecker,
		private DesignTokenAssetCompiler $compiler,
		private DatabaseCacheManager $cacheManager,
		private CacheTagInvalidator $edgeInvalidator,
		private CacheTag $cacheTag,
		private ?AssetUsageIndexInterface $assetUsageIndex = null,
	) {
	}

	/**
	 * Creates or updates a DesignTokenSet for the given scope.
	 *
	 * @param array<string, mixed> $input
	 *
	 * @return array{
	 *     tokenSet: DesignTokenSet,
	 *     compiledSites: list<int>,
	 *     contrastFailures: list<array<string, mixed>>
	 * }
	 */
	public function upsertScope(string $scopeType, int $scopeId, array $input): array
	{
		[$targetSite, $targetGroup, $affectedSites] = $this->resolveScopeTargets($scopeType, $scopeId);

		$validated = $this->validator->validatePayload($input, $scopeType, $targetSite, $targetGroup);

		// Always validate palette reference resolution before flush (prevents persisting
		// dangling references) and enforce WCAG AA whenever the resolved policy requires it.
		$failures = $this->validateResolutionAndWcag($scopeType, $scopeId, $validated, $affectedSites);
		if ([] !== $failures) {
			throw new \DomainException(json_encode(['error' => 'WCAG AA contrast enforcement blocked publishing.', 'contrastFailures' => $failures], JSON_THROW_ON_ERROR));
		}

		$set = $this->tokenSets->findByScope($scopeType, $scopeId, bypassCache: true);
		if (!$set instanceof DesignTokenSet) {
			$set = new DesignTokenSet();
			$set->setSiteId(0);
			$set->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$set->setCreatorId(0);
			$set->setScopeType($scopeType);
			$set->setScopeId($scopeId);
			$this->entityManager->persist($set);
		}

		$set->setName($validated['name']);
		$set->setPriority($validated['priority']);
		$set->setActive($validated['active']);
		$set->setEnforceWcagAa($validated['enforceWcagAa']);
		$set->setUpdatedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM));
		$set->setSettingsPayload([
			'tokens' => $validated['tokens'],
			'font_faces' => $validated['fontFaces'],
		]);

		$this->entityManager->flush();

		$setId = (int) ($set->getId() ?? 0);
		if ($setId > 0) {
			$this->assetUsageIndex?->reindexContext('plugin', $setId);
		}

		$compiledSiteIds = $this->invalidateAndRecompileSites($affectedSites);

		return [
			'tokenSet' => $set,
			'compiledSites' => $compiledSiteIds,
			'contrastFailures' => [],
		];
	}

	/**
	 * Deletes a DesignTokenSet for the given scope and recompiles affected sites.
	 *
	 * @return array{deletedId: ?int, compiledSites: list<int>}
	 */
	public function deleteScope(string $scopeType, int $scopeId): array
	{
		[, , $affectedSites] = $this->resolveScopeTargets($scopeType, $scopeId);

		$deletedId = null;
		$set = $this->tokenSets->findByScope($scopeType, $scopeId, bypassCache: true);
		if ($set instanceof DesignTokenSet) {
			$setId = (int) ($set->getId() ?? 0);
			$deletedId = $setId > 0 ? $setId : null;
			$this->entityManager->remove($set);
			$this->entityManager->flush();

			if ($setId > 0) {
				$this->assetUsageIndex?->reindexContext('plugin', $setId);
			}
		}

		return [
			'deletedId' => $deletedId,
			'compiledSites' => $this->invalidateAndRecompileSites($affectedSites),
		];
	}

	/**
	 * Recompiles and invalidates cache tags for the given Site IDs.
	 *
	 * @param list<int> $siteIds
	 *
	 * @return list<int>
	 */
	public function recompileSiteIds(array $siteIds): array
	{
		$uniqueIds = array_values(array_unique(array_filter($siteIds, static fn (int $id): bool => $id > 0)));
		if ([] === $uniqueIds) {
			return [];
		}

		/** @var list<Site> $sites */
		$sites = $this->sites->findBy(['id' => $uniqueIds], null, null, null, ['filterBySite' => false]);

		return $this->invalidateAndRecompileSites($sites);
	}

	/**
	 * Recompiles all sites (or a single site) and invalidates caches.
	 *
	 * @return list<int>
	 */
	public function recompileAll(?Site $onlySite = null): array
	{
		if (null !== $onlySite) {
			return $this->invalidateAndRecompileSites([$onlySite]);
		}

		/** @var list<Site> $allSites */
		$allSites = $this->sites->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false]);

		return $this->invalidateAndRecompileSites($allSites);
	}

	/**
	 * @return array{?Site, ?SiteGroup, list<Site>}
	 */
	private function resolveScopeTargets(string $scopeType, int $scopeId): array
	{
		if ($scopeId <= 0) {
			throw new \InvalidArgumentException('Scope ID must be a positive integer.');
		}

		if (DesignTokenSet::SCOPE_SITE === $scopeType) {
			$site = $this->sites->find($scopeId);
			if (!$site instanceof Site) {
				throw new \InvalidArgumentException(sprintf('Site #%d not found.', $scopeId));
			}

			return [$site, null, [$site]];
		}

		if (DesignTokenSet::SCOPE_SITE_GROUP === $scopeType) {
			$group = $this->siteGroups->find($scopeId);
			if (!$group instanceof SiteGroup) {
				throw new \InvalidArgumentException(sprintf('SiteGroup #%d not found.', $scopeId));
			}

			return [null, $group, array_values($this->siteGroups->findSites($group))];
		}

		throw new \InvalidArgumentException(sprintf('Invalid scope type "%s".', $scopeType));
	}

	/**
	 * @param array<string, mixed> $validated
	 * @param list<Site>           $affectedSites
	 *
	 * @return list<array<string, mixed>>
	 */
	private function validateResolutionAndWcag(string $scopeType, int $scopeId, array $validated, array $affectedSites): array
	{
		$draft = [
			'scopeType' => $scopeType,
			'scopeId' => $scopeId,
			'name' => (string) $validated['name'],
			'priority' => (int) $validated['priority'],
			'active' => (bool) $validated['active'],
			'enforceWcagAa' => (bool) $validated['enforceWcagAa'],
			'tokens' => $validated['tokens'],
			'fontFaces' => $validated['fontFaces'],
		];

		if ([] === $affectedSites) {
			$resolved = $this->resolver->resolveStandalone($validated['tokens'], $validated['fontFaces'], enforceWcagAa: (bool) $validated['enforceWcagAa']);

			return ($resolved->enforceWcagAa && $validated['active']) ?
				$this->contrastChecker->evaluate($resolved->tokens)->failures :
				[];
		}

		foreach ($affectedSites as $site) {
			$resolved = $this->resolver->resolveForSite($site, $draft, strictPaletteRefs: true);
			if ($resolved->enforceWcagAa) {
				$report = $this->contrastChecker->evaluate($resolved->tokens);
				if (!$report->passingAa) {
					return $report->failures;
				}
			}
		}

		return [];
	}

	/**
	 * @param list<Site> $sites
	 *
	 * @return list<int>
	 */
	private function invalidateAndRecompileSites(array $sites): array
	{
		$this->cacheManager->invalidate(DesignTokenSet::class);
		$this->compiler->reset();

		$compiledIds = [];
		foreach ($sites as $site) {
			$siteId = (int) ($site->getId() ?? 0);
			if ($siteId <= 0) {
				continue;
			}
			$this->compiler->compileForSite($site, allowCleanup: true);
			$this->edgeInvalidator->invalidate($siteId, [$this->cacheTag->site($siteId)]);
			$compiledIds[] = $siteId;
		}

		return $compiledIds;
	}
}
