<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\RelatedContent\Cache\RelatedCandidateCache;
use iikiti\Extension\RelatedContent\Contract\RelatedCandidate;
use iikiti\Extension\RelatedContent\Contract\RelatedItemsProviderInterface;
use iikiti\Extension\RelatedContent\Contract\RelatedQuery;
use iikiti\Extension\RelatedContent\Contract\RelatedResult;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Provider\CuratedLinksProvider;
use iikiti\Extension\RelatedContent\RelatedContentBundle;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Orchestrates zero-query related & complementary ("goes with") recommendations.
 *
 * Security invariants:
 * - Caches only viewer-independent `{id, type}` candidate lists (`RelatedCandidateCache`).
 * - Disables Doctrine `SiteFilter` only around the batch entity load so cross-site
 *   granted DAM assets reach `RelatedSiteScope`, which is the single fail-closed authority.
 * - Always re-applies `PublishedContentContext::runLiveOnly()`, `RelatedSiteScope`,
 *   presenter `isEligible()`, and batched viewer ACL (`RelatedItemAccessFilter`) at hydration time.
 */
final readonly class RelatedContentService
{
	/** @var list<string> */
	public const DEFAULT_ALLOWED_TYPES = ['page', 'customcontententry', 'uploadeddigitalasset', 'externaldigitalasset', 'product', 'event'];

	public const MAX_LIMIT = 24;

	/** @var list<RelatedItemsProviderInterface> */
	private array $providers;

	/**
	 * @param iterable<RelatedItemsProviderInterface> $providers
	 */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private ContentObjectAccessGuard $accessGuard,
		private PublishedContentContext $publishedContext,
		private RelatedCandidateCache $candidateCache,
		private RelatedSiteScope $siteScope,
		private RelatedItemAccessFilter $accessFilter,
		private RelatedPresenterRegistry $presenterRegistry,
		private CuratedLinksProvider $curatedLinksProvider,
		#[AutowireIterator('iikiti.related_content.provider')]
		iterable $providers = [],
		private LoggerInterface $logger = new NullLogger(),
		private ?ProfilerTimer $profilerTimer = null,
	) {
		$list = is_array($providers) ? array_values($providers) : iterator_to_array($providers, false);
		usort($list, static fn (RelatedItemsProviderInterface $a, RelatedItemsProviderInterface $b): int => $b->getPriority() <=> $a->getPriority());
		$this->providers = $list;
	}

	/**
	 * @param list<string>|null $allowedTypes
	 */
	public function resolve(
		int $sourceObjectId,
		RelationKind $kind,
		int $limit = 6,
		?array $allowedTypes = null,
		?User $viewer = null,
		?Site $site = null,
		bool $includeAttribution = false,
	): RelatedResult {
		$resolvedLimit = max(1, min(self::MAX_LIMIT, $limit));
		$resolvedSite = $site ?? (SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null);
		$siteId = null !== $resolvedSite?->getId() ? (int) $resolvedSite->getId() : 0;

		if ($sourceObjectId <= 0 || $siteId <= 0) {
			return new RelatedResult($sourceObjectId, $kind, [], null, false);
		}

		if (!$this->activationChecker->isActiveForSite(RelatedContentBundle::PLUGIN_SLUG, $resolvedSite)) {
			return new RelatedResult($sourceObjectId, $kind, [], null, false);
		}

		$run = function () use ($sourceObjectId, $kind, $resolvedLimit, $allowedTypes, $viewer, $resolvedSite, $siteId, $includeAttribution): RelatedResult {
			try {
				$source = $this->findWithoutSiteFilter($sourceObjectId);
				if (!$source instanceof DbObject || !$this->siteScope->isAllowed($source, $siteId)) {
					return new RelatedResult($sourceObjectId, $kind, [], null, false);
				}

				if (!$this->accessGuard->canView($viewer, $source, $resolvedSite)) {
					return new RelatedResult($sourceObjectId, $kind, [], null, false);
				}

				$effectiveTypes = $this->resolveEffectiveTypes($allowedTypes);
				if ([] === $effectiveTypes) {
					return new RelatedResult($sourceObjectId, $kind, [], $includeAttribution ? [] : null, true);
				}

				$sourceType = DbObjectTypeResolver::resolve($source, $this->entityManager);
				$matchingProviders = $this->providersForKind($kind);
				$providerKeys = array_map(static fn (RelatedItemsProviderInterface $p): string => $p->getKey(), $matchingProviders);

				$cacheKey = $this->candidateCache->buildKey($siteId, $sourceType, $sourceObjectId, $kind, $effectiveTypes, $providerKeys);
				$candidates = $this->candidateCache->get($cacheKey);
				if (null === $candidates) {
					$query = new RelatedQuery(
						siteId: $siteId,
						sourceObjectId: $sourceObjectId,
						sourceObjectType: $sourceType,
						kind: $kind,
						limit: RelatedCandidateCache::OVERFETCH_LIMIT,
						allowedTypes: $effectiveTypes,
					);
					$candidates = $this->publishedContext->runLiveOnly(fn (): array => $this->mergeProviders($query, $matchingProviders));
					$this->candidateCache->set($cacheKey, $candidates);
				}

				if ([] === $candidates) {
					return new RelatedResult($sourceObjectId, $kind, [], $includeAttribution ? [] : null, true);
				}

				$allowedTypeSet = array_fill_keys($effectiveTypes, true);

				return $this->publishedContext->runLiveOnly(function () use (
					$sourceObjectId,
					$kind,
					$resolvedLimit,
					$candidates,
					$allowedTypeSet,
					$siteId,
					$viewer,
					$resolvedSite,
					$includeAttribution,
				): RelatedResult {
					$ids = array_values(array_unique(array_map(static fn (RelatedCandidate $c): int => $c->objectId, $candidates)));
					$entities = $this->findManyWithoutSiteFilter($ids);
					$entityById = [];
					foreach ($entities as $entity) {
						$eid = $entity->getId();
						if (null !== $eid) {
							$entityById[(int) $eid] = $entity;
						}
					}

					// Preserve candidate tier order while batch-filtering site scope + eligibility + ACL
					$orderedObjects = [];
					$candidateById = [];
					foreach ($candidates as $candidate) {
						if (!isset($allowedTypeSet[$candidate->objectType])) {
							continue;
						}
						$entity = $entityById[$candidate->objectId] ?? null;
						if (!$entity instanceof DbObject) {
							continue;
						}
						$orderedObjects[] = $entity;
						$candidateById[$candidate->objectId] = $candidate;
					}

					$siteScoped = $this->siteScope->filterAllowed($orderedObjects, $siteId);
					$eligible = array_values(array_filter(
						$siteScoped,
						fn (DbObject $obj): bool => $this->presenterRegistry->isEligible($obj),
					));
					$visible = $this->accessFilter->filter($eligible, $viewer, $resolvedSite);
					$trimmed = array_slice($visible, 0, $resolvedLimit);

					$itemsById = [];
					$byPresenter = [];
					foreach ($trimmed as $obj) {
						$objType = DbObjectTypeResolver::resolve($obj, $this->entityManager);
						$presenter = $this->presenterRegistry->resolve($objType);
						if (null === $presenter) {
							continue;
						}
						$pid = spl_object_id($presenter);
						$byPresenter[$pid]['presenter'] = $presenter;
						$byPresenter[$pid]['objects'][] = $obj;
					}
					foreach ($byPresenter as $bucket) {
						$presented = $bucket['presenter']->presentMany($bucket['objects']);
						foreach ($presented as $oid => $view) {
							$itemsById[$oid] = $view;
						}
					}

					$items = [];
					$debug = $includeAttribution ? [] : null;
					foreach ($trimmed as $obj) {
						$oid = (int) $obj->getId();
						if (!isset($itemsById[$oid])) {
							continue;
						}
						$items[] = $itemsById[$oid];
						if (null !== $debug && isset($candidateById[$oid])) {
							$debug[] = $candidateById[$oid]->toCacheArray();
						}
					}

					return new RelatedResult($sourceObjectId, $kind, $items, $debug, true);
				});
			} catch (\Throwable $exception) {
				$this->logger->warning('Related content resolution failed; returning empty result: '.$exception->getMessage(), [
					'sourceObjectId' => $sourceObjectId,
					'kind' => $kind->value,
					'siteId' => $siteId,
				]);

				return new RelatedResult($sourceObjectId, $kind, [], null, true);
			}
		};

		return null !== $this->profilerTimer ?
			$this->profilerTimer->measure('iikiti.related_content.resolve', $run, 'related_content') :
			$run();
	}

	private function findWithoutSiteFilter(int $id): ?DbObject
	{
		return UnscopedDbObjectLoader::loadOne($this->entityManager, $id);
	}

	/**
	 * @param list<int> $ids
	 *
	 * @return list<DbObject>
	 */
	private function findManyWithoutSiteFilter(array $ids): array
	{
		return UnscopedDbObjectLoader::loadMany($this->entityManager, $ids);
	}

	/**
	 * @param list<RelatedItemsProviderInterface> $providers
	 *
	 * @return list<RelatedCandidate>
	 */
	private function mergeProviders(RelatedQuery $query, array $providers): array
	{
		$excluded = array_fill_keys($this->curatedLinksProvider->findExcludedIds($query->siteId, $query->sourceObjectId), true);
		$excluded[$query->sourceObjectId] = true;
		$allowedTypeSet = array_fill_keys($query->allowedTypes, true);

		$seen = [];
		$merged = [];

		foreach ($providers as $provider) {
			$key = $provider->getKey();
			$runProvider = function () use ($provider, $query, $key): array {
				try {
					return $provider->findCandidates($query);
				} catch (\Throwable $exception) {
					$this->logger->warning(sprintf('Related content provider "%s" failed: %s', $key, $exception->getMessage()), [
						'sourceObjectId' => $query->sourceObjectId,
						'kind' => $query->kind->value,
					]);

					return [];
				}
			};
			$candidates = null !== $this->profilerTimer ?
				$this->profilerTimer->measure('iikiti.related_content.provider.'.$key, $runProvider, 'related_content') :
				$runProvider();

			foreach ($candidates as $candidate) {
				$id = $candidate->objectId;
				$type = strtolower($candidate->objectType);
				if ($id <= 0 || isset($excluded[$id]) || isset($seen[$id]) || !isset($allowedTypeSet[$type])) {
					continue;
				}
				$seen[$id] = true;
				$merged[] = new RelatedCandidate($id, $type, $candidate->source, $candidate->score);
				if (count($merged) >= RelatedCandidateCache::OVERFETCH_LIMIT) {
					return $merged;
				}
			}
		}

		return $merged;
	}

	/**
	 * @return list<RelatedItemsProviderInterface>
	 */
	private function providersForKind(RelationKind $kind): array
	{
		return array_values(array_filter(
			$this->providers,
			static fn (RelatedItemsProviderInterface $p): bool => in_array($kind, $p->getRelationKinds(), true),
		));
	}

	/**
	 * @param list<string>|null $requested
	 *
	 * @return list<string>
	 */
	private function resolveEffectiveTypes(?array $requested): array
	{
		$source = null !== $requested && [] !== $requested ? $requested : self::DEFAULT_ALLOWED_TYPES;

		return $this->presenterRegistry->getSupportedTypes($source);
	}
}
