<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery;

use iikiti\CMS\Cache\Tag\RequestCacheTagCollector;
use iikiti\CMS\Content\Publishing\ContentObjectAccessGuard;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\ReusableBlock;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\ReusableBlockRepository;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\Query\QueryDefinition;
use iikiti\CMS\Web\BlockEditor\Query\QueryExecutor;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Normalizes stored block trees for the read-only Headless Delivery API:
 * - Strips internal and editor-only keys (cacheMode, cacheGroupId, _editor, etc.).
 * - Extracts props from `content` (with legacy `props` fallback), allowlists
 *   declared `contentFields` (by `key`, with legacy `name` fallback), allowlists
 *   `style` against declared `styleFields`, and allowlists `element` (`id`, `cssClass`).
 * - Dispatches leaf props through custom `DeliveryBlockSerializerInterface` services.
 * - Handles node-level expansion for `synced_component` and `query` directly with
 *   shared recursion depth, total node budget, cycle guards, and asset ID collection.
 */
final readonly class DeliveryBlockTreeNormalizer
{
	private const int MAX_DEPTH = 16;
	private const int MAX_NODES = 500;
	private const int MAX_QUERY_LIMIT = 50;
	private const array ALLOWED_ELEMENT_KEYS = ['id' => true, 'cssClass' => true];

	public function __construct(
		private ?BlockTypeRegistry $blockTypes = null,
		#[AutowireLocator('iikiti.delivery_block_serializer', indexAttribute: 'block_type')]
		private ?ContainerInterface $serializers = null,
		private ?ReusableBlockRepository $reusableBlocks = null,
		private ?QueryExecutor $queryExecutor = null,
		private ?ContentObjectAccessGuard $accessGuard = null,
		private ?PublishedContentContext $publishedContext = null,
		private ?RequestCacheTagCollector $cacheTags = null,
		private ?DynamicVariableResolver $dynamicVariables = null,
	) {
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return array{blocks:list<array<string,mixed>>,assetIds:list<int>}
	 */
	public function normalize(
		array $nodes,
		?string $locale = null,
		?int $siteId = null,
		bool $useDrafts = false,
		?Site $site = null,
		?DbObject $sourceObject = null,
		bool $preserveUserTokens = false,
	): array {
		$assetIds = [];
		$nodeCount = 0;
		$visitedComponents = [];
		$visitedQueries = [];
		$prefetched = $this->prefetchSyncedComponents($nodes, $siteId);
		$tokenContext = $this->warmDeliveryTokens($nodes, $prefetched, $site, $sourceObject, $locale, $preserveUserTokens, $useDrafts);
		$blocks = $this->normalizeNodes($nodes, $locale, $siteId, $useDrafts, 0, $nodeCount, $assetIds, $visitedComponents, $visitedQueries, $prefetched, $tokenContext);

		return [
			'blocks' => $blocks,
			'assetIds' => array_keys($assetIds),
		];
	}

	/**
	 * Normalizes a region-keyed block tree while preserving region names and
	 * also returning a backward-compatible flattened `blocks` list.
	 *
	 * @param array<string,mixed> $regionTree
	 *
	 * @return array{regions:array<string,list<array<string,mixed>>>,blocks:list<array<string,mixed>>,assetIds:list<int>}
	 */
	public function normalizeRegions(
		array $regionTree,
		?string $locale = null,
		?int $siteId = null,
		bool $useDrafts = false,
		?Site $site = null,
		?DbObject $sourceObject = null,
		bool $preserveUserTokens = false,
	): array {
		$assetIds = [];
		$nodeCount = 0;
		$visitedComponents = [];
		$visitedQueries = [];
		$regions = [];
		$flatBlocks = [];
		$allNodes = [];
		foreach ($regionTree as $regionNodes) {
			if (is_array($regionNodes)) {
				foreach ($regionNodes as $n) {
					if (is_array($n)) {
						$allNodes[] = $n;
					}
				}
			}
		}
		$prefetched = $this->prefetchSyncedComponents($allNodes, $siteId);
		$tokenContext = $this->warmDeliveryTokens($allNodes, $prefetched, $site, $sourceObject, $locale, $preserveUserTokens, $useDrafts);

		foreach ($regionTree as $regionName => $regionNodes) {
			if (!is_array($regionNodes)) {
				continue;
			}
			/** @var list<array<string,mixed>> $list */
			$list = array_values(array_filter($regionNodes, 'is_array'));
			$normalized = $this->normalizeNodes($list, $locale, $siteId, $useDrafts, 0, $nodeCount, $assetIds, $visitedComponents, $visitedQueries, $prefetched, $tokenContext);
			$regions[$regionName] = $normalized;
			foreach ($normalized as $block) {
				$flatBlocks[] = $block;
			}
		}

		return [
			'regions' => $regions,
			'blocks' => $flatBlocks,
			'assetIds' => array_keys($assetIds),
		];
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param array<int,true>           $assetIds
	 * @param array<int,true>           $visitedComponents
	 * @param array<string,true>        $visitedQueries
	 * @param array<int,ReusableBlock>  $prefetchedComponents
	 *
	 * @return list<array<string,mixed>>
	 */
	private function normalizeNodes(
		array $nodes,
		?string $locale,
		?int $siteId,
		bool $useDrafts,
		int $depth,
		int &$nodeCount,
		array &$assetIds,
		array &$visitedComponents,
		array &$visitedQueries,
		array $prefetchedComponents = [],
		?DynamicVariableContext $tokenContext = null,
	): array {
		if ($depth >= self::MAX_DEPTH) {
			return [];
		}

		$result = [];
		foreach ($nodes as $node) {
			if ($nodeCount >= self::MAX_NODES) {
				break;
			}
			$type = is_string($node['type'] ?? null) ? trim($node['type']) : '';
			if ('' === $type) {
				continue;
			}
			++$nodeCount;

			$rawProps = is_array($node['content'] ?? null) ?
				$node['content'] :
				(is_array($node['props'] ?? null) ? $node['props'] : []);
			$props = $this->normalizeProps($type, $rawProps, $locale, $assetIds);
			if (null !== $tokenContext && null !== $this->dynamicVariables) {
				$props = $this->resolveTokensInProps($props, $type, $tokenContext);
			}

			$clean = [
				'id' => is_string($node['id'] ?? null) ? $node['id'] : null,
				'type' => $type,
				'props' => $props,
			];

			$style = $this->normalizeStyle($type, $node['style'] ?? null);
			if ([] !== $style) {
				$clean['style'] = $style;
			}

			$element = $this->normalizeElement($node['element'] ?? null);
			if ([] !== $element) {
				$clean['element'] = $element;
			}

			$bindings = $this->normalizeBindings($node['bindings'] ?? null);
			if ([] !== $bindings) {
				$clean['bindings'] = $bindings;
			}

			// Node-level expansion: synced_component (batch-prefetched, cycle guard & shared budget).
			if ('synced_component' === $type && null !== $siteId && $siteId > 0) {
				$componentId = $this->positiveInt($props['componentId'] ?? $rawProps['componentId'] ?? null);
				if (null !== $componentId && !isset($visitedComponents[$componentId])) {
					$component = $prefetchedComponents[$componentId] ?? null;
					if ($component instanceof ReusableBlock && $component->isSynced() && $this->isComponentVisible($component, $useDrafts)) {
						if (null !== $component->getId()) {
							$this->cacheTags?->addObject($component->getId());
						}
						$rawTree = $useDrafts ? $component->getBlocksDraft() : $component->getBlocks();
						$compNodes = [];
						if (is_array($rawTree)) {
							foreach ($rawTree as $regionList) {
								foreach ($regionList as $compNode) {
									$compNodes[] = $compNode;
								}
							}
						}
						$visitedComponents[$componentId] = true;
						$clean['children'] = $this->normalizeNodes(
							$compNodes,
							$locale,
							$siteId,
							$useDrafts,
							$depth + 1,
							$nodeCount,
							$assetIds,
							$visitedComponents,
							$visitedQueries,
							$prefetchedComponents,
							$tokenContext,
						);
						unset($visitedComponents[$componentId]);
					}
				}
			} elseif ('query' === $type) {
				$childNodes = is_array($node['children'] ?? null) && array_is_list($node['children']) ?
					array_values(array_filter($node['children'], 'is_array')) :
					[];
				/** @var list<array<string,mixed>> $childNodes */
				$clean['children'] = $this->normalizeNodes(
					$childNodes,
					$locale,
					$siteId,
					$useDrafts,
					$depth + 1,
					$nodeCount,
					$assetIds,
					$visitedComponents,
					$visitedQueries,
					$prefetchedComponents,
					null, // Do not wipe item-scoped `{{entry.*}}` tokens on query child templates.
				);
				$queryKey = is_string($node['id'] ?? null) && '' !== $node['id'] ? $node['id'] : 'q:'.$depth.':'.$nodeCount;
				if (null !== $this->queryExecutor && !isset($visitedQueries[$queryKey])) {
					$visitedQueries[$queryKey] = true;
					$clean['items'] = $this->resolveQueryItems($rawProps, $siteId, $useDrafts);
					unset($visitedQueries[$queryKey]);
				}
			} elseif (is_array($node['children'] ?? null) && array_is_list($node['children'])) {
				/** @var list<array<string,mixed>> $childNodes */
				$childNodes = array_values(array_filter($node['children'], 'is_array'));
				$clean['children'] = $this->normalizeNodes(
					$childNodes,
					$locale,
					$siteId,
					$useDrafts,
					$depth + 1,
					$nodeCount,
					$assetIds,
					$visitedComponents,
					$visitedQueries,
					$prefetchedComponents,
					$tokenContext,
				);
			}

			$result[] = $clean;
		}

		return $result;
	}

	/**
	 * @param array<string,mixed> $rawProps
	 * @param array<int,true>     $assetIds
	 *
	 * @return array<string,mixed>
	 */
	private function normalizeProps(string $type, array $rawProps, ?string $locale, array &$assetIds): array
	{
		if (null !== $this->serializers && $this->serializers->has($type)) {
			$serializer = $this->serializers->get($type);
			if ($serializer instanceof DeliveryBlockSerializerInterface) {
				$props = $this->stripUnderscoreKeys($serializer->serializeProps($rawProps, $locale), 0);
				$this->extractAssetIds($props, $assetIds, 0);

				return $props;
			}
		}

		$allowedKeys = $this->allowedPropKeys($type);
		$filtered = [];
		foreach ($rawProps as $key => $value) {
			if (str_starts_with($key, '_')) {
				continue;
			}
			if (!isset($allowedKeys[$key])) {
				continue;
			}
			$filtered[$key] = is_array($value) ? $this->stripUnderscoreKeys($value, 1) : $value;
		}

		$this->extractAssetIds($filtered, $assetIds, 0);

		return $filtered;
	}

	/** @return array<string,mixed> */
	private function normalizeStyle(string $type, mixed $rawStyle): array
	{
		if (!is_array($rawStyle) || [] === $rawStyle) {
			return [];
		}

		$allowed = $this->allowedStyleKeys($type);
		if ([] === $allowed) {
			return [];
		}

		$result = [];
		foreach ($rawStyle as $breakpoint => $styles) {
			if (!is_string($breakpoint) || str_starts_with($breakpoint, '_') || !is_array($styles)) {
				continue;
			}
			$cleanBreakpoint = [];
			foreach ($styles as $key => $value) {
				if (!is_string($key) || str_starts_with($key, '_') || !isset($allowed[$key])) {
					continue;
				}
				if (is_scalar($value)) {
					$cleanBreakpoint[$key] = $value;
				}
			}
			if ([] !== $cleanBreakpoint) {
				$result[$breakpoint] = $cleanBreakpoint;
			}
		}

		return $result;
	}

	/** @return array<string,string> */
	private function normalizeElement(mixed $rawElement): array
	{
		if (!is_array($rawElement) || [] === $rawElement) {
			return [];
		}

		$clean = [];
		foreach ($rawElement as $key => $value) {
			if (!is_string($key) || !isset(self::ALLOWED_ELEMENT_KEYS[$key]) || !is_string($value)) {
				continue;
			}
			$trimmed = trim($value);
			if ('' !== $trimmed) {
				$clean[$key] = $trimmed;
			}
		}

		return $clean;
	}

	/** @return array<string,true> */
	private function allowedPropKeys(string $type): array
	{
		$def = $this->blockTypes?->get($type);
		if (null === $def) {
			return [];
		}

		$keys = [];
		foreach ($def->contentFields as $field) {
			$fieldKey = $field['key'] ?? $field['name'] ?? null;
			if (is_string($fieldKey) && '' !== $fieldKey) {
				$keys[$fieldKey] = true;
			}
		}

		return $keys;
	}

	/** @return array<string,true> */
	private function allowedStyleKeys(string $type): array
	{
		$def = $this->blockTypes?->get($type);
		if (null === $def) {
			return [];
		}

		$keys = [];
		foreach ($def->styleFields as $field) {
			$fieldKey = $field['key'] ?? $field['name'] ?? null;
			if (is_string($fieldKey) && '' !== $fieldKey) {
				$keys[$fieldKey] = true;
			}
		}

		return $keys;
	}

	private function isComponentVisible(ReusableBlock $component, bool $useDrafts): bool
	{
		if ($useDrafts) {
			return true;
		}
		if (null !== $this->accessGuard) {
			return $this->accessGuard->isPubliclyLive($component);
		}

		return true === $component->isPublished();
	}

	/**
	 * @param array<string,mixed> $rawProps
	 *
	 * @return list<array<string,mixed>>
	 */
	private function resolveQueryItems(array $rawProps, ?int $siteId, bool $useDrafts): array
	{
		// Fail closed on missing site scope so ObjectsQuerySource never queries across tenants.
		if (null === $this->queryExecutor || null === $siteId || $siteId <= 0) {
			return [];
		}

		$source = is_string($rawProps['source'] ?? null) ? trim($rawProps['source']) : 'objects';
		if ('' === $source || !$this->queryExecutor->hasSource($source)) {
			return [];
		}

		$limit = isset($rawProps['limit']) && is_numeric($rawProps['limit']) ?
			max(1, min(self::MAX_QUERY_LIMIT, (int) $rawProps['limit'])) :
			10;

		try {
			$definition = QueryDefinition::fromArray(array_replace($rawProps, [
				'source' => $source,
				'limit' => $limit,
			]));
			$exec = fn (): array => $this->queryExecutor->execute($definition, $siteId);
			$rows = (!$useDrafts && null !== $this->publishedContext) ?
				$this->publishedContext->runLiveOnly($exec) :
				$exec();
		} catch (\Throwable) {
			return [];
		}

		$allowedPublicKeys = ['id' => true, 'type' => true, 'title' => true, 'slug' => true, 'path' => true, 'url' => true, 'excerpt' => true, 'publishedAt' => true];
		$clean = [];
		foreach ($rows as $row) {
			if (!is_array($row)) {
				continue;
			}
			$item = [];
			foreach ($row as $key => $value) {
				if (!is_string($key) || !isset($allowedPublicKeys[$key])) {
					continue;
				}
				if (is_scalar($value) || null === $value) {
					$item[$key] = $value;
				}
			}
			if ([] !== $item) {
				$clean[] = $item;
			}
		}

		return $clean;
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return array<int,ReusableBlock>
	 */
	private function prefetchSyncedComponents(array $nodes, ?int $siteId): array
	{
		if (null === $this->reusableBlocks || null === $siteId || $siteId <= 0) {
			return [];
		}

		$ids = [];
		$this->collectSyncedComponentIds($nodes, $ids, 0);
		if ([] === $ids) {
			return [];
		}

		return $this->reusableBlocks->findByIdsForSite(array_values($ids), $siteId);
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param array<int,int>            $ids
	 */
	private function collectSyncedComponentIds(array $nodes, array &$ids, int $depth): void
	{
		if ($depth >= self::MAX_DEPTH) {
			return;
		}
		foreach ($nodes as $node) {
			if ('synced_component' === ($node['type'] ?? null)) {
				$rawProps = is_array($node['content'] ?? null) ?
					$node['content'] :
					(is_array($node['props'] ?? null) ? $node['props'] : []);
				$id = $this->positiveInt($rawProps['componentId'] ?? null);
				if (null !== $id) {
					$ids[$id] = $id;
				}
			}
			if (is_array($node['children'] ?? null) && array_is_list($node['children'])) {
				/** @var list<array<string,mixed>> $children */
				$children = array_values(array_filter($node['children'], 'is_array'));
				$this->collectSyncedComponentIds($children, $ids, $depth + 1);
			}
		}
	}

	/** @return array<string,string> */
	private function normalizeBindings(mixed $rawBindings): array
	{
		if (!is_array($rawBindings) || [] === $rawBindings) {
			return [];
		}
		$clean = [];
		foreach ($rawBindings as $propKey => $fieldPath) {
			if (!is_string($propKey) || str_starts_with($propKey, '_') || !is_string($fieldPath)) {
				continue;
			}
			$trimmed = trim($fieldPath);
			if ('' !== $trimmed && !str_starts_with($trimmed, '_')) {
				$clean[$propKey] = $trimmed;
			}
		}

		return $clean;
	}

	private function positiveInt(mixed $value): ?int
	{
		if (is_int($value)) {
			return $value > 0 ? $value : null;
		}
		if (is_string($value) && ctype_digit($value)) {
			$int = (int) $value;

			return $int > 0 ? $int : null;
		}

		return null;
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return array<mixed>
	 */
	private function stripUnderscoreKeys(array $data, int $depth): array
	{
		if ($depth >= self::MAX_DEPTH) {
			return [];
		}

		$clean = [];
		foreach ($data as $key => $value) {
			if (is_string($key) && str_starts_with($key, '_')) {
				continue;
			}
			$clean[$key] = is_array($value) ? $this->stripUnderscoreKeys($value, $depth + 1) : $value;
		}

		return $clean;
	}

	/**
	 * @param array<int,true> $assetIds
	 */
	private function extractAssetIds(mixed $value, array &$assetIds, int $depth): void
	{
		if ($depth >= self::MAX_DEPTH || !is_array($value)) {
			return;
		}
		if (isset($value['assetId']) && (is_int($value['assetId']) || (is_string($value['assetId']) && ctype_digit($value['assetId'])))) {
			$id = (int) $value['assetId'];
			if ($id > 0) {
				$assetIds[$id] = true;
			}
		}
		foreach ($value as $item) {
			if (is_array($item)) {
				$this->extractAssetIds($item, $assetIds, $depth + 1);
			}
		}
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param array<int,ReusableBlock>  $prefetchedComponents
	 */
	private function warmDeliveryTokens(
		array $nodes,
		array $prefetchedComponents,
		?Site $site,
		?DbObject $sourceObject,
		?string $locale,
		bool $preserveUserTokens,
		bool $useDrafts = false,
	): ?DynamicVariableContext {
		if (null === $this->dynamicVariables || null === $site) {
			return null;
		}

		$allNodes = $nodes;
		foreach ($prefetchedComponents as $component) {
			if (!$component->isSynced() || !$this->isComponentVisible($component, $useDrafts)) {
				continue;
			}
			$rawTree = ($useDrafts ? $component->getBlocksDraft() : $component->getBlocks()) ?? [];
			foreach ($rawTree as $regionList) {
				foreach ($regionList as $compNode) {
					$allNodes[] = $compNode;
				}
			}
		}

		$context = new DynamicVariableContext(
			site: $site,
			object: $sourceObject,
			item: null,
			user: null,
			now: $this->publishedContext?->getAsOf(),
			publishScope: $this->publishedContext?->getMode(),
			locale: $locale,
			deliveryMode: true,
			editorMode: false,
			preserveUserTokens: $preserveUserTokens,
		);

		$this->dynamicVariables->warmForTree($allNodes, $site, $context, null, $this->cacheTags);

		return $context;
	}

	/**
	 * @param array<string,mixed> $props
	 *
	 * @return array<string,mixed>
	 */
	private function resolveTokensInProps(array $props, string $blockType, DynamicVariableContext $context): array
	{
		if (null === $this->dynamicVariables) {
			return $props;
		}

		$isHtmlBlock = in_array($blockType, ['text', 'richtext', 'inline_text'], true);
		foreach ($props as $key => $value) {
			$keyStr = strtolower($key);
			if (is_string($value)) {
				if (!str_contains($value, '{{') && !str_contains($value, '<iikiti-token')) {
					continue;
				}
				if (in_array($keyStr, ['url', 'href', 'src'], true)) {
					$props[$key] = $this->dynamicVariables->resolveUrl($value, $context->site, $context, null, $this->cacheTags);
				} elseif (in_array($keyStr, ['html', 'richtext'], true) || ($isHtmlBlock && in_array($keyStr, ['text', 'content'], true))) {
					$props[$key] = $this->dynamicVariables->resolveText($value, $context->site, allowHtml: true, editorMode: false, context: $context, requestCacheTags: $this->cacheTags);
				} else {
					$props[$key] = $this->dynamicVariables->resolveText($value, $context->site, allowHtml: false, editorMode: false, context: $context, requestCacheTags: $this->cacheTags);
				}
			} elseif (is_array($value)) {
				$props[$key] = $this->resolveTokensInProps($value, $blockType, $context);
			}
		}

		return $props;
	}
}
