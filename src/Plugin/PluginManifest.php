<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin;

use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Plugin\Exception\InvalidManifestException;

/**
 * Parsed representation of a plugin's `plugin.json` manifest.
 *
 * The manifest is the single source of truth for a plugin's identity,
 * namespace, bundle class, version constraints and declared capabilities.
 */
final class PluginManifest
{
	public const FILENAME = 'plugin.json';

	/** The vendor prefix reserved for plugins built exclusively by iikiti. */
	public const RESERVED_VENDOR = 'iikiti';

	public const string SLUG_PATTERN = '/^[a-z0-9][a-z0-9-]*$/D';
	public const string NAMESPACE_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D';

	public const EDITION_STANDARD = 'standard';
	public const EDITION_PRO = 'pro';

	public const ACTIVATION_REQUIRED = 'required';
	public const ACTIVATION_DEFAULT_ON = 'default_on';
	public const ACTIVATION_OPT_IN = 'opt_in';

	public const SCOPE_SITE = 'site';
	public const SCOPE_APPLICATION = 'application';
	public const SCOPE_BOTH = 'both';

	public const KIND_PLUGIN = 'plugin';
	public const KIND_THEME = 'theme';

	public const string CATEGORY_PATTERN = '/^[a-z0-9][a-z0-9-]*$/D';
	public const string HIERARCHICAL_CATEGORY_PATTERN = '/^[a-z][a-z0-9-]*(?:\.[a-z0-9][a-z0-9-]*)*$/D';
	public const int MAX_CATEGORY_LENGTH = 128;
	public const int MAX_SECONDARY_CATEGORIES = 30;
	public const string AUDIT_ACTION_PATTERN = '/^[a-z][a-z0-9_]{1,31}$/D';

	/** @var list<string> */
	public const OUTBOUND_CHANNEL_TYPES = ['email', 'webhook', 'integration', 'other'];

	public function __construct(
		public readonly string $name,
		public readonly string $slug,
		public readonly string $namespace,
		public readonly string $bundleClass,
		public readonly string $version,
		public readonly string $iikitiVersion,
		public readonly string $description = '',
		/** @var list<array<string,string>> */
		public readonly array $authors = [],
		public readonly string $license = '',
		public readonly string $edition = self::EDITION_STANDARD,
		/** @var array<string,string> slug => version constraint */
		public readonly array $dependencies = [],
		/** @var array<string,mixed> */
		public readonly array $capabilities = [],
		/** @var array<string,array<string,mixed>> */
		public readonly array $permissions = [],
		/** @var array<string,mixed>|null */
		public readonly ?array $adminUi = null,
		/** @var array<string,mixed>|null */
		public readonly ?array $editorUi = null,
		/** @var array<string,mixed>|null */
		public readonly ?array $siteUi = null,
		/** @var list<string> declared semantic behavior/action identifiers */
		public readonly array $actions = [],
		/** @var list<string> action identifiers incompatible with this plugin */
		public readonly array $actionConflicts = [],
		public readonly string $activationMode = self::ACTIVATION_OPT_IN,
		public readonly string $scope = self::SCOPE_SITE,
		/** @var list<string> dependent Symfony bundle FQCNs */
		public readonly array $requiredBundles = [],
		/** @var array<string,mixed> declared privacy/consent metadata */
		public readonly array $privacy = [],
		/** @var array<string,string> Composer package => semver constraint */
		public readonly array $composerRequire = [],
		/** @var array<string,string> npm/Bun package => semver constraint */
		public readonly array $npmRequire = [],
		public readonly string $kind = self::KIND_PLUGIN,
		public readonly string $category = '',
		/** @var list<string> */
		public readonly array $tags = [],
		/** @var list<array{type: string, name: string, destination: string, description: string}> */
		public readonly array $outboundChannels = [],
		/** @var list<string> */
		public readonly array $auditActions = [],
		public readonly string $primaryCategory = '',
		/** @var list<string> */
		public readonly array $secondaryCategories = [],
	) {
	}

	/**
	 * Top-level category facet derived from the first dot-segment of
	 * `$primaryCategory` (e.g. `ecommerce.payment.stripe` -> `ecommerce`).
	 */
	public function getTopLevelCategory(): string
	{
		if ('' === $this->primaryCategory) {
			return $this->category;
		}
		$dotPos = strpos($this->primaryCategory, '.');

		return false === $dotPos ? $this->primaryCategory : substr($this->primaryCategory, 0, $dotPos);
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getAdminUi(): ?array
	{
		return $this->adminUi;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getEditorUi(): ?array
	{
		return $this->editorUi;
	}

	/**
	 * @return array<string,mixed>|null
	 */
	public function getSiteUi(): ?array
	{
		return $this->siteUi;
	}

	/**
	 * Build a manifest from a decoded `plugin.json` array.
	 *
	 * @param array<string,mixed> $data
	 *
	 * @throws InvalidManifestException when a required field is missing or malformed
	 */
	public static function fromArray(array $data): self
	{
		foreach (['name', 'slug', 'namespace', 'bundle_class', 'version', 'iikiti_version'] as $required) {
			if (!isset($data[$required]) || !is_string($data[$required]) || '' === trim($data[$required])) {
				throw new InvalidManifestException(sprintf('Plugin manifest is missing required string field "%s".', $required));
			}
		}

		$slug = trim($data['slug']);
		if (1 !== preg_match(self::SLUG_PATTERN, $slug)) {
			throw new InvalidManifestException(sprintf('Plugin slug "%s" must be lowercase alphanumeric with dashes.', $slug));
		}

		$namespace = trim($data['namespace'], '\\');
		if (1 !== preg_match(self::NAMESPACE_PATTERN, $namespace)) {
			throw new InvalidManifestException(sprintf('Plugin namespace "%s" is not a valid PHP namespace.', $namespace));
		}

		$bundleClass = ltrim($data['bundle_class'], '\\');
		if (!str_starts_with($bundleClass, $namespace.'\\')) {
			throw new InvalidManifestException(sprintf('Bundle class "%s" must live inside the declared namespace "%s".', $bundleClass, $namespace));
		}

		$dependencies = [];
		if (isset($data['dependencies'])) {
			if (!is_array($data['dependencies'])) {
				throw new InvalidManifestException('Plugin "dependencies" must be an object of slug => version constraint.');
			}
			foreach ($data['dependencies'] as $dependencySlug => $constraint) {
				if (!is_string($dependencySlug) || !is_string($constraint)) {
					throw new InvalidManifestException('Plugin dependencies must map string slugs to string version constraints.');
				}
				$dependencies[$dependencySlug] = $constraint;
			}
		}

		$authors = [];
		if (isset($data['authors'])) {
			if (!is_array($data['authors'])) {
				throw new InvalidManifestException('Plugin "authors" must be an array.');
			}
			foreach ($data['authors'] as $author) {
				if (!is_array($author)) {
					throw new InvalidManifestException('Each plugin author must be an object.');
				}
				$authors[] = array_map(static fn ($value): string => (string) $value, $author);
			}
		}
		[$actions, $actionConflicts] = self::parseActions($data['actions'] ?? null);
		$activationMode = self::parseActivationMode($data['activation_mode'] ?? null);
		$scope = self::parseScope($data['scope'] ?? null);
		$requiredBundles = self::parseRequiredBundles($data['required_bundles'] ?? null);
		$privacy = self::parsePrivacy($data['privacy'] ?? null);
		$primaryCategory = self::parsePrimaryCategory($data['primary_category'] ?? null);
		$secondaryCategories = self::parseSecondaryCategories($data['secondary_categories'] ?? null, $primaryCategory);
		$dotPos = strpos($primaryCategory, '.');
		$topLevelCategory = false === $dotPos ? $primaryCategory : substr($primaryCategory, 0, $dotPos);

		return new self(
			name: trim($data['name']),
			slug: $slug,
			namespace: $namespace,
			bundleClass: $bundleClass,
			version: trim($data['version']),
			iikitiVersion: trim($data['iikiti_version']),
			description: (string) ($data['description'] ?? ''),
			authors: $authors,
			license: (string) ($data['license'] ?? ''),
			edition: (string) ($data['edition'] ?? self::EDITION_STANDARD),
			dependencies: $dependencies,
			capabilities: is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [],
			permissions: is_array($data['permissions'] ?? null) ? $data['permissions'] : [],
			adminUi: self::parseUi($data['admin_ui'] ?? null),
			editorUi: self::parseUi($data['editor_ui'] ?? null),
			siteUi: self::parseUi($data['site_ui'] ?? null),
			actions: $actions,
			actionConflicts: $actionConflicts,
			activationMode: $activationMode,
			scope: $scope,
			requiredBundles: $requiredBundles,
			privacy: $privacy,
			composerRequire: self::parsePackageRequireMap($data['composer_require'] ?? null, 'composer_require'),
			npmRequire: self::parsePackageRequireMap($data['npm_require'] ?? null, 'npm_require'),
			kind: self::parseKind($data['kind'] ?? null),
			category: $topLevelCategory,
			tags: self::parseTags($data['tags'] ?? null),
			outboundChannels: self::parseOutboundChannels($data['outbound_channels'] ?? null),
			auditActions: self::parseAuditActions($data['audit_actions'] ?? null),
			primaryCategory: $primaryCategory,
			secondaryCategories: $secondaryCategories,
		);
	}

	private static function parseKind(mixed $value): string
	{
		if (null === $value) {
			return self::KIND_PLUGIN;
		}
		if (!is_string($value) || !in_array($value, [self::KIND_PLUGIN, self::KIND_THEME], true)) {
			throw new InvalidManifestException('Plugin "kind" must be "plugin" or "theme".');
		}

		return $value;
	}

	private static function parsePrimaryCategory(mixed $value): string
	{
		if (!is_string($value) || '' === trim($value)) {
			throw new InvalidManifestException('Plugin manifest is missing required string field "primary_category".');
		}
		$normalized = strtolower(trim($value));
		if (strlen($normalized) > self::MAX_CATEGORY_LENGTH || 1 !== preg_match(self::HIERARCHICAL_CATEGORY_PATTERN, $normalized)) {
			throw new InvalidManifestException(sprintf('Plugin "primary_category" "%s" must be dot-delimited lowercase alphanumeric segments with dashes (max %d chars).', $normalized, self::MAX_CATEGORY_LENGTH));
		}

		return $normalized;
	}

	/**
	 * @return list<string>
	 */
	private static function parseSecondaryCategories(mixed $value, string $primaryCategory): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidManifestException('Plugin "secondary_categories" must be a list of strings.');
		}
		if (count($value) > self::MAX_SECONDARY_CATEGORIES) {
			throw new InvalidManifestException(sprintf('Plugin "secondary_categories" cannot contain more than %d entries.', self::MAX_SECONDARY_CATEGORIES));
		}

		$parsed = [];
		foreach ($value as $entry) {
			if (!is_string($entry)) {
				throw new InvalidManifestException('Plugin "secondary_categories" entries must be strings.');
			}
			$normalized = strtolower(trim($entry));
			if ('' === $normalized || strlen($normalized) > self::MAX_CATEGORY_LENGTH || 1 !== preg_match(self::HIERARCHICAL_CATEGORY_PATTERN, $normalized)) {
				throw new InvalidManifestException(sprintf('Plugin secondary category "%s" must be dot-delimited lowercase alphanumeric segments with dashes (max %d chars).', $entry, self::MAX_CATEGORY_LENGTH));
			}
			if ($normalized === $primaryCategory) {
				throw new InvalidManifestException(sprintf('Plugin "secondary_categories" cannot repeat primary category "%s".', $primaryCategory));
			}
			if (in_array($normalized, $parsed, true)) {
				throw new InvalidManifestException(sprintf('Plugin "secondary_categories" contains duplicate category "%s".', $normalized));
			}
			$parsed[] = $normalized;
		}

		return $parsed;
	}

	/**
	 * @return list<string>
	 */
	private static function parseTags(mixed $value): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidManifestException('Plugin "tags" must be a list of strings.');
		}
		if (count($value) > 20) {
			throw new InvalidManifestException('Plugin "tags" cannot contain more than 20 entries.');
		}
		$tags = [];
		foreach ($value as $tag) {
			if (!is_string($tag)) {
				throw new InvalidManifestException('Plugin "tags" entries must be strings.');
			}
			$normalized = strtolower(trim($tag));
			if ('' === $normalized || strlen($normalized) > 48 || 1 !== preg_match(self::CATEGORY_PATTERN, $normalized)) {
				throw new InvalidManifestException(sprintf('Plugin tag "%s" must be lowercase alphanumeric with dashes (max 48 chars).', $tag));
			}
			$tags[] = $normalized;
		}

		return array_values(array_unique($tags));
	}

	/**
	 * @return list<array{type: string, name: string, destination: string, description: string}>
	 */
	private static function parseOutboundChannels(mixed $value): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidManifestException('Plugin "outbound_channels" must be a list of channel objects.');
		}
		if (count($value) > 50) {
			throw new InvalidManifestException('Plugin "outbound_channels" cannot contain more than 50 entries.');
		}
		$channels = [];
		foreach ($value as $entry) {
			if (!is_array($entry)) {
				throw new InvalidManifestException('Each entry in "outbound_channels" must be an object.');
			}
			$type = $entry['type'] ?? null;
			if (!is_string($type) || !in_array($type, self::OUTBOUND_CHANNEL_TYPES, true)) {
				throw new InvalidManifestException('Each entry in "outbound_channels" must have a valid "type" (email, webhook, integration, or other).');
			}
			$name = $entry['name'] ?? null;
			if (!is_string($name) || '' === trim($name)) {
				throw new InvalidManifestException('Each entry in "outbound_channels" must have a non-empty string "name".');
			}
			$channels[] = [
				'type' => $type,
				'name' => trim($name),
				'destination' => is_string($entry['destination'] ?? null) ? trim($entry['destination']) : '',
				'description' => is_string($entry['description'] ?? null) ? trim($entry['description']) : '',
			];
		}

		return $channels;
	}

	/**
	 * @return list<string>
	 */
	private static function parseAuditActions(mixed $value): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidManifestException('Plugin "audit_actions" must be a list of action identifiers.');
		}
		if (count($value) > 100) {
			throw new InvalidManifestException('Plugin "audit_actions" cannot contain more than 100 entries.');
		}
		$actions = [];
		foreach ($value as $action) {
			if (!is_string($action) || 1 !== preg_match(self::AUDIT_ACTION_PATTERN, $action)) {
				throw new InvalidManifestException(sprintf('Plugin "audit_actions" contains invalid identifier "%s".', is_scalar($action) ? (string) $action : get_debug_type($action)));
			}
			$actions[] = $action;
		}

		return array_values(array_unique($actions));
	}

	/**
	 * @return array<string,string>
	 */
	private static function parsePackageRequireMap(mixed $value, string $field): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || (array_is_list($value) && [] !== $value)) {
			throw new InvalidManifestException(sprintf('Plugin "%s" must be a JSON object mapping package names to version constraints.', $field));
		}
		$map = [];
		foreach ($value as $pkg => $constraint) {
			if (!is_string($pkg) || '' === trim($pkg) || !is_string($constraint) || '' === trim($constraint)) {
				throw new InvalidManifestException(sprintf('Plugin "%s" entries must map non-empty package names to non-empty version strings.', $field));
			}
			$map[trim($pkg)] = trim($constraint);
		}
		ksort($map);

		return $map;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function parsePrivacy(mixed $value): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || (array_is_list($value) && [] !== $value)) {
			throw new InvalidManifestException('Plugin "privacy" must be an object.');
		}

		$normalized = [
			'handles_personal_data' => (bool) ($value['handles_personal_data'] ?? false),
			'categories' => [],
			'cookies' => [],
			'external_domains' => [],
			'embed_providers' => [],
		];

		if (isset($value['categories'])) {
			if (!is_array($value['categories']) || !array_is_list($value['categories'])) {
				throw new InvalidManifestException('Plugin "privacy.categories" must be a list of category slugs.');
			}
			foreach ($value['categories'] as $category) {
				if (!is_string($category) || !ConsentCategory::isValid($category)) {
					throw new InvalidManifestException(sprintf('Invalid privacy category slug "%s".', is_scalar($category) ? (string) $category : get_debug_type($category)));
				}
				$normalized['categories'][] = $category;
			}
		}

		if (isset($value['cookies'])) {
			if (!is_array($value['cookies']) || !array_is_list($value['cookies'])) {
				throw new InvalidManifestException('Plugin "privacy.cookies" must be a list of cookie declaration objects.');
			}
			foreach ($value['cookies'] as $cookie) {
				if (!is_array($cookie) || !is_string($cookie['name'] ?? null) || '' === trim($cookie['name'])) {
					throw new InvalidManifestException('Each entry in "privacy.cookies" must have a non-empty string "name".');
				}
				$category = $cookie['category'] ?? null;
				if (!is_string($category) || !ConsentCategory::isValid($category)) {
					throw new InvalidManifestException(sprintf('Cookie "%s" has an invalid consent category.', $cookie['name']));
				}
				$normalized['cookies'][] = [
					'name' => trim($cookie['name']),
					'category' => $category,
					'purpose' => is_string($cookie['purpose'] ?? null) ? trim($cookie['purpose']) : '',
					'duration' => is_string($cookie['duration'] ?? null) ? trim($cookie['duration']) : 'session',
					'http_only' => (bool) ($cookie['http_only'] ?? false),
					'same_site' => is_string($cookie['same_site'] ?? null) ? $cookie['same_site'] : 'Lax',
				];
			}
		}

		foreach (['external_domains', 'embed_providers'] as $listKey) {
			if (!isset($value[$listKey])) {
				continue;
			}
			if (!is_array($value[$listKey]) || !array_is_list($value[$listKey])) {
				throw new InvalidManifestException(sprintf('Plugin "privacy.%s" must be a list of strings.', $listKey));
			}
			foreach ($value[$listKey] as $item) {
				if (!is_string($item) || '' === trim($item)) {
					throw new InvalidManifestException(sprintf('Entries in "privacy.%s" must be non-empty strings.', $listKey));
				}
				$normalized[$listKey][] = trim($item);
			}
		}

		return $normalized;
	}

	private static function parseActivationMode(mixed $value): string
	{
		if (null === $value) {
			return self::ACTIVATION_OPT_IN;
		}
		if (!is_string($value) || !in_array($value, [self::ACTIVATION_REQUIRED, self::ACTIVATION_DEFAULT_ON, self::ACTIVATION_OPT_IN], true)) {
			throw new InvalidManifestException('Plugin "activation_mode" must be one of "required", "default_on", or "opt_in".');
		}

		return $value;
	}

	private static function parseScope(mixed $value): string
	{
		if (null === $value) {
			return self::SCOPE_SITE;
		}
		if (!is_string($value) || !in_array($value, [self::SCOPE_SITE, self::SCOPE_APPLICATION, self::SCOPE_BOTH], true)) {
			throw new InvalidManifestException('Plugin "scope" must be one of "site", "application", or "both".');
		}

		return $value;
	}

	/**
	 * @return list<string>
	 */
	private static function parseRequiredBundles(mixed $value): array
	{
		if (null === $value) {
			return [];
		}
		if (!is_array($value) || !array_is_list($value)) {
			throw new InvalidManifestException('Plugin "required_bundles" must be a list of bundle class names.');
		}
		$bundles = [];
		foreach ($value as $bundleClass) {
			if (!is_string($bundleClass)) {
				throw new InvalidManifestException('Plugin "required_bundles" entries must be valid PHP class names.');
			}
			$trimmed = ltrim($bundleClass, '\\');
			if (1 !== preg_match(self::NAMESPACE_PATTERN, $trimmed)) {
				throw new InvalidManifestException(sprintf('Plugin required bundle "%s" is not a valid PHP class name.', $bundleClass));
			}
			$bundles[] = $trimmed;
		}

		return array_values(array_unique($bundles));
	}

	/**
	 * @return array{list<string>,list<string>}
	 */
	private static function parseActions(mixed $actions): array
	{
		if (null === $actions) {
			return [[], []];
		}
		if (!is_array($actions) || (array_is_list($actions) && [] !== $actions)) {
			throw new InvalidManifestException('Plugin "actions" must be an object with optional "claims" and "conflicts" lists.');
		}
		if ([] !== array_diff(array_keys($actions), ['claims', 'conflicts'])) {
			throw new InvalidManifestException('Plugin "actions" may contain only "claims" and "conflicts".');
		}

		return [
			self::parseActionIdentifiers($actions['claims'] ?? [], 'claims'),
			self::parseActionIdentifiers($actions['conflicts'] ?? [], 'conflicts'),
		];
	}

	/**
	 * @return list<string>
	 */
	private static function parseActionIdentifiers(mixed $identifiers, string $field): array
	{
		if (!is_array($identifiers) || !array_is_list($identifiers)) {
			throw new InvalidManifestException(sprintf('Plugin action "%s" must be a list of identifiers.', $field));
		}
		if (count($identifiers) > 100) {
			throw new InvalidManifestException(sprintf('Plugin action "%s" cannot contain more than 100 identifiers.', $field));
		}

		$parsed = [];
		foreach ($identifiers as $identifier) {
			if (!is_string($identifier) || 1 !== preg_match('/^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$/D', $identifier) || strlen($identifier) > 128) {
				throw new InvalidManifestException(sprintf('Plugin action "%s" contains an invalid identifier.', $field));
			}
			if (in_array($identifier, $parsed, true)) {
				throw new InvalidManifestException(sprintf('Plugin action "%s" contains duplicate identifier "%s".', $field, $identifier));
			}
			$parsed[] = $identifier;
		}

		return $parsed;
	}

	/**
	 * @param array<string,mixed>|null $ui decoded `admin_ui`/`editor_ui`/`site_ui` object
	 *
	 * @return array<string,mixed>|null
	 */
	private static function parseUi(mixed $ui): ?array
	{
		if (!is_array($ui)) {
			return null;
		}
		$parsed = ['entry' => (string) ($ui['entry'] ?? '')];
		if (isset($ui['css']) && is_string($ui['css'])) {
			$parsed['css'] = $ui['css'];
		}
		if (isset($ui['strategy']) && is_string($ui['strategy'])) {
			$parsed['strategy'] = $ui['strategy'];
		}

		return '' !== $parsed['entry'] ? $parsed : null;
	}

	/**
	 * Read and parse a plugin.json file.
	 *
	 * @throws InvalidManifestException when the file cannot be read or decoded
	 */
	public static function fromFile(string $path): self
	{
		if (!is_file($path)) {
			throw new InvalidManifestException(sprintf('Plugin manifest not found at "%s".', $path));
		}

		$contents = file_get_contents($path);
		if (false === $contents) {
			throw new InvalidManifestException(sprintf('Plugin manifest at "%s" could not be read.', $path));
		}

		try {
			$data = json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new InvalidManifestException(sprintf('Plugin manifest at "%s" is not valid JSON: %s', $path, $exception->getMessage()), 0, $exception);
		}

		if (!is_array($data)) {
			throw new InvalidManifestException(sprintf('Plugin manifest at "%s" must decode to an object.', $path));
		}

		return self::fromArray($data);
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'name' => $this->name,
			'slug' => $this->slug,
			'namespace' => $this->namespace,
			'bundle_class' => $this->bundleClass,
			'version' => $this->version,
			'iikiti_version' => $this->iikitiVersion,
			'description' => $this->description,
			'authors' => $this->authors,
			'license' => $this->license,
			'edition' => $this->edition,
			'dependencies' => $this->dependencies,
			'capabilities' => $this->capabilities,
			'permissions' => $this->permissions,
			'admin_ui' => $this->adminUi,
			'editor_ui' => $this->editorUi,
			'site_ui' => $this->siteUi,
			'actions' => [
				'claims' => $this->actions,
				'conflicts' => $this->actionConflicts,
			],
			'activation_mode' => $this->activationMode,
			'scope' => $this->scope,
			'required_bundles' => $this->requiredBundles,
			'privacy' => $this->privacy,
			'composer_require' => $this->composerRequire,
			'npm_require' => $this->npmRequire,
			'kind' => $this->kind,
			'category' => $this->getTopLevelCategory(),
			'primary_category' => $this->primaryCategory,
			'secondary_categories' => $this->secondaryCategories,
			'tags' => $this->tags,
			'outbound_channels' => $this->outboundChannels,
			'audit_actions' => $this->auditActions,
		];
	}

	/**
	 * Whether the plugin's PHP namespace uses the reserved iikiti vendor prefix.
	 */
	public function usesReservedVendor(): bool
	{
		$root = strtok($this->namespace, '\\');

		return is_string($root) && 0 === strcasecmp(self::RESERVED_VENDOR, $root);
	}
}
