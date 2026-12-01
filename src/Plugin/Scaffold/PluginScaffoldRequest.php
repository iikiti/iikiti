<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\Exception\NamespaceViolationException;
use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Validated, immutable input value object for plugin scaffolding.
 *
 * All identifier, enum, vendor, and option invariants are enforced in the
 * constructor so invalid input stops execution before any template is rendered
 * or filesystem path is touched.
 */
#[Exclude]
final readonly class PluginScaffoldRequest
{
	public const string TARGET_BUNDLED = PluginScaffoldNaming::TARGET_BUNDLED;
	public const string TARGET_DEVELOPER = PluginScaffoldNaming::TARGET_DEVELOPER;

	/** @var list<string> */
	public const array ALLOWED_TARGETS = [
		self::TARGET_BUNDLED,
		self::TARGET_DEVELOPER,
	];

	/** @var list<string> */
	public const array ALLOWED_UI = ['editor', 'admin', 'site'];

	/** @var list<string> */
	private const array ALLOWED_ACTIVATION_MODES = [
		PluginManifest::ACTIVATION_OPT_IN,
		PluginManifest::ACTIVATION_DEFAULT_ON,
		PluginManifest::ACTIVATION_REQUIRED,
	];

	/** @var list<string> */
	private const array ALLOWED_SCOPES = [
		PluginManifest::SCOPE_SITE,
		PluginManifest::SCOPE_APPLICATION,
		PluginManifest::SCOPE_BOTH,
	];

	public string $target;
	public string $slug;
	public string $pascalName;
	public string $name;
	public string $vendor;
	public string $namespace;
	public string $bundleClass;
	public string $description;
	public string $activationMode;
	public string $scope;
	/** @var list<string> */
	public array $ui;
	/** @var list<string> */
	public array $with;
	public bool $noWire;
	public bool $enable;
	public bool $dryRun;

	/**
	 * @param list<string> $ui
	 * @param list<string> $with
	 */
	public function __construct(
		string $slug,
		string $target = self::TARGET_BUNDLED,
		?string $name = null,
		?string $vendor = null,
		?string $namespace = null,
		string $description = '',
		string $activationMode = PluginManifest::ACTIVATION_OPT_IN,
		string $scope = PluginManifest::SCOPE_SITE,
		array $ui = [],
		array $with = [],
		bool $noWire = false,
		bool $enable = false,
		bool $dryRun = false,
	) {
		$normalizedTarget = strtolower(trim($target));
		if (!in_array($normalizedTarget, self::ALLOWED_TARGETS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid target "%s". Expected one of: %s.', $target, implode(', ', self::ALLOWED_TARGETS)));
		}

		$validatedSlug = PluginScaffoldNaming::validateSlug($slug);
		$pascalName = PluginScaffoldNaming::toPascalName($validatedSlug, $normalizedTarget);

		if (self::TARGET_BUNDLED === $normalizedTarget) {
			$resolvedVendor = null !== $vendor && '' !== trim($vendor) ?
				PluginScaffoldNaming::validateVendor($vendor) :
				PluginManifest::RESERVED_VENDOR;
		} else {
			if (null === $vendor || '' === trim($vendor)) {
				throw new \InvalidArgumentException('The --vendor option is required for developer plugins.');
			}
			$resolvedVendor = PluginScaffoldNaming::validateVendor($vendor);
			if (PluginScaffoldNaming::isReservedVendor($resolvedVendor)) {
				throw new NamespaceViolationException(sprintf('Vendor "%s" is reserved for first-party iikiti plugins and cannot be used for developer plugins.', $resolvedVendor));
			}
		}

		if (null !== $namespace && '' !== trim($namespace)) {
			$resolvedNamespace = trim($namespace, "\\ \t\n\r\0\x0B");
			if (1 !== preg_match(PluginManifest::NAMESPACE_PATTERN, $resolvedNamespace)) {
				throw new \InvalidArgumentException(sprintf('Plugin namespace "%s" is not a valid PHP namespace.', $resolvedNamespace));
			}
		} else {
			$resolvedNamespace = PluginScaffoldNaming::defaultNamespace($validatedSlug, $normalizedTarget, $resolvedVendor);
		}

		if (self::TARGET_DEVELOPER === $normalizedTarget && PluginScaffoldNaming::isReservedVendor($resolvedNamespace)) {
			throw new NamespaceViolationException(sprintf('Namespace "%s" uses the reserved "iikiti" vendor prefix, which is not allowed for developer plugins.', $resolvedNamespace));
		}

		if (!in_array($activationMode, self::ALLOWED_ACTIVATION_MODES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid activation mode "%s". Expected one of: %s.', $activationMode, implode(', ', self::ALLOWED_ACTIVATION_MODES)));
		}

		if (!in_array($scope, self::ALLOWED_SCOPES, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid scope "%s". Expected one of: %s.', $scope, implode(', ', self::ALLOWED_SCOPES)));
		}

		$normalizedUi = [];
		foreach ($ui as $entry) {
			$key = strtolower(trim($entry));
			if ('' === $key) {
				continue;
			}
			if (!in_array($key, self::ALLOWED_UI, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown UI target "%s". Expected one of: %s.', $entry, implode(', ', self::ALLOWED_UI)));
			}
			if (!in_array($key, $normalizedUi, true)) {
				$normalizedUi[] = $key;
			}
		}

		$knownStubs = PluginContractStubCatalog::knownKeys();
		$normalizedWith = [];
		foreach ($with as $entry) {
			$key = strtolower(trim($entry));
			if ('' === $key) {
				continue;
			}
			if (!in_array($key, $knownStubs, true)) {
				throw new \InvalidArgumentException(sprintf('Unknown contract stub "%s". Expected one of: %s.', $entry, implode(', ', $knownStubs)));
			}
			if (!in_array($key, $normalizedWith, true)) {
				$normalizedWith[] = $key;
			}
		}

		$resolvedName = null !== $name && '' !== trim($name) ?
			trim($name) :
			PluginScaffoldNaming::defaultHumanName($validatedSlug);

		$this->target = $normalizedTarget;
		$this->slug = $validatedSlug;
		$this->pascalName = $pascalName;
		$this->name = $resolvedName;
		$this->vendor = $resolvedVendor;
		$this->namespace = $resolvedNamespace;
		$this->bundleClass = PluginScaffoldNaming::bundleClass($resolvedNamespace, $pascalName);
		$this->description = trim($description);
		$this->activationMode = $activationMode;
		$this->scope = $scope;
		$this->ui = $normalizedUi;
		$this->with = $normalizedWith;
		$this->noWire = $noWire;
		$this->enable = $enable;
		$this->dryRun = $dryRun;
	}
}
