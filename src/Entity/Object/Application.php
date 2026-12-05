<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Trait\ConfigurableTrait;
use iikiti\CMS\Trait\LocaleConfigurableTrait;
use iikiti\CMS\Trait\MfaConfigurableTrait;

/**
 * Application entity
 * Top level above sites.
 */
#[ORM\Entity(repositoryClass: ApplicationRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[ApiResource(graphQlOperations: [])]
class Application extends DbObject
{
	use MfaConfigurableTrait;
	use ConfigurableTrait;
	use LocaleConfigurableTrait;

	public const SITE_SPECIFIC = false;

	/**
	 * Returns stored active plugin slugs for this application.
	 *
	 * Runtime manifest-aware activation checks (honoring `activation_mode` and
	 * `scope`) should prefer {@see \iikiti\CMS\Plugin\PluginActivationChecker}.
	 *
	 * @return string[]
	 */
	public function getEnabledPlugins(): array
	{
		$requiredPlugins = [
			'iikiti/components',
		];

		return array_merge(
			$requiredPlugins,
			$this->getConfiguration()->getActivePlugins()
		);
	}

	/**
	 * @deprecated use getEnabledPlugins(). "Extension" is a legacy alias for "plugin".
	 *
	 * @return string[]
	 */
	public function getEnabledExtensions(): array
	{
		return $this->getEnabledPlugins();
	}
}
