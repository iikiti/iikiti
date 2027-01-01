<?php

declare(strict_types=1);

namespace iikiti\CMS\Authentication;

use iikiti\CMS\Authentication\Enum\ConfigurationTypeEnum;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Resolves the effective multi-factor preferences for a user.
 *
 * Security policy (`enabled`, required `methods`) is resolved exclusively from
 * APPLICATION and SITE levels (SITE may tighten but never loosen APPLICATION).
 * USER preferences contribute enrollment state only and can never disable or
 * override a mandatory policy.
 */
class MfaPreferenceResolver
{
	public function __construct(
		private readonly MfaConfigurationServiceInterface $configurationService,
	) {
	}

	public function resolve(UserInterface $user): MfaUserConfiguration
	{
		$app = $this->configurationService->getMultifactorPreferences(ConfigurationTypeEnum::APPLICATION, $user);
		$site = $this->configurationService->getMultifactorPreferences(ConfigurationTypeEnum::SITE, $user);
		$userPrefs = $this->configurationService->getMultifactorPreferences(ConfigurationTypeEnum::USER, $user);

		$policyEnabled = true === ($app[MfaUserConfiguration::KEY_ENABLED] ?? false) ||
			true === ($site[MfaUserConfiguration::KEY_ENABLED] ?? false);

		$policyMethods = $this->normalizeMethods([
			...$this->extractMethods($app),
			...$this->extractMethods($site),
		]);
		$enrolledMethods = $this->extractMethods($userPrefs);

		$effectiveMethods = $policyEnabled && [] !== $policyMethods ?
			$policyMethods :
			$this->normalizeMethods([...$policyMethods, ...$enrolledMethods]);

		$userEnabled = true === ($userPrefs[MfaUserConfiguration::KEY_ENABLED] ?? false);
		$merged = array_replace($app, $site, $userPrefs);
		$merged[MfaUserConfiguration::KEY_ENABLED] = $policyEnabled || $userEnabled;
		$merged[MfaUserConfiguration::KEY_METHODS] = $effectiveMethods;

		return new MfaUserConfiguration(
			preferences: $merged,
			requiredByPolicy: $policyEnabled,
			policyMethods: $policyMethods,
			enrolledMethods: $enrolledMethods,
		);
	}

	/**
	 * @param array<string,mixed> $prefs
	 *
	 * @return array<int,string>
	 */
	private function extractMethods(array $prefs): array
	{
		$methods = $prefs[MfaUserConfiguration::KEY_METHODS] ?? [];
		if (!is_array($methods)) {
			return [];
		}

		return $this->normalizeMethods($methods);
	}

	/**
	 * @param array<mixed> $methods
	 *
	 * @return array<int,string>
	 */
	private function normalizeMethods(array $methods): array
	{
		$normalized = [];
		foreach ($methods as $method) {
			if (is_string($method) && '' !== $method) {
				$normalized[] = $method;
			}
		}

		return array_values(array_unique($normalized));
	}
}
