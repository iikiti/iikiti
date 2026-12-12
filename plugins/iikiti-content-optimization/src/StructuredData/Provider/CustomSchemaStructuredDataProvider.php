<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Provider;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentOptimization\StructuredData\BuiltInStructuredDataProviderInterface;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataContext;
use iikiti\Extension\ContentOptimization\StructuredData\StructuredDataFieldSchema;

/**
 * Emits JSON-LD nodes for Admin UI-defined custom schema templates (`custom:<slug>`).
 */
final class CustomSchemaStructuredDataProvider implements BuiltInStructuredDataProviderInterface
{
	public function key(): string
	{
		return 'iikiti-content-optimization.custom';
	}

	public function typeKey(): string
	{
		return 'custom';
	}

	public function label(): string
	{
		return 'Custom Schema';
	}

	public function description(): string
	{
		return 'Renders user-defined custom Schema.org templates configured in Content Optimization settings.';
	}

	public function schemaTypes(): array
	{
		return ['Thing'];
	}

	public function fieldSchema(): array
	{
		return [];
	}

	public function supports(StructuredDataContext $context): bool
	{
		$type = $context->schemaType();
		if (!str_starts_with($type, 'custom:')) {
			return false;
		}
		$slug = substr($type, strlen('custom:'));
		$customSchemas = is_array($context->structuredDataSettings['customSchemas'] ?? null) ?
			$context->structuredDataSettings['customSchemas'] :
			[];

		return '' !== $slug && is_array($customSchemas[$slug] ?? null);
	}

	public function build(StructuredDataContext $context): array
	{
		$slug = substr($context->schemaType(), strlen('custom:'));
		$customSchemas = is_array($context->structuredDataSettings['customSchemas'] ?? null) ?
			$context->structuredDataSettings['customSchemas'] :
			[];
		$template = $customSchemas[$slug] ?? null;
		if (!is_array($template)) {
			return [];
		}

		$schemaType = is_string($template['schemaType'] ?? null) ? trim($template['schemaType']) : '';
		if (!StructuredDataFieldSchema::isSafeSchemaTypeName($schemaType)) {
			return [];
		}

		$node = [
			'@type' => $schemaType,
			'@id' => $context->canonicalUrl.'#custom-'.$slug,
			'url' => $context->canonicalUrl,
		];

		$staticProps = is_array($template['staticProperties'] ?? null) ? $template['staticProperties'] : [];
		foreach ($staticProps as $propPath => $val) {
			if (!is_string($propPath) || !StructuredDataFieldSchema::isSafePropertyPath($propPath)) {
				continue;
			}
			$this->assignNestedPath($node, $propPath, $val, null);
		}

		$data = $context->schemaData();
		$fields = is_array($template['fields'] ?? null) ? $template['fields'] : [];
		foreach ($fields as $field) {
			if (!is_array($field)) {
				continue;
			}
			$propPath = is_string($field['property'] ?? null) ? trim($field['property']) : '';
			if ('' === $propPath || !StructuredDataFieldSchema::isSafePropertyPath($propPath)) {
				continue;
			}
			if (!array_key_exists($propPath, $data)) {
				continue;
			}
			$val = $data[$propPath];
			if (null === $val || '' === $val || [] === $val) {
				continue;
			}
			$fieldType = is_string($field['type'] ?? null) ? $field['type'] : 'text';
			if ('url' === $fieldType && is_string($val) && str_starts_with($val, '/')) {
				$val = UriHelper::resolveRelativeUrl($val, $context->pageUrl) ?? $val;
			} elseif ('url_list' === $fieldType && is_array($val)) {
				$val = array_map(
					static fn (mixed $u): mixed => is_string($u) && str_starts_with($u, '/') ? (UriHelper::resolveRelativeUrl($u, $context->pageUrl) ?? $u) : $u,
					$val,
				);
			}
			$nestedType = is_string($field['nestedType'] ?? null) && StructuredDataFieldSchema::isSafeSchemaTypeName($field['nestedType']) ?
				$field['nestedType'] :
				null;
			$this->assignNestedPath($node, $propPath, $val, $nestedType);
		}

		return [$node];
	}

	/**
	 * Safely assign a dot-notation property path (up to 4 segments) into `$node`,
	 * defensively guarding against scalar-vs-array collisions.
	 *
	 * @param array<string, mixed> $node
	 */
	private function assignNestedPath(array &$node, string $path, mixed $value, ?string $nestedType): void
	{
		$segments = explode('.', $path);
		$lastIndex = count($segments) - 1;
		$cursor = &$node;

		for ($i = 0; $i < $lastIndex; ++$i) {
			$segment = $segments[$i];
			if (array_key_exists($segment, $cursor) && !is_array($cursor[$segment])) {
				// Defensive guard against scalar-vs-object collision.
				return;
			}
			if (!isset($cursor[$segment])) {
				$cursor[$segment] = [];
			}
			/** @var array<string, mixed> $next */
			$next = &$cursor[$segment];
			if ($i === $lastIndex - 1 && null !== $nestedType && !isset($next['@type'])) {
				$next['@type'] = $nestedType;
			}
			$cursor = &$next;
		}

		$leaf = $segments[$lastIndex];
		if (array_key_exists($leaf, $cursor) && is_array($cursor[$leaf]) && !is_array($value)) {
			// Do not overwrite an existing nested object with a scalar.
			return;
		}
		$cursor[$leaf] = $value;
	}
}
