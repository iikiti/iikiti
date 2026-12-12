<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Plugin\PluginRegistry;
use iikiti\Extension\ContentOptimization\Service\ContentOptimizationSettings;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Indexes, validates, and executes built-in and plugin-provided JSON-LD
 * structured data providers with namespace isolation and fail-closed sanitization.
 */
final class StructuredDataProviderRegistry
{
	private const BUILT_IN_NAMESPACE_PREFIX = 'iikiti\\Extension\\ContentOptimization\\';
	private const MAX_NODE_DEPTH = 6;
	private const MAX_NODES_PER_PROVIDER = 10;
	private const MAX_KEYS_PER_ARRAY = 100;
	private const MAX_STRING_LENGTH = 10_000;

	/** @var array<string, StructuredDataProviderInterface> */
	private array $providers = [];

	/** @param iterable<mixed> $providers */
	public function __construct(
		#[AutowireIterator('iikiti.structured_data_provider')]
		iterable $providers = [],
		?PluginRegistry $plugins = null,
		private readonly ?LoggerInterface $logger = null,
		private readonly ?PluginActivationChecker $activationChecker = null,
	) {
		foreach ($providers as $provider) {
			$isBuiltIn = $provider instanceof BuiltInStructuredDataProviderInterface &&
				str_starts_with($provider::class, self::BUILT_IN_NAMESPACE_PREFIX);
			try {
				$this->registerProvider($provider, $plugins);
			} catch (\InvalidArgumentException $exception) {
				if ($isBuiltIn || null === $plugins) {
					throw $exception;
				}
				$this->logger?->warning('Skipped invalid third-party structured data provider.', [
					'providerClass' => is_object($provider) ? $provider::class : get_debug_type($provider),
					'reason' => $exception->getMessage(),
				]);
			}
		}
	}

	/**
	 * Resolve all sanitized `@graph` nodes for the current page context.
	 *
	 * @param list<string> $reservedIds Core `@id` values (e.g. `#organization`, `#website`) that cannot be overwritten
	 *
	 * @return list<array<string, mixed>>
	 */
	public function resolveNodes(StructuredDataContext $context, array $reservedIds = []): array
	{
		if ('none' === $context->schemaType()) {
			return [];
		}

		$enabledTypes = is_array($context->structuredDataSettings['enabledTypes'] ?? null) ?
			$context->structuredDataSettings['enabledTypes'] :
			[];

		$seenIds = array_fill_keys($reservedIds, true);
		$nodes = [];

		foreach ($this->forSite($context->site) as $key => $provider) {
			if ($provider instanceof BuiltInStructuredDataProviderInterface) {
				$typeKey = $provider->typeKey();
				if ('custom' !== $typeKey && [] !== $enabledTypes && !in_array($typeKey, $enabledTypes, true)) {
					continue;
				}
			}

			try {
				if (!$provider->supports($context)) {
					continue;
				}
				$built = $provider->build($context);
			} catch (\Throwable $exception) {
				$this->logger?->warning('Structured data provider failed during build.', [
					'providerKey' => $key,
					'reason' => $exception->getMessage(),
				]);
				continue;
			}

			$providerCount = 0;
			foreach ($built as $rawNode) {
				if ($providerCount >= self::MAX_NODES_PER_PROVIDER) {
					break;
				}
				$sanitized = $this->sanitizeNode($rawNode);
				if (null === $sanitized) {
					continue;
				}
				if (isset($sanitized['@id']) && is_string($sanitized['@id'])) {
					if (isset($seenIds[$sanitized['@id']])) {
						continue;
					}
					$seenIds[$sanitized['@id']] = true;
				}
				$nodes[] = $sanitized;
				++$providerCount;
			}
		}

		return $nodes;
	}

	/**
	 * Build the resolved schema catalog for a site (used by editor config,
	 * Admin UI, and `PageSeoSettingsNormalizer` with `strictCatalog: true`).
	 *
	 * @param array<string, mixed> $structuredDataSettings
	 *
	 * @return array<string, array{key:string,source:'builtin'|'plugin'|'custom',label:string,description:string,schemaTypes:list<string>,fields:array<string,array<string,mixed>>}>
	 */
	public function catalogForSite(Site $site, array $structuredDataSettings): array
	{
		$enabledTypes = is_array($structuredDataSettings['enabledTypes'] ?? null) ?
			$structuredDataSettings['enabledTypes'] :
			[];

		$catalog = [];
		foreach ($this->forSite($site) as $key => $provider) {
			if ($provider instanceof BuiltInStructuredDataProviderInterface) {
				$typeKey = $provider->typeKey();
				if ('custom' === $typeKey) {
					continue;
				}
				if ([] !== $enabledTypes && !in_array($typeKey, $enabledTypes, true)) {
					continue;
				}
				$catalog[$typeKey] = [
					'key' => $typeKey,
					'source' => 'builtin',
					'label' => $provider->label(),
					'description' => $provider->description(),
					'schemaTypes' => $provider->schemaTypes(),
					'fields' => $provider->fieldSchema(),
				];
				continue;
			}

			$catalog[$key] = [
				'key' => $key,
				'source' => 'plugin',
				'label' => $provider->label(),
				'description' => $provider->description(),
				'schemaTypes' => $provider->schemaTypes(),
				'fields' => $provider->fieldSchema(),
			];
		}

		$customSchemas = is_array($structuredDataSettings['customSchemas'] ?? null) ?
			$structuredDataSettings['customSchemas'] :
			[];
		foreach ($customSchemas as $slug => $template) {
			if (!is_string($slug) || !is_array($template)) {
				continue;
			}
			$schemaType = is_string($template['schemaType'] ?? null) ? $template['schemaType'] : 'Thing';
			$catalog['custom:'.$slug] = [
				'key' => 'custom:'.$slug,
				'source' => 'custom',
				'label' => is_string($template['label'] ?? null) ? $template['label'] : $slug,
				'description' => is_string($template['description'] ?? null) ? $template['description'] : '',
				'schemaTypes' => [$schemaType],
				'fields' => BuiltInStructuredDataCatalog::fieldSchemaFromCustomTemplate($template),
			];
		}

		return $catalog;
	}

	/**
	 * Return provider descriptors for the Admin Structured Data settings tab.
	 *
	 * @return list<array{key:string,typeKey:?string,source:'builtin'|'plugin',label:string,description:string,schemaTypes:list<string>,hasFields:bool}>
	 */
	public function availableProviders(?Site $site = null): array
	{
		$providers = null === $site ? $this->providers : $this->forSite($site);
		$list = [];
		foreach ($providers as $key => $provider) {
			if ($provider instanceof BuiltInStructuredDataProviderInterface && 'custom' === $provider->typeKey()) {
				continue;
			}
			$isBuiltIn = $provider instanceof BuiltInStructuredDataProviderInterface;
			$list[] = [
				'key' => $key,
				'typeKey' => $isBuiltIn ? $provider->typeKey() : null,
				'source' => $isBuiltIn ? 'builtin' : 'plugin',
				'label' => $provider->label(),
				'description' => $provider->description(),
				'schemaTypes' => $provider->schemaTypes(),
				'hasFields' => [] !== $provider->fieldSchema(),
			];
		}

		return $list;
	}

	/** @return array<string, StructuredDataProviderInterface> */
	public function forSite(Site $site): array
	{
		$enabledPlugins = null === $this->activationChecker ? $site->getEnabledPlugins() : [];
		$active = [];
		foreach ($this->providers as $key => $provider) {
			[$pluginSlug] = explode('.', $key, 2);
			$isActive = null !== $this->activationChecker ?
				$this->activationChecker->isActiveForSite($pluginSlug, $site) :
				in_array($pluginSlug, $enabledPlugins, true);
			if ($isActive) {
				$active[$key] = $provider;
			}
		}

		return $active;
	}

	private function registerProvider(mixed $provider, ?PluginRegistry $plugins): void
	{
		if (!$provider instanceof StructuredDataProviderInterface) {
			throw new \InvalidArgumentException('Every structured data provider must implement StructuredDataProviderInterface.');
		}
		if ($provider instanceof BuiltInStructuredDataProviderInterface && !str_starts_with($provider::class, self::BUILT_IN_NAMESPACE_PREFIX)) {
			throw new \InvalidArgumentException(sprintf('Built-in structured data provider interface is reserved for "%s".', self::BUILT_IN_NAMESPACE_PREFIX));
		}

		$key = $provider->key();
		if (1 !== preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*\.[a-z0-9]+(?:-[a-z0-9]+)*$/D', $key)) {
			throw new \InvalidArgumentException(sprintf('Structured data provider key "%s" must use plugin-slug.provider-id form.', $key));
		}
		[$pluginSlug] = explode('.', $key, 2);
		if (ContentOptimizationSettings::PLUGIN_SLUG === $pluginSlug && !str_starts_with($provider::class, self::BUILT_IN_NAMESPACE_PREFIX)) {
			throw new \InvalidArgumentException(sprintf('Structured data provider key prefix "%s." is reserved for Content Optimization.', $pluginSlug));
		}
		if (null !== $plugins) {
			$manifest = $plugins->getManifests()[$pluginSlug] ?? null;
			if (null === $manifest || !str_starts_with($provider::class, $manifest->namespace.'\\')) {
				throw new \InvalidArgumentException(sprintf('Structured data provider "%s" does not belong to plugin "%s".', $key, $pluginSlug));
			}
		}
		if (isset($this->providers[$key])) {
			throw new \InvalidArgumentException(sprintf('Structured data provider key "%s" is already registered.', $key));
		}
		if ('' === trim($provider->label())) {
			throw new \InvalidArgumentException(sprintf('Structured data provider "%s" must have a label.', $key));
		}
		$types = $provider->schemaTypes();
		foreach ($types as $type) {
			if (!StructuredDataFieldSchema::isSafeSchemaTypeName($type)) {
				throw new \InvalidArgumentException(sprintf('Structured data provider "%s" declared an invalid schema type.', $key));
			}
		}
		foreach (array_keys($provider->fieldSchema()) as $fieldKey) {
			if (!StructuredDataFieldSchema::isSafePropertyPath($fieldKey)) {
				throw new \InvalidArgumentException(sprintf('Structured data provider "%s" declared an unsafe field key.', $key));
			}
		}

		$this->providers[$key] = $provider;
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private function sanitizeNode(mixed $node): ?array
	{
		if (!is_array($node) || !is_string($node['@type'] ?? null) || !StructuredDataFieldSchema::isSafeSchemaTypeName($node['@type'])) {
			return null;
		}
		unset($node['@context']);

		$clean = $this->sanitizeArray($node, 0);
		if (!is_string($clean['@type'] ?? null)) {
			return null;
		}

		return $clean;
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return array<mixed>
	 */
	private function sanitizeArray(array $data, int $depth): array
	{
		if ($depth > self::MAX_NODE_DEPTH) {
			return [];
		}

		$result = [];
		$count = 0;
		foreach ($data as $key => $value) {
			if ($count >= self::MAX_KEYS_PER_ARRAY) {
				break;
			}
			if ('@context' === $key) {
				continue;
			}
			if (is_string($key) && ('' === $key || 1 === preg_match('/[\x00-\x1F\x7F]/u', $key))) {
				continue;
			}
			$sanitized = $this->sanitizeValue($value, $depth + 1);
			if (null !== $sanitized && '' !== $sanitized && [] !== $sanitized) {
				$result[$key] = $sanitized;
				++$count;
			}
		}

		return $result;
	}

	private function sanitizeValue(mixed $value, int $depth): mixed
	{
		if ($depth > self::MAX_NODE_DEPTH) {
			return null;
		}
		if (is_bool($value)) {
			return $value;
		}
		if (is_int($value) || is_float($value)) {
			return is_float($value) && !is_finite($value) ? null : $value;
		}
		if (is_string($value)) {
			if (1 !== preg_match('//u', $value)) {
				return null;
			}
			$clean = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? '');
			if (mb_strlen($clean, 'UTF-8') > self::MAX_STRING_LENGTH) {
				$clean = mb_substr($clean, 0, self::MAX_STRING_LENGTH, 'UTF-8');
			}

			return $clean;
		}
		if (is_array($value)) {
			return $this->sanitizeArray($value, $depth);
		}

		return null;
	}
}
