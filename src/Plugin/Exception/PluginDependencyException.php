<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\Exception;

/**
 * Thrown when activating a plugin whose required dependencies are not active,
 * or disabling a plugin that is still required by active dependent plugins.
 */
final class PluginDependencyException extends PluginException
{
	/**
	 * @param list<string> $dependencies
	 */
	public static function missingOrInactiveDependencies(string $pluginSlug, array $dependencies): self
	{
		$list = implode(', ', $dependencies);

		return new self(sprintf(
			'Plugin "%s" cannot be activated because required dependencies are missing or inactive: %s.',
			$pluginSlug,
			$list,
		));
	}

	/**
	 * @param list<string> $dependents
	 */
	public static function activeDependents(string $pluginSlug, array $dependents): self
	{
		$list = implode(', ', $dependents);

		return new self(sprintf(
			'Plugin "%s" cannot be disabled while active plugins depend on it: %s.',
			$pluginSlug,
			$list,
		));
	}
}
