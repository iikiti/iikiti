<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Pipeline;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;
use iikiti\CMS\Web\BlockEditor\BlockType\CoreBlockTypeProvider;
use iikiti\CMS\Web\BlockEditor\Sanitize\RichTextSanitizer;
use iikiti\Extension\AiAuthoring\Exception\AiLayoutValidationException;
use iikiti\Extension\AiAuthoring\Service\AiAuthoringConfig;

/**
 * Normalizes and strictly sanitizes LLM-generated block node lists against
 * iikiti's active {@see BlockTypeRegistry} schemas before tree validation.
 */
final readonly class BlockTreeNormalizer
{
	private const ALLOWED_BREAKPOINTS = ['base', 'sm', 'md', 'lg', 'xl'];

	public function __construct(
		private BlockTypeRegistry $blockTypes,
		private ?RichTextSanitizer $richTextSanitizer = null,
	) {
	}

	/**
	 * @param array<string,mixed>      $payload
	 * @param list<string>|null        $parentAllowedChildTypes Null when at region root (`container` required)
	 * @param array<string,mixed>|null $originalSubtree         Original node when refactoring (for ID & image-source preservation)
	 */
	public function normalize(
		array $payload,
		?Site $site,
		AiAuthoringConfig $config,
		bool $atRegionRoot = true,
		?array $parentAllowedChildTypes = null,
		?array $originalSubtree = null,
	): NormalizedNodesResult {
		$rawNodes = $payload['nodes'] ?? null;
		if (!is_array($rawNodes) || !array_is_list($rawNodes) || [] === $rawNodes) {
			throw new AiLayoutValidationException('AI output must contain a non-empty "nodes" list.');
		}

		$summary = is_string($payload['summary'] ?? null) ? mb_substr(trim($payload['summary']), 0, 240, 'UTF-8') : '';
		$activeTypes = $this->blockTypes->allForSite($site);

		$existingIds = [];
		$existingImageSources = [];
		if (null !== $originalSubtree) {
			$this->indexOriginalSubtree($originalSubtree, $existingIds, $existingImageSources);
		}

		$usedIds = [];
		$nodeCount = 0;
		$warnings = [];
		$normalized = [];

		foreach ($rawNodes as $rawNode) {
			if (!is_array($rawNode)) {
				$warnings[] = 'Skipped a non-object entry in nodes list.';
				continue;
			}
			$node = $this->normalizeNode(
				$rawNode,
				$activeTypes,
				$config,
				depth: 1,
				parentAllowedChildTypes: $atRegionRoot ? ['container'] : $parentAllowedChildTypes,
				existingIds: $existingIds,
				existingImageSources: $existingImageSources,
				usedIds: $usedIds,
				nodeCount: $nodeCount,
				warnings: $warnings,
			);
			$normalized[] = $node;
		}

		if ([] === $normalized) {
			throw new AiLayoutValidationException('AI output did not produce any valid block nodes.');
		}

		return new NormalizedNodesResult($normalized, $summary, array_values(array_unique($warnings)));
	}

	/**
	 * @param array<string,mixed>       $raw
	 * @param array<string,BlockType>   $activeTypes
	 * @param list<string>|null         $parentAllowedChildTypes
	 * @param array<string,true>        $existingIds
	 * @param array<string,mixed>       $existingImageSources
	 * @param array<string,true>        $usedIds
	 * @param list<string>              $warnings
	 *
	 * @return array<string,mixed>
	 */
	private function normalizeNode(
		array $raw,
		array $activeTypes,
		AiAuthoringConfig $config,
		int $depth,
		?array $parentAllowedChildTypes,
		array $existingIds,
		array $existingImageSources,
		array &$usedIds,
		int &$nodeCount,
		array &$warnings,
	): array {
		++$nodeCount;
		if ($nodeCount > $config->maxBlocksPerGeneration) {
			throw new AiLayoutValidationException(sprintf('Generated layout exceeded maximum of %d blocks.', $config->maxBlocksPerGeneration));
		}
		if ($depth > $config->maxTreeDepth) {
			throw new AiLayoutValidationException(sprintf('Generated layout exceeded maximum nesting depth of %d.', $config->maxTreeDepth));
		}

		$type = is_string($raw['type'] ?? null) ? trim($raw['type']) : '';
		if ('' === $type || !isset($activeTypes[$type])) {
			throw new AiLayoutValidationException(sprintf('Unknown or inactive block type "%s".', $type));
		}

		if (null !== $parentAllowedChildTypes && [] !== $parentAllowedChildTypes && !in_array($type, $parentAllowedChildTypes, true)) {
			throw new AiLayoutValidationException(sprintf('Block type "%s" is not allowed in this parent context.', $type));
		}

		$blockType = $activeTypes[$type];

		// Preserve valid blk_* ID from original subtree during refactoring; otherwise mint fresh ID.
		$rawId = is_string($raw['id'] ?? null) ? trim($raw['id']) : '';
		if ('' !== $rawId && isset($existingIds[$rawId]) && !isset($usedIds[$rawId]) && 1 === preg_match('/^blk_[a-zA-Z0-9_-]{3,40}$/', $rawId)) {
			$id = $rawId;
		} else {
			$id = 'blk_'.bin2hex(random_bytes(6));
		}
		$usedIds[$id] = true;

		$content = $this->normalizeContent($blockType, is_array($raw['content'] ?? null) ? $raw['content'] : [], $id, $existingImageSources, $warnings);
		$style = $this->normalizeStyle($blockType, is_array($raw['style'] ?? null) ? $raw['style'] : [], $warnings);
		$element = $this->normalizeElement(is_array($raw['element'] ?? null) ? $raw['element'] : [], $warnings);

		$children = [];
		$rawChildren = is_array($raw['children'] ?? null) ? $raw['children'] : [];
		if ($blockType->acceptsChildren && [] !== $rawChildren) {
			foreach ($rawChildren as $rawChild) {
				if (!is_array($rawChild)) {
					continue;
				}
				$children[] = $this->normalizeNode(
					$rawChild,
					$activeTypes,
					$config,
					depth: $depth + 1,
					parentAllowedChildTypes: $blockType->allowedChildTypes,
					existingIds: $existingIds,
					existingImageSources: $existingImageSources,
					usedIds: $usedIds,
					nodeCount: $nodeCount,
					warnings: $warnings,
				);
			}
		} elseif (!$blockType->acceptsChildren && [] !== $rawChildren) {
			$warnings[] = sprintf('Dropped children from non-container block type "%s".', $type);
		}

		return [
			'id' => $id,
			'type' => $type,
			'content' => $content,
			'style' => $style,
			'element' => $element,
			'children' => $children,
		];
	}

	/**
	 * @param array<string,mixed> $rawContent
	 * @param array<string,mixed> $existingImageSources
	 * @param list<string>        $warnings
	 *
	 * @return array<string,mixed>
	 */
	private function normalizeContent(
		BlockType $blockType,
		array $rawContent,
		string $nodeId,
		array $existingImageSources,
		array &$warnings,
	): array {
		$defaults = is_array($blockType->defaults['content'] ?? null) ? $blockType->defaults['content'] : [];
		$allowedFields = [];
		foreach ($blockType->contentFields as $field) {
			$key = (string) ($field['key'] ?? '');
			if ('' !== $key) {
				$allowedFields[$key] = $field;
			}
		}

		$out = $defaults;
		foreach ($rawContent as $key => $value) {
			if (!isset($allowedFields[$key])) {
				$warnings[] = sprintf('Stripped unknown content field "%s" on "%s".', $key, $blockType->type);
				continue;
			}

			$field = $allowedFields[$key];
			$fieldType = is_string($field['type'] ?? null) ? $field['type'] : 'text';

			// Media safety guardrail: prevent LLM from injecting arbitrary external image/media URLs on any media field.
			if ('media' === $fieldType || ('image' === $blockType->type && 'source' === $key)) {
				if (isset($existingImageSources[$nodeId]) && $existingImageSources[$nodeId] === $value) {
					$out[$key] = $value;
				} else {
					$out[$key] = ['source' => 'asset', 'assetId' => null, 'url' => ''];
					if (is_array($value) && is_string($value['url'] ?? null) && '' !== trim($value['url'])) {
						$warnings[] = 'Replaced AI-supplied external image URL with an empty asset placeholder.';
					}
				}
				continue;
			}

			// URL safety guardrail: enforce safe scheme allowlist on all url fields.
			if ('url' === $fieldType) {
				$urlStr = is_string($value) ? trim($value) : '';
				if ('' !== $urlStr && !$this->isSafeUrl($urlStr)) {
					$warnings[] = sprintf('Stripped unsafe URL value for "%s.%s".', $blockType->type, $key);
					continue;
				}
				$out[$key] = $urlStr;
				continue;
			}

			// Rich-text safety guardrail: sanitize all richtext fields across core and plugin blocks.
			if ('richtext' === $fieldType && is_string($value) && null !== $this->richTextSanitizer) {
				$out[$key] = $this->richTextSanitizer->sanitize($value);
				continue;
			}

			if ('inline_text' === $blockType->type && 'tag' === $key) {
				$tag = is_string($value) ? strtolower(trim($value)) : 'plain';
				$out['tag'] = ('plain' === $tag || in_array($tag, CoreBlockTypeProvider::INLINE_TAGS, true)) ? $tag : 'plain';
				continue;
			}

			if ('select' === ($field['type'] ?? null) && is_array($field['options'] ?? null) && [] !== $field['options']) {
				$allowedValues = array_map(
					static fn (mixed $opt): string => is_array($opt) ? (string) ($opt['value'] ?? '') : '',
					$field['options'],
				);
				$strVal = is_scalar($value) ? (string) $value : '';
				if (!in_array($strVal, $allowedValues, true)) {
					$warnings[] = sprintf('Reset invalid option "%s" for "%s.%s".', $strVal, $blockType->type, $key);
					continue;
				}
				$out[$key] = $strVal;
				continue;
			}

			$out[$key] = $value;
		}

		if ('image' === $blockType->type && !isset($out['source'])) {
			$out['source'] = ['source' => 'asset', 'assetId' => null, 'url' => ''];
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $rawStyle
	 * @param list<string>        $warnings
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function normalizeStyle(BlockType $blockType, array $rawStyle, array &$warnings): array
	{
		$allowedKeys = [];
		foreach ($blockType->styleFields as $field) {
			$key = (string) ($field['key'] ?? '');
			if ('' !== $key) {
				$allowedKeys[$key] = true;
			}
		}

		$out = ['base' => []];
		foreach ($rawStyle as $bp => $layer) {
			if (!in_array($bp, self::ALLOWED_BREAKPOINTS, true) || !is_array($layer)) {
				continue;
			}
			$cleanLayer = [];
			foreach ($layer as $key => $val) {
				if (!is_string($key) || !isset($allowedKeys[$key])) {
					continue;
				}
				if (is_string($val)) {
					$trimmed = trim($val);
					if ('' === $trimmed || strlen($trimmed) > 256 || 1 === preg_match('/[;{}<>\\\\"\'\x00-\x1F\x7F]/', $trimmed) || str_contains($trimmed, '/*')) {
						$warnings[] = sprintf('Stripped unsafe style value for "%s.%s".', $blockType->type, $key);
						continue;
					}
					$isAllowedToken = 1 === preg_match('/^var\(--(?:forma|ik)-[a-z0-9-]{1,64}\)$/', $trimmed);
					if (!$isAllowedToken && 1 === preg_match('/\b(?:url|expression|var|attr)\s*\(/i', $trimmed)) {
						$warnings[] = sprintf('Stripped disallowed CSS function for "%s.%s".', $blockType->type, $key);
						continue;
					}
					$cleanLayer[$key] = $trimmed;
				} elseif (is_int($val) || (is_float($val) && is_finite($val))) {
					$cleanLayer[$key] = $val;
				}
			}
			if ([] !== $cleanLayer || 'base' === $bp) {
				$out[$bp] = $cleanLayer;
			}
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $rawElement
	 * @param list<string>        $warnings
	 *
	 * @return array<string,string>
	 */
	private function normalizeElement(array $rawElement, array &$warnings): array
	{
		$out = [];
		if (is_string($rawElement['id'] ?? null)) {
			$elId = trim($rawElement['id']);
			if ('' !== $elId && 1 === preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,63}$/', $elId)) {
				$out['id'] = $elId;
			} elseif ('' !== $elId) {
				$warnings[] = 'Stripped invalid element.id attribute.';
			}
		}
		if (is_string($rawElement['cssClass'] ?? null)) {
			$cls = trim($rawElement['cssClass']);
			if ('' !== $cls && 1 === preg_match('/^[a-zA-Z0-9 _-]{1,128}$/', $cls)) {
				$out['cssClass'] = $cls;
			} elseif ('' !== $cls) {
				$warnings[] = 'Stripped invalid element.cssClass attribute.';
			}
		}

		return $out;
	}

	/**
	 * @param array<string,mixed> $node
	 * @param array<string,true>  $ids
	 * @param array<string,mixed> $imageSources
	 */
	private function indexOriginalSubtree(array $node, array &$ids, array &$imageSources): void
	{
		$id = is_string($node['id'] ?? null) ? $node['id'] : '';
		if ('' !== $id) {
			$ids[$id] = true;
			if ('image' === ($node['type'] ?? null) && isset($node['content']['source'])) {
				$imageSources[$id] = $node['content']['source'];
			}
		}
		if (is_array($node['children'] ?? null)) {
			foreach ($node['children'] as $child) {
				if (is_array($child)) {
					$this->indexOriginalSubtree($child, $ids, $imageSources);
				}
			}
		}
	}

	private function isSafeUrl(string $url): bool
	{
		if (1 === preg_match('/[\x00-\x1F\x7F]/', $url)) {
			return false;
		}
		if (str_starts_with($url, '/') && !str_starts_with($url, '//')) {
			return true;
		}
		if (str_starts_with($url, '#')) {
			return true;
		}
		$scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

		return in_array($scheme, ['http', 'https', 'mailto'], true);
	}
}
