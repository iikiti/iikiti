<?php

declare(strict_types=1);

namespace iikiti\CMS\State\Provider\Delivery;

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Doctrine\DBAL\Connection;
use iikiti\CMS\ApiResource\Delivery\DeliveryContentResource;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Page;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\DigitalAssetRepository;
use iikiti\CMS\Repository\DigitalAssetVariantRepository;
use iikiti\CMS\Repository\Object\ContentTypeDefinitionRepository;
use iikiti\CMS\Repository\Object\CustomContentEntryRepository;
use iikiti\CMS\Repository\Object\PageRepository;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\Delivery\DeliveryAssetManifestBuilder;
use iikiti\CMS\Web\Delivery\DeliveryBlockTreeNormalizer;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * @implements ProviderInterface<DeliveryContentResource>
 */
final readonly class DeliveryContentProvider implements ProviderInterface
{
	private const string POSITIVE_INT_PATTERN = '/^[1-9][0-9]{0,18}$/D';
	private const int DEFAULT_LIMIT = 50;
	private const int MAX_LIMIT = 100;
	private const int MAX_SCAN_BATCH = 1000;

	public function __construct(
		private DeliveryRequestContext $deliveryContext,
		private PageRepository $pages,
		private ContentObjectAccessGuard $accessGuard,
		private DeliveryBlockTreeNormalizer $normalizer,
		private ?RequestStack $requestStack = null,
		private ?CustomContentEntryRepository $customEntries = null,
		private ?ContentTypeDefinitionRepository $contentTypes = null,
		private ?DigitalAssetRepository $assets = null,
		private ?DigitalAssetVariantRepository $variants = null,
		private ?DeliveryAssetManifestBuilder $manifestBuilder = null,
		private ?Connection $connection = null,
		private ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	/** @return DeliveryContentResource|list<DeliveryContentResource> */
	public function provide(Operation $operation, array $uriVariables = [], array $context = []): DeliveryContentResource|array
	{
		$site = $this->deliveryContext->requireSite();
		$locale = $this->deliveryContext->resolveLocale($site);
		$this->deliveryContext->markEdgeCandidateIfAnonymousRest();

		$siteId = (int) ($site->getId() ?? 0);
		$request = $this->requestStack?->getCurrentRequest();
		$includeAssets = false;
		$rawInclude = $request?->query->get('include');
		if (is_string($rawInclude) && '' !== trim($rawInclude)) {
			$parts = array_map('trim', explode(',', strtolower($rawInclude)));
			$includeAssets = in_array('assets', $parts, true);
		}
		$rawPreserve = strtolower(trim($request?->query->getString('preserveUserTokens', '') ?? ''));
		$preserveUserTokens = in_array($rawPreserve, ['1', 'true', 'yes'], true);

		if ($operation instanceof CollectionOperationInterface) {
			return $this->provideCollection($siteId, $locale, $includeAssets, $site, $preserveUserTokens);
		}

		$id = $uriVariables['id'] ?? null;
		$idStr = is_int($id) || is_string($id) ? trim((string) $id) : '';
		if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $idStr)) {
			throw new NotFoundHttpException('Content not found.');
		}

		$object = $this->pages->find($idStr);
		if (!$object instanceof Page && null !== $this->customEntries) {
			$object = $this->customEntries->find($idStr);
		}
		if (
			(!$object instanceof Page && !$object instanceof CustomContentEntry) ||
			(string) $object->getSiteId() !== (string) $siteId ||
			!$this->accessGuard->isPubliclyLive($object)
		) {
			throw new NotFoundHttpException('Content not found.');
		}

		$updatedMap = $this->loadUpdatedTimestamps([$object]);
		$fieldCache = [];
		$resource = $this->toResource($object, $locale, $siteId, $updatedMap, $fieldCache, $site, $preserveUserTokens);
		if ($includeAssets) {
			$this->attachIncludedAssets([$resource], $siteId);
		}

		return $resource;
	}

	/** @return list<DeliveryContentResource> */
	private function provideCollection(int $siteId, ?string $locale, bool $includeAssets, ?Site $site = null, bool $preserveUserTokens = false): array
	{
		if ($siteId > 0) {
			$this->deliveryContext->cacheTags()->addListing($siteId, 'page');
			$this->deliveryContext->cacheTags()->addListing($siteId, 'customcontententry');
		}

		$request = $this->requestStack?->getCurrentRequest();
		$rawPath = $request?->query->get('path');
		$pathFilter = is_string($rawPath) && '' !== trim($rawPath) ? trim($rawPath, '/') : null;

		$rawType = $request?->query->get('type');
		$typeFilter = is_string($rawType) && '' !== trim($rawType) ? strtolower(trim($rawType)) : null;

		$rawParent = $request?->query->get('parent');
		$parentFilter = null;
		if (is_string($rawParent) && '' !== trim($rawParent)) {
			$trimmedParent = trim($rawParent);
			if (1 !== preg_match(self::POSITIVE_INT_PATTERN, $trimmedParent)) {
				throw new BadRequestHttpException('Invalid parent filter.');
			}
			$parentFilter = $trimmedParent;
		}

		$rawTerm = $request?->query->get('term');
		$termFilter = is_string($rawTerm) && '' !== trim($rawTerm) ? mb_strtolower(trim($rawTerm)) : null;

		$updatedSince = null;
		$rawUpdatedSince = $request?->query->get('updatedSince');
		if (is_string($rawUpdatedSince) && '' !== trim($rawUpdatedSince)) {
			try {
				$updatedSince = new \DateTimeImmutable(trim($rawUpdatedSince));
			} catch (\Throwable $exception) {
				throw new BadRequestHttpException('Invalid updatedSince timestamp.', $exception);
			}
		}

		$limit = self::DEFAULT_LIMIT;
		$rawLimit = $request?->query->get('limit');
		if (null !== $rawLimit && '' !== $rawLimit) {
			if (!is_numeric($rawLimit)) {
				throw new BadRequestHttpException('Invalid limit parameter.');
			}
			$limit = max(1, min(self::MAX_LIMIT, (int) $rawLimit));
		}

		$cursor = $this->decodeCursor($request?->query->get('cursor'));

		$candidates = [];
		if (null === $typeFilter || 'page' === $typeFilter) {
			$criteria = ['site' => (string) $siteId];
			foreach ($this->pages->findBy($criteria, ['id' => 'DESC'], self::MAX_SCAN_BATCH) as $page) {
				if (!$this->accessGuard->isPubliclyLive($page)) {
					continue;
				}
				if (null !== $parentFilter && (string) ($page->getParentId() ?? '') !== $parentFilter) {
					continue;
				}
				if (null !== $pathFilter) {
					$pagePath = trim($page->getPagePath() ?? $page->getSlug() ?? '', '/');
					if ($pagePath !== $pathFilter) {
						continue;
					}
				}
				if (null !== $termFilter && !$this->matchesTerm($page->getTitle($locale), $page->getSlug() ?? '', $termFilter)) {
					continue;
				}
				$candidates[] = $page;
			}
		}

		if (
			null !== $this->customEntries &&
			(null === $typeFilter || str_starts_with($typeFilter, 'ct_'))
		) {
			$entryCriteria = ['site' => (string) $siteId];
			if (null !== $typeFilter && str_starts_with($typeFilter, 'ct_')) {
				$slug = substr($typeFilter, 3);
				if ('' !== $slug) {
					$entryCriteria['contentTypeSlug'] = $slug;
				}
			}
			foreach ($this->customEntries->findBy($entryCriteria, ['id' => 'DESC'], self::MAX_SCAN_BATCH) as $entry) {
				if (!$this->accessGuard->isPubliclyLive($entry)) {
					continue;
				}
				if (null !== $parentFilter) {
					continue;
				}
				if (null !== $pathFilter) {
					$entryPath = trim($entry->getPath() ?? $entry->getSlug() ?? '', '/');
					if ($entryPath !== $pathFilter) {
						continue;
					}
				}
				if (null !== $termFilter && !$this->matchesTerm($entry->getTitle(), $entry->getSlug() ?? '', $termFilter)) {
					continue;
				}
				$candidates[] = $entry;
			}
		}

		$updatedMap = $this->loadUpdatedTimestamps($candidates);

		// Sort deterministically by (updated_ts DESC, id DESC) for stable keyset pagination.
		usort($candidates, function (Page|CustomContentEntry $a, Page|CustomContentEntry $b) use ($updatedMap): int {
			$tsA = $this->effectiveTimestamp($a, $updatedMap);
			$tsB = $this->effectiveTimestamp($b, $updatedMap);
			if ($tsA !== $tsB) {
				return strcmp($tsB, $tsA);
			}

			return (int) ($b->getId() ?? 0) <=> (int) ($a->getId() ?? 0);
		});

		$filtered = [];
		foreach ($candidates as $item) {
			$ts = $this->effectiveTimestamp($item, $updatedMap);
			$id = (int) ($item->getId() ?? 0);
			if (null !== $updatedSince && $ts < $updatedSince->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)) {
				continue;
			}
			if (null !== $cursor) {
				$cursorTs = $cursor['ts'];
				$cursorId = $cursor['id'];
				if ($ts > $cursorTs || ($ts === $cursorTs && $id >= $cursorId)) {
					continue;
				}
			}
			$filtered[] = $item;
		}

		$hasMore = count($filtered) > $limit;
		$slice = array_slice($filtered, 0, $limit);
		$fieldCache = [];
		$resources = [];
		foreach ($slice as $item) {
			$resources[] = $this->toResource($item, $locale, $siteId, $updatedMap, $fieldCache, $site, $preserveUserTokens);
		}

		if ($includeAssets && [] !== $resources) {
			$this->attachIncludedAssets($resources, $siteId);
		}

		if ($hasMore && null !== $request) {
			$last = $slice[count($slice) - 1];
			$nextCursor = $this->encodeCursor(
				(int) ($last->getId() ?? 0),
				$this->effectiveTimestamp($last, $updatedMap),
			);
			$request->attributes->set('_iikiti_next_cursor', $nextCursor);
		}

		return $resources;
	}

	/**
	 * @param array<int,string>                $updatedMap
	 * @param array<string,array<string,true>> $fieldCache
	 */
	private function toResource(Page|CustomContentEntry $object, ?string $locale, int $siteId, array $updatedMap, array &$fieldCache, ?Site $site = null, bool $preserveUserTokens = false): DeliveryContentResource
	{
		$id = $object->getId();
		if (null !== $id) {
			$this->deliveryContext->cacheTags()->addObject($id);
		}

		$updatedAt = $this->effectiveTimestamp($object, $updatedMap);

		if ($object instanceof CustomContentEntry) {
			$contentType = $object->getLogicalObjectType();
			$properties = $this->extractPublicCustomProperties($object, $siteId, $fieldCache);

			return new DeliveryContentResource(
				id: (string) ($id ?? ''),
				type: $contentType,
				contentType: $contentType,
				path: $object->getPath() ?? $object->getSlug(),
				locale: $locale,
				availableLocales: null !== $locale ? [$locale] : [],
				title: $object->getTitle(),
				properties: $properties,
				blocks: [],
				regions: [],
				seo: $this->extractSeo($object),
				included: ['assetIds' => []],
				publishedAt: $object->getPublishAt()?->format(\DateTimeInterface::ATOM),
				updatedAt: $updatedAt,
			);
		}

		$rawTree = null !== $locale ? $object->getDynamicBlocksForLocale($locale, false) : null;
		$regionTree = is_array($rawTree) ? $rawTree : [];
		$normalized = $this->normalizer->normalizeRegions($regionTree, $locale, $siteId, false, $site, $object, $preserveUserTokens);
		$availableLocales = array_map(
			static fn (LocaleTag $tag): string => $tag->getTag(),
			$object->getSupportedContentLocales() ?? [],
		);

		return new DeliveryContentResource(
			id: (string) ($id ?? ''),
			type: 'page',
			contentType: 'page',
			path: $object->getPagePath() ?? $object->getSlug(),
			locale: $locale,
			availableLocales: $availableLocales,
			title: $object->getTitle($locale),
			properties: [],
			blocks: $normalized['blocks'],
			regions: $normalized['regions'],
			seo: $this->extractSeo($object),
			included: ['assetIds' => $normalized['assetIds']],
			publishedAt: $object->getPublishAt()?->format(\DateTimeInterface::ATOM),
			updatedAt: $updatedAt,
		);
	}

	/**
	 * @param array<string,array<string,true>> $fieldCache
	 *
	 * @return array<string,mixed>
	 */
	private function extractPublicCustomProperties(CustomContentEntry $entry, int $siteId, array &$fieldCache): array
	{
		$cacheKey = $siteId.':'.$entry->getContentTypeSlug();
		if (!array_key_exists($cacheKey, $fieldCache)) {
			$allowed = [];
			if (null !== $this->contentTypes) {
				$def = $this->contentTypes->findOneBy(['slug' => $entry->getContentTypeSlug(), 'site' => (string) $siteId]);
				if (!$def instanceof ContentTypeDefinition) {
					$def = $this->contentTypes->findOneBy(['slug' => $entry->getContentTypeSlug(), 'site' => '0']);
				}
				if ($def instanceof ContentTypeDefinition) {
					$rawFields = $def->getProperties()->get('fields')?->getValue();
					if (is_array($rawFields)) {
						foreach ($rawFields as $field) {
							if (!is_array($field)) {
								continue;
							}
							if (true === ($field['sensitive'] ?? false) || true === ($field['private'] ?? false)) {
								continue;
							}
							$name = $field['key'] ?? $field['name'] ?? null;
							if (is_string($name) && '' !== $name && !str_starts_with($name, '_')) {
								$allowed[$name] = true;
							}
						}
					}
				}
			}
			$fieldCache[$cacheKey] = $allowed;
		}
		$allowed = $fieldCache[$cacheKey];

		$result = [];
		foreach ($entry->getProperties() as $name => $prop) {
			if (str_starts_with($name, '_') || $prop->isSecret()) {
				continue;
			}
			if ([] !== $allowed && !isset($allowed[$name])) {
				continue;
			}
			if ('title' === $name && [] === $allowed) {
				$result[$name] = $prop->getValue();
				continue;
			}
			if ([] === $allowed) {
				continue;
			}
			$result[$name] = $prop->getValue();
		}

		return $result;
	}

	/** @return array<string,mixed> */
	private function extractSeo(DbObject $object): array
	{
		$seo = [];
		$props = $object->getProperties();
		foreach (['meta_description' => 'description', 'meta_title' => 'title', 'canonical_url' => 'canonicalUrl', 'og_image' => 'ogImage', 'noindex' => 'noindex'] as $propKey => $outKey) {
			$val = $props->get($propKey)?->getValue();
			if (null !== $val && '' !== $val) {
				$seo[$outKey] = $val;
			}
		}

		return $seo;
	}

	/**
	 * Batch-loads public DAM assets referenced across all returned resources
	 * and attaches them under `included.assets`.
	 *
	 * @param list<DeliveryContentResource> $resources
	 */
	private function attachIncludedAssets(array $resources, int $siteId): void
	{
		if (null === $this->assets || null === $this->variants || null === $this->manifestBuilder) {
			return;
		}

		$allIds = [];
		foreach ($resources as $resource) {
			$ids = $resource->included['assetIds'] ?? [];
			if (!is_array($ids)) {
				continue;
			}
			foreach ($ids as $id) {
				if (is_int($id) && $id > 0) {
					$allIds[$id] = $id;
				}
			}
		}
		if ([] === $allIds) {
			return;
		}

		$loaded = $this->assets->findBy(['id' => array_values($allIds)]);
		$visible = [];
		$visibleIds = [];
		$siteIdStr = (string) $siteId;
		foreach ($loaded as $asset) {
			if ($asset->isEffectivelyPrivate() || !$this->accessGuard->isPubliclyLive($asset)) {
				continue;
			}
			if (!in_array((string) $asset->getSiteId(), ['0', $siteIdStr], true)) {
				continue;
			}
			$assetId = $asset->getId();
			if (null === $assetId) {
				continue;
			}
			$visible[(int) $assetId] = $asset;
			$visibleIds[] = (int) $assetId;
			$this->deliveryContext->cacheTags()->addObject($assetId);
		}

		if ([] === $visibleIds) {
			return;
		}

		$variantsByAsset = [];
		foreach ($this->variants->findByAssetIds($visibleIds) as $variant) {
			$ownerId = $variant->getAsset()->getId();
			if (null !== $ownerId) {
				$variantsByAsset[(int) $ownerId][] = $variant;
			}
		}

		$manifests = [];
		foreach ($visible as $intId => $asset) {
			$manifests[(string) $intId] = $this->manifestBuilder->build($asset, $variantsByAsset[$intId] ?? []);
		}

		foreach ($resources as $resource) {
			$ids = $resource->included['assetIds'] ?? [];
			$attached = [];
			if (is_array($ids)) {
				foreach ($ids as $id) {
					$key = (string) $id;
					if (isset($manifests[$key])) {
						$attached[$key] = $manifests[$key];
					}
				}
			}
			$resource->included['assets'] = $attached;
		}
	}

	/**
	 * Loads `content_publishing_states.updated_at` in one query, falling back
	 * gracefully to `objects.created_date` on test schemas without the table.
	 *
	 * @param list<Page|CustomContentEntry> $objects
	 *
	 * @return array<int,string>
	 */
	private function loadUpdatedTimestamps(array $objects): array
	{
		if (null === $this->connection || [] === $objects) {
			return [];
		}

		$ids = [];
		foreach ($objects as $obj) {
			$id = $obj->getId();
			if (null !== $id && ctype_digit((string) $id)) {
				$ids[(int) $id] = (int) $id;
			}
		}
		if ([] === $ids) {
			return [];
		}

		$table = null !== $this->tableNames ? $this->tableNames->resolve('content_publishing_states') : 'content_publishing_states';
		try {
			$placeholders = implode(',', array_fill(0, count($ids), '?'));
			$rows = $this->connection->fetchAllAssociative(
				sprintf('SELECT object_id, updated_at FROM %s WHERE object_id IN (%s)', $table, $placeholders),
				array_values($ids),
			);
		} catch (\Throwable) {
			return [];
		}

		$map = [];
		foreach ($rows as $row) {
			$oid = isset($row['object_id']) ? (int) $row['object_id'] : 0;
			$rawTs = $row['updated_at'] ?? null;
			if ($oid > 0 && is_string($rawTs) && '' !== $rawTs) {
				try {
					$map[$oid] = new \DateTimeImmutable($rawTs)->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
				} catch (\Throwable) {
					// Ignore malformed timestamp; caller falls back to created_date.
				}
			}
		}

		return $map;
	}

	/** @param array<int,string> $updatedMap */
	private function effectiveTimestamp(DbObject $object, array $updatedMap): string
	{
		$id = (int) ($object->getId() ?? 0);
		if ($id > 0 && isset($updatedMap[$id])) {
			return $updatedMap[$id];
		}

		$created = $object->getCreatedDate();

		return null !== $created ?
			\DateTimeImmutable::createFromInterface($created)->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM) :
			'1970-01-01T00:00:00+00:00';
	}

	private function matchesTerm(string $title, string $slug, string $termLower): bool
	{
		return str_contains(mb_strtolower($title), $termLower) || str_contains(mb_strtolower($slug), $termLower);
	}

	/** @return array{id:int,ts:string}|null */
	private function decodeCursor(mixed $raw): ?array
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return null;
		}
		$decoded = base64_decode(strtr(trim($raw), '-_', '+/'), true);
		if (false === $decoded) {
			throw new BadRequestHttpException('Invalid pagination cursor.');
		}
		try {
			$data = json_decode($decoded, true, 4, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid pagination cursor.', $exception);
		}
		if (!is_array($data) || !isset($data['id'], $data['ts']) || !is_int($data['id']) || !is_string($data['ts']) || $data['id'] <= 0) {
			throw new BadRequestHttpException('Invalid pagination cursor.');
		}

		return ['id' => $data['id'], 'ts' => $data['ts']];
	}

	private function encodeCursor(int $id, string $ts): string
	{
		return rtrim(strtr(base64_encode(json_encode(['id' => $id, 'ts' => $ts], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
	}
}
