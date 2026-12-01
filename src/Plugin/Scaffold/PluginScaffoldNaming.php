<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Scaffold;

use iikiti\CMS\Plugin\PluginManifest;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

/**
 * Single source of truth for plugin scaffolding naming conventions:
 * slug validation, PascalCase class prefixes, snake_case identifiers,
 * namespaces, bundle classes, and test namespaces.
 */
#[Exclude]
final class PluginScaffoldNaming
{
	public const int MAX_SLUG_LENGTH = 64;

	public const string TARGET_BUNDLED = 'bundled';
	public const string TARGET_DEVELOPER = 'developer';

	private const string VENDOR_PATTERN = '/^[A-Za-z][A-Za-z0-9_]*$/D';

	public static function validateSlug(string $slug): string
	{
		$slug = trim($slug);
		if ('' === $slug || 1 !== preg_match(PluginManifest::SLUG_PATTERN, $slug)) {
			throw new \InvalidArgumentException(sprintf('Plugin slug "%s" must match %s (lowercase alphanumeric with dashes).', $slug, PluginManifest::SLUG_PATTERN));
		}

		if (strlen($slug) > self::MAX_SLUG_LENGTH) {
			throw new \InvalidArgumentException(sprintf('Plugin slug "%s" exceeds the maximum length of %d characters.', $slug, self::MAX_SLUG_LENGTH));
		}

		return $slug;
	}

	/**
	 * Convert a validated plugin slug to its PascalCase class prefix.
	 *
	 * Bundled plugins drop a leading `iikiti-` prefix (matching existing
	 * first-party plugins such as `iikiti-custom-css` -> `CustomCss`).
	 */
	public static function toPascalName(string $slug, string $target = self::TARGET_BUNDLED): string
	{
		$slug = self::validateSlug($slug);
		$base = $slug;

		if (self::TARGET_BUNDLED === $target && str_starts_with($base, 'iikiti-')) {
			$base = substr($base, 7);
		}

		$parts = array_values(array_filter(explode('-', $base), static fn (string $part): bool => '' !== $part));
		if ([] === $parts) {
			throw new \InvalidArgumentException(sprintf('Plugin slug "%s" does not contain a valid class name segment.', $slug));
		}

		$pascal = implode('', array_map(static fn (string $part): string => ucfirst($part), $parts));
		if (1 === preg_match('/^[0-9]/', $pascal)) {
			throw new \InvalidArgumentException(sprintf('Derived PascalCase name "%s" from slug "%s" cannot start with a digit.', $pascal, $slug));
		}

		return $pascal;
	}

	public static function toSnakeCase(string $slug): string
	{
		$slug = self::validateSlug($slug);
		$snake = preg_replace('/-+/', '_', $slug);

		return is_string($snake) ? trim($snake, '_') : str_replace('-', '_', $slug);
	}

	/**
	 * Derive a valid audit log action name matching `/^[a-z][a-z0-9_]{1,31}$/D`.
	 */
	public static function toAuditActionName(string $slug, string $suffix = 'updated'): string
	{
		$base = self::toSnakeCase($slug);
		if (1 === preg_match('/^[0-9]/', $base)) {
			$base = 'p_'.$base;
		}

		$maxBaseLength = 32 - strlen('_'.$suffix);
		$truncated = rtrim(substr($base, 0, max(1, $maxBaseLength)), '_');
		if ('' === $truncated) {
			$truncated = 'plugin';
		}

		return $truncated.'_'.$suffix;
	}

	public static function defaultHumanName(string $slug): string
	{
		$slug = self::validateSlug($slug);
		$parts = array_values(array_filter(explode('-', $slug), static fn (string $part): bool => '' !== $part));

		return implode(' ', array_map(
			static fn (string $part): string => PluginManifest::RESERVED_VENDOR === $part ? PluginManifest::RESERVED_VENDOR : ucfirst($part),
			$parts,
		));
	}

	public static function validateVendor(string $vendor): string
	{
		$vendor = trim($vendor);
		if ('' === $vendor || 1 !== preg_match(self::VENDOR_PATTERN, $vendor)) {
			throw new \InvalidArgumentException(sprintf('Plugin vendor "%s" must be a valid PHP identifier.', $vendor));
		}

		return $vendor;
	}

	public static function defaultNamespace(string $slug, string $target, ?string $vendor = null): string
	{
		$pascal = self::toPascalName($slug, $target);
		if (self::TARGET_BUNDLED === $target) {
			return 'iikiti\\Extension\\'.$pascal;
		}

		if (null === $vendor || '' === trim($vendor)) {
			throw new \InvalidArgumentException('A vendor name is required for developer plugins.');
		}

		$validatedVendor = self::validateVendor($vendor);

		return $validatedVendor.'\\'.$pascal;
	}

	public static function bundleClass(string $namespace, string $pascalName): string
	{
		return trim($namespace, '\\').'\\'.$pascalName.'Bundle';
	}

	public static function bundledTestNamespace(string $pascalName): string
	{
		return 'iikiti\\CMS\\Tests\\Plugin\\'.$pascalName;
	}

	public static function developerTestNamespace(string $namespace): string
	{
		return trim($namespace, '\\').'\\Tests';
	}

	public static function isReservedVendor(string $vendorOrNamespace): bool
	{
		$trimmed = ltrim(trim($vendorOrNamespace), '\\');
		if ('' === $trimmed) {
			return false;
		}

		$parts = explode('\\', $trimmed, 2);

		return strtolower(PluginManifest::RESERVED_VENDOR) === strtolower($parts[0]);
	}
}
