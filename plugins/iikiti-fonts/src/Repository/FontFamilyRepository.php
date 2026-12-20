<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Repository;

use Doctrine\Persistence\ManagerRegistry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteGroupRepository;
use iikiti\CMS\Repository\ObjectRepository;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Fonts\Entity\FontFamily;
use iikiti\Extension\Fonts\Model\FontServedBinary;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Global repository for {@see FontFamily} with generation-based caching
 * (keyed by both `FontFamily` and `SiteGroup` generations) and in-request
 * memoization reset cleanly via {@see ResetInterface}.
 *
 * @extends ObjectRepository<FontFamily>
 */
class FontFamilyRepository extends ObjectRepository implements ResetInterface
{
	/** @var array<int, list<array<string, mixed>>> */
	private array $resolvedSnapshotsBySite = [];

	/** @var array<int, array<string, FontServedBinary>> */
	private array $tokenIndexBySite = [];

	public function __construct(
		ManagerRegistry $registry,
		SiteRegistry $siteRegistry,
		private readonly SiteGroupRepository $siteGroups,
		private readonly DatabaseCacheManager $fontCacheManager,
		#[Autowire(service: 'cache.app')]
		private readonly ?CacheItemPoolInterface $cachePool = null,
	) {
		parent::__construct($registry, $siteRegistry, $fontCacheManager, FontFamily::class);
	}

	/**
	 * Eager-loads `f.properties` (no LIMIT 1) to prevent N+1 queries on cache
	 * misses and `GET /api/admin/fonts`.
	 *
	 * @return list<FontFamily>
	 */
	public function findAllFamilies(): array
	{
		/** @var list<FontFamily> $results */
		$results = $this->createQueryBuilder('f', null, ['filterBySite' => false])->
			leftJoin('f.properties', 'p')->
			addSelect('p')->
			orderBy('f.id', 'ASC')->
			getQuery()->
			getResult();

		return $results;
	}

	public function getCatalogGeneration(): int
	{
		return $this->fontCacheManager->getGeneration(FontFamily::class);
	}

	/**
	 * Returns all storage keys still referenced by any FontFamily other than
	 * the optional excluded `(familyId, variantId)` pair.
	 *
	 * @return array<string, true>
	 */
	public function collectReferencedStorageKeys(?int $excludeFamilyId = null, ?string $excludeVariantId = null): array
	{
		$referenced = [];
		foreach ($this->findAllFamilies() as $family) {
			$fid = (int) ($family->getId() ?? 0);
			foreach ($family->getVariants() as $variant) {
				$vid = (string) ($variant['id'] ?? '');
				if (null !== $excludeFamilyId && $fid === $excludeFamilyId && (null === $excludeVariantId || $vid === $excludeVariantId)) {
					continue;
				}
				if (is_string($variant['fullStorageKey'] ?? null) && '' !== $variant['fullStorageKey']) {
					$referenced[$variant['fullStorageKey']] = true;
				}
				foreach (is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [] as $subset) {
					if (is_array($subset) && is_string($subset['storageKey'] ?? null) && '' !== $subset['storageKey']) {
						$referenced[$subset['storageKey']] = true;
					}
				}
				foreach (is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [] as $ps) {
					if (is_array($ps) && is_string($ps['storageKey'] ?? null) && '' !== $ps['storageKey']) {
						$referenced[$ps['storageKey']] = true;
					}
				}
			}
		}

		return $referenced;
	}

	/**
	 * @return list<FontFamily>
	 */
	public function findAllActive(): array
	{
		$active = [];
		foreach ($this->findAllFamilies() as $family) {
			if ($family->isActive()) {
				$active[] = $family;
			}
		}

		return $active;
	}

	public function findByScopeAndSlug(string $scopeType, int $scopeId, string $slug): ?FontFamily
	{
		foreach ($this->findAllFamilies() as $family) {
			if ($family->getScopeType() === $scopeType && $family->getScopeId() === $scopeId && $family->getSlug() === $slug) {
				return $family;
			}
		}

		return null;
	}

	/**
	 * Returns generation-cached snapshots of effective active font families
	 * for the given site (`global` -> `site_group` -> `site`, narrower scope
	 * overriding matching `slug`).
	 *
	 * @return list<array<string, mixed>>
	 */
	public function getEffectiveSnapshotsForSite(?Site $site): array
	{
		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if (isset($this->resolvedSnapshotsBySite[$siteId])) {
			return $this->resolvedSnapshotsBySite[$siteId];
		}

		$cacheKey = $this->buildSiteCacheKey($siteId);
		if (null !== $this->cachePool) {
			try {
				$item = $this->cachePool->getItem($cacheKey);
				if ($item->isHit()) {
					$cached = $item->get();
					if (is_array($cached)) {
						/** @var list<array<string, mixed>> $cached */
						return $this->resolvedSnapshotsBySite[$siteId] = $cached;
					}
				}
			} catch (\Throwable) {
				// Fall through to DB lookup.
			}
		}

		$snapshots = $this->computeEffectiveSnapshots($siteId);
		$this->resolvedSnapshotsBySite[$siteId] = $snapshots;

		if (null !== $this->cachePool) {
			try {
				$item = $this->cachePool->getItem($cacheKey);
				$item->set($snapshots);
				$item->expiresAfter($this->fontCacheManager->getBootstrapTtl());
				$this->cachePool->save($item);
			} catch (\Throwable) {
				// Non-fatal cache write error.
			}
		}

		return $snapshots;
	}

	/**
	 * Resolves a public 64-hex WOFF2 token against the site's active font catalog.
	 * Fails closed (`null`) for inactive, deleted, or cross-site tokens.
	 */
	public function findBinaryByTokenForSite(string $token, ?Site $site): ?FontServedBinary
	{
		if (1 !== preg_match('/^[a-f0-9]{64}$/D', $token)) {
			return null;
		}

		$siteId = null !== $site ? (int) ($site->getId() ?? 0) : 0;
		if (!isset($this->tokenIndexBySite[$siteId])) {
			$index = [];
			foreach ($this->getEffectiveSnapshotsForSite($site) as $family) {
				$familyId = (int) ($family['id'] ?? 0);
				$familyName = (string) ($family['familyName'] ?? '');
				$variants = is_array($family['variants'] ?? null) ? $family['variants'] : [];
				foreach ($variants as $variant) {
					if (!is_array($variant)) {
						continue;
					}
					$variantId = (string) ($variant['id'] ?? '');
					$fullToken = (string) ($variant['fullToken'] ?? '');
					$fullKey = (string) ($variant['fullStorageKey'] ?? '');
					if ('' !== $fullToken && '' !== $fullKey) {
						$index[$fullToken] = new FontServedBinary(
							token: $fullToken,
							storageKey: $fullKey,
							bytes: (int) ($variant['fullBytes'] ?? 0),
							familyId: $familyId,
							familyName: $familyName,
							variantId: $variantId,
							kind: 'full',
						);
					}
					foreach (is_array($variant['subsets'] ?? null) ? $variant['subsets'] : [] as $subset) {
						if (!is_array($subset)) {
							continue;
						}
						$subToken = (string) ($subset['token'] ?? '');
						$subKey = (string) ($subset['storageKey'] ?? '');
						if ('' !== $subToken && '' !== $subKey) {
							$index[$subToken] = new FontServedBinary(
								token: $subToken,
								storageKey: $subKey,
								bytes: (int) ($subset['bytes'] ?? 0),
								familyId: $familyId,
								familyName: $familyName,
								variantId: $variantId,
								kind: 'subset',
							);
						}
					}
					foreach (is_array($variant['pageSubsets'] ?? null) ? $variant['pageSubsets'] : [] as $pageSubset) {
						if (!is_array($pageSubset)) {
							continue;
						}
						$psToken = (string) ($pageSubset['token'] ?? '');
						$psKey = (string) ($pageSubset['storageKey'] ?? '');
						$psSiteId = (int) ($pageSubset['siteId'] ?? 0);
						if ($psSiteId !== $siteId && 0 !== $psSiteId) {
							continue;
						}
						if ('' !== $psToken && '' !== $psKey) {
							$index[$psToken] = new FontServedBinary(
								token: $psToken,
								storageKey: $psKey,
								bytes: (int) ($pageSubset['bytes'] ?? 0),
								familyId: $familyId,
								familyName: $familyName,
								variantId: $variantId,
								kind: 'page_subset',
							);
						}
					}
				}
			}
			$this->tokenIndexBySite[$siteId] = $index;
		}

		return $this->tokenIndexBySite[$siteId][$token] ?? null;
	}

	public function invalidateCaches(): void
	{
		$this->reset();
		$this->fontCacheManager->bumpGeneration(FontFamily::class);
	}

	#[\Override]
	public function reset(): void
	{
		$this->resolvedSnapshotsBySite = [];
		$this->tokenIndexBySite = [];
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function computeEffectiveSnapshots(int $siteId): array
	{
		$allActive = $this->findAllActive();
		if ([] === $allActive) {
			return [];
		}

		$groupIds = [];
		if ($siteId > 0) {
			$hasGroupScoped = false;
			foreach ($allActive as $family) {
				if (FontFamily::SCOPE_SITE_GROUP === $family->getScopeType()) {
					$hasGroupScoped = true;
					break;
				}
			}
			if ($hasGroupScoped) {
				foreach ($this->siteGroups->findBy([], ['id' => 'ASC'], null, null, ['filterBySite' => false]) as $group) {
					$gid = (int) ($group->getId() ?? 0);
					if ($gid > 0 && in_array($siteId, $group->getSiteIds(), true)) {
						$groupIds[$gid] = true;
					}
				}
			}
		}

		$ranked = [];
		foreach ($allActive as $family) {
			$scopeType = $family->getScopeType();
			$scopeId = $family->getScopeId();
			$rank = match ($scopeType) {
				FontFamily::SCOPE_GLOBAL => 0,
				FontFamily::SCOPE_SITE_GROUP => ($siteId > 0 && isset($groupIds[$scopeId])) ? 1 : -1,
				FontFamily::SCOPE_SITE => ($siteId > 0 && $scopeId === $siteId) ? 2 : -1,
				default => -1,
			};
			if ($rank < 0) {
				continue;
			}
			$ranked[] = [
				'rank' => $rank,
				'id' => (int) ($family->getId() ?? 0),
				'family' => $family,
			];
		}

		usort($ranked, static fn (array $a, array $b): int => [$a['rank'], $a['id']] <=> [$b['rank'], $b['id']]);

		$bySlug = [];
		foreach ($ranked as $entry) {
			$family = $entry['family'];
			$slug = $family->getSlug();
			if ('' === $slug) {
				continue;
			}
			$bySlug[$slug] = [
				'id' => (int) ($family->getId() ?? 0),
				'scopeType' => $family->getScopeType(),
				'scopeId' => $family->getScopeId(),
				'slug' => $slug,
				'familyName' => $family->getFamilyName(),
				'category' => $family->getCategory(),
				'fallbackStack' => $family->getFallbackStack(),
				'fontDisplay' => $family->getFontDisplay(),
				'subsetMode' => $family->getSubsetMode(),
				'variants' => $family->getVariants(),
			];
		}

		return array_values($bySlug);
	}

	private function buildSiteCacheKey(int $siteId): string
	{
		$fontGen = $this->fontCacheManager->getGeneration(FontFamily::class);
		$groupGen = $this->fontCacheManager->getGeneration(SiteGroup::class);

		return sprintf('iikiti_fonts_site_%d_fg%d_gg%d', $siteId, $fontGen, $groupGen);
	}
}
