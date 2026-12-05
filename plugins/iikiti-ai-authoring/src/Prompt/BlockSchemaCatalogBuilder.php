<?php

declare(strict_types=1);

namespace iikiti\Extension\AiAuthoring\Prompt;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeRegistry;

/**
 * Serializes active {@see BlockType} definitions for a site into a compact,
 * deterministic JSON schema digest for LLM grounding.
 */
final readonly class BlockSchemaCatalogBuilder
{
	/** Curated high-value style keys exposed to the LLM to keep prompts compact. */
	private const CURATED_STYLE_KEYS = [
		'display', 'flexDirection', 'justifyContent', 'alignItems', 'columns',
		'width', 'maxWidth', 'minHeight', 'aspectRatio',
		'margin', 'padding', 'gap', 'rowGap', 'columnGap',
		'color', 'fontSize', 'fontWeight', 'lineHeight', 'textAlign',
		'backgroundColor', 'borderWidth', 'borderStyle', 'borderColor', 'borderRadius',
		'boxShadow',
	];

	public function __construct(
		private BlockTypeRegistry $blockTypes,
	) {
	}

	/**
	 * @param list<string>|null $allowedRegionTypes Optional allowlist of block types for the target region
	 *
	 * @return list<array<string,mixed>>
	 */
	public function build(?Site $site, string $contextType, ?array $allowedRegionTypes = null): array
	{
		$all = $this->blockTypes->allForSite($site);
		ksort($all);

		$catalog = [];
		foreach ($all as $type => $blockType) {
			if ('dynamic' === $type && 'template' !== $contextType) {
				continue;
			}
			if (null !== $allowedRegionTypes && [] !== $allowedRegionTypes && 'inline' !== $blockType->category && !in_array($type, $allowedRegionTypes, true)) {
				continue;
			}

			$catalog[] = $this->summarizeBlockType($blockType);
		}

		return $catalog;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function summarizeBlockType(BlockType $blockType): array
	{
		$contentFields = [];
		foreach ($blockType->contentFields as $field) {
			$key = (string) ($field['key'] ?? '');
			if ('' === $key) {
				continue;
			}
			$entry = [
				'key' => $key,
				'type' => (string) ($field['type'] ?? 'text'),
			];
			if (true === ($field['required'] ?? false)) {
				$entry['required'] = true;
			}
			if (array_key_exists('default', $field)) {
				$entry['default'] = $field['default'];
			}
			if (is_array($field['options'] ?? null) && [] !== $field['options']) {
				$values = [];
				foreach (array_slice($field['options'], 0, 24) as $opt) {
					if (is_array($opt) && isset($opt['value'])) {
						$values[] = (string) $opt['value'];
					}
				}
				if ([] !== $values) {
					$entry['options'] = $values;
				}
			}
			$contentFields[] = $entry;
		}

		$styleKeys = [];
		foreach ($blockType->styleFields as $field) {
			$key = (string) ($field['key'] ?? '');
			if ('' !== $key && in_array($key, self::CURATED_STYLE_KEYS, true)) {
				$styleKeys[] = $key;
			}
		}

		return [
			'type' => $blockType->type,
			'label' => $blockType->label,
			'category' => $blockType->category,
			'acceptsChildren' => $blockType->acceptsChildren,
			'allowedChildTypes' => $blockType->allowedChildTypes,
			'contentFields' => $contentFields,
			'styleKeys' => array_values(array_unique($styleKeys)),
			'elementKeys' => ['id', 'cssClass'],
		];
	}
}
