<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\Delivery;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;

/**
 * Normalizes stored block trees for the read-only Headless Delivery API:
 * - Strips internal and editor-only keys (cacheMode, cacheGroupId, _editor, etc.).
 * - Allowlists block props against BlockTypeRegistry declared controls (or a
 *   custom DeliveryBlockSerializerInterface), dropping undeclared/sensitive props.
 * - Enforces depth and total node budgets, and collects referenced DAM asset IDs.
 */
final readonly class DeliveryBlockTreeNormalizer
{
	private const int MAX_DEPTH = 16;
	private const int MAX_NODES = 500;

	public function __construct(
		private ?BlockTypeRegistry $blockTypes = null,
		#[AutowireLocator('iikiti.delivery_block_serializer', indexAttribute: 'block_type')]
		private ?ContainerInterface $serializers = null,
	) {
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 *
	 * @return array{blocks:list<array<string,mixed>>,assetIds:list<int>}
	 */
	public function normalize(array $nodes, ?string $locale = null): array
	{
		$assetIds = [];
		$nodeCount = 0;
		$blocks = $this->normalizeNodes($nodes, $locale, 0, $nodeCount, $assetIds);

		return [
			'blocks' => $blocks,
			'assetIds' => array_keys($assetIds),
		];
	}

	/**
	 * @param list<array<string,mixed>> $nodes
	 * @param array<int,true>           $assetIds
	 *
	 * @return list<array<string,mixed>>
	 */
	private function normalizeNodes(array $nodes, ?string $locale, int $depth, int &$nodeCount, array &$assetIds): array
	{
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

			$rawProps = is_array($node['props'] ?? null) ? $node['props'] : [];
			$props = $this->normalizeProps($type, $rawProps, $locale, $assetIds);

			$clean = [
				'id' => is_string($node['id'] ?? null) ? $node['id'] : null,
				'type' => $type,
				'props' => $props,
			];

			if (is_array($node['children'] ?? null) && array_is_list($node['children'])) {
				/** @var list<array<string,mixed>> $childNodes */
				$childNodes = array_values(array_filter($node['children'], 'is_array'));
				$clean['children'] = $this->normalizeNodes($childNodes, $locale, $depth + 1, $nodeCount, $assetIds);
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

	/** @return array<string,true> */
	private function allowedPropKeys(string $type): array
	{
		$def = $this->blockTypes?->get($type);
		if (null === $def) {
			return [];
		}

		$keys = [];
		foreach ($def->contentFields as $field) {
			if (is_string($field['name'] ?? null)) {
				$keys[$field['name']] = true;
			}
		}

		return $keys;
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
}
