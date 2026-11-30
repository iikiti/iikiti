<?php

declare(strict_types=1);

namespace iikiti\CMS\Trait;

/**
 * Trait for entities that need to provide multi-factor authentication
 * configuration.
 */
trait MfaConfigurableTrait
{
	use ConfigurableTrait;

	public const MFA_KEY = 'mfa';

	/**
	 * @return array<string,mixed>|null
	 */
	public function getMultifactorPreferences(): ?array
	{
		$mfaConfig = $this->getConfiguration()->get(self::MFA_KEY);
		if (!is_array($mfaConfig)) {
			return []; // User does not have MFA configuration
		}

		return $mfaConfig;
	}

	/**
	 * @param array<string,mixed> $preferences
	 */
	public function setMultifactorPreferences(array $preferences): void
	{
		$config = $this->getConfiguration();
		$config->set(self::MFA_KEY, $preferences);
		$this->setConfiguration($config);
	}
}
