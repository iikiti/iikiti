<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Vocabulary;

/**
 * Formats validated Schema.org / Google extension payloads into either
 * JSON-LD `@graph` nodes or HTML Microdata attributes.
 */
final readonly class SchemaOutputFormatter
{
	public function __construct(
		private SchemaVocabularyRegistry $vocabulary,
	) {
	}

	/**
	 * @param array<string, mixed> $properties
	 *
	 * @return array<string, mixed>
	 */
	public function toJsonLdNode(string $type, array $properties, ?string $id = null): array
	{
		$baseType = $this->vocabulary->resolveBaseType($type);
		$node = ['@type' => $baseType];
		if (null !== $id && '' !== $id) {
			$node['@id'] = $id;
		}
		foreach ($properties as $k => $v) {
			if (in_array($k, ['@context', '@type', '@id'], true)) {
				continue;
			}
			$node[$k] = $v;
		}

		return $node;
	}

	/**
	 * @param array<string, mixed> $properties
	 *
	 * @return array<string, string>
	 */
	public function toMicrodataAttributes(string $type, array $properties = []): array
	{
		$baseType = $this->vocabulary->resolveBaseType($type);
		$attrs = [
			'itemscope' => '',
			'itemtype' => 'https://schema.org/'.$baseType,
		];
		if (is_string($properties['url'] ?? null) && '' !== trim($properties['url'])) {
			$attrs['itemid'] = trim($properties['url']);
		}

		return $attrs;
	}
}
