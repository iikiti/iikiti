<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Block;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Web\BlockEditor\Schema\BlockSchemaContributorInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolver;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaOutputFormatter;
use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;

/**
 * Enables every block/widget in the Block Editor to be assigned any Schema.org
 * or Google Search Structured Data type, validating typed properties and
 * emitting either JSON-LD `@graph` nodes or HTML Microdata attributes.
 */
final readonly class ContentOptimizationBlockSchemaContributor implements BlockSchemaContributorInterface
{
	public function __construct(
		private SchemaPropertyValidator $validator,
		private SchemaOutputFormatter $formatter,
		private ?PluginActivationChecker $activationChecker = null,
		private ?DynamicVariableResolver $dynamicVariables = null,
	) {
	}

	public function extractJsonLdNodes(array $node, ?Site $site, ?DbObject $object): array
	{
		if (!$this->isActive($site)) {
			return [];
		}
		$schema = $this->parseSchemaConfig($node);
		if (null === $schema || 'microdata' === $schema['outputMode']) {
			return [];
		}

		$resolvedProps = $this->resolveDynamicVariables($schema['properties'], $site);
		$validation = $this->validator->validate($schema['type'], $resolvedProps);
		if ([] !== $validation['errors'] && [] === $validation['normalized']) {
			return [];
		}

		$blockId = is_string($node['id'] ?? null) && '' !== $node['id'] ? '#block-'.$node['id'] : null;

		return [$this->formatter->toJsonLdNode($schema['type'], $validation['normalized'], $blockId)];
	}

	public function resolveMicrodataAttributes(array $node, ?Site $site, ?DbObject $object): array
	{
		if (!$this->isActive($site)) {
			return [];
		}
		$schema = $this->parseSchemaConfig($node);
		if (null === $schema || 'microdata' !== $schema['outputMode']) {
			return [];
		}

		$resolvedProps = $this->resolveDynamicVariables($schema['properties'], $site);
		$validation = $this->validator->validate($schema['type'], $resolvedProps);

		return $this->formatter->toMicrodataAttributes($schema['type'], $validation['normalized']);
	}

	public function validateBlockSchema(array $node, ?Site $site): array
	{
		if (!$this->isActive($site)) {
			return [];
		}
		$schema = $this->parseSchemaConfig($node);
		if (null === $schema) {
			return [];
		}

		return $this->validator->validate($schema['type'], $schema['properties'])['errors'];
	}

	private function isActive(?Site $site): bool
	{
		if (null === $site || null === $this->activationChecker) {
			return true;
		}

		return $this->activationChecker->isActiveForSite(ContentOptimizationSettings::PLUGIN_SLUG, $site);
	}

	/**
	 * @param array<string, mixed> $node
	 *
	 * @return array{type:string,outputMode:string,properties:array<string,mixed>}|null
	 */
	private function parseSchemaConfig(array $node): ?array
	{
		$raw = $node['schema'] ?? ($node['content']['_schema'] ?? null);
		if (!is_array($raw) || true !== ($raw['enabled'] ?? false)) {
			return null;
		}
		$type = is_string($raw['type'] ?? null) ? trim($raw['type']) : '';
		if ('' === $type) {
			return null;
		}
		$mode = is_string($raw['outputMode'] ?? null) ? strtolower(trim($raw['outputMode'])) : 'jsonld';
		if (!in_array($mode, ['jsonld', 'microdata', 'auto'], true)) {
			$mode = 'jsonld';
		}

		return [
			'type' => $type,
			'outputMode' => $mode,
			'properties' => is_array($raw['properties'] ?? null) ? $raw['properties'] : [],
		];
	}

	/**
	 * @param array<string, mixed> $properties
	 *
	 * @return array<string, mixed>
	 */
	private function resolveDynamicVariables(array $properties, ?Site $site): array
	{
		if (null === $this->dynamicVariables) {
			return $properties;
		}

		$resolved = [];
		foreach ($properties as $k => $v) {
			if (is_string($v) && str_contains($v, '{{')) {
				$resolved[$k] = $this->dynamicVariables->resolveText($v, $site, allowHtml: false, editorMode: false);
			} elseif (is_array($v)) {
				$resolved[$k] = $this->resolveDynamicVariables($v, $site);
			} else {
				$resolved[$k] = $v;
			}
		}

		return $resolved;
	}
}
