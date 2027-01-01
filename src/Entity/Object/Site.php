<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use ApiPlatform\Metadata\ApiResource;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Site\SiteStatus;
use iikiti\CMS\Trait\ConfigurableTrait;
use iikiti\CMS\Trait\LocaleConfigurableTrait;
use iikiti\CMS\Trait\MfaConfigurableTrait;

/**
 * Site entity
 * Handles actual websites by domain/URL.
 */
#[ORM\Entity(repositoryClass: SiteRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[ApiResource(graphQlOperations: [])]
class Site extends DbObject
{
	use MfaConfigurableTrait;
	use ConfigurableTrait;
	use LocaleConfigurableTrait;

	public const SITE_SPECIFIC = false;
	public const DOMAIN_PROPERTY_KEY = 'domain';
	public const BASE_PATH_PROPERTY_KEY = 'basePath';
	public const STATUS_PROPERTY_KEY = 'siteStatus';
	public const DEPLOYMENT_MODE_LOCAL = 'local';
	public const DEPLOYMENT_MODE_REMOTE_RUNTIME = 'remote_runtime';

	private const BASE_PATH_PATTERN = '#^(/[A-Za-z0-9._-]+)*$#';

	#[ORM\Column(name: 'site_deployment_mode', type: 'string', length: 32, nullable: true)]
	private ?string $deploymentMode = null;

	public static function normalizeBasePath(?string $basePath): string
	{
		if (null === $basePath) {
			return '';
		}

		$trimmed = trim($basePath);
		if ('' === $trimmed || '/' === $trimmed) {
			return '';
		}

		$normalized = '/'.trim($trimmed, '/');
		if (str_contains($normalized, '..') || 1 !== preg_match(self::BASE_PATH_PATTERN, $normalized)) {
			throw new \InvalidArgumentException(sprintf('Invalid site base path "%s".', $basePath));
		}

		return $normalized;
	}

	public function getBasePath(): string
	{
		$value = $this->getProperties()->get(self::BASE_PATH_PROPERTY_KEY)?->getValue();

		return is_string($value) ? self::normalizeBasePath($value) : '';
	}

	public function setBasePath(?string $basePath): static
	{
		$this->setProperty(self::BASE_PATH_PROPERTY_KEY, self::normalizeBasePath($basePath));

		return $this;
	}

	public function getSiteStatus(): SiteStatus
	{
		$value = $this->getProperties()->get(self::STATUS_PROPERTY_KEY)?->getValue();

		return SiteStatus::fromString(is_string($value) ? $value : null);
	}

	public function setSiteStatus(SiteStatus $status): static
	{
		$this->setProperty(self::STATUS_PROPERTY_KEY, $status->value);

		return $this;
	}

	public function getDeploymentMode(): string
	{
		return null !== $this->deploymentMode && '' !== $this->deploymentMode ?
			$this->deploymentMode :
			self::DEPLOYMENT_MODE_LOCAL;
	}

	public function setDeploymentMode(string $deploymentMode): static
	{
		if (!in_array($deploymentMode, [self::DEPLOYMENT_MODE_LOCAL, self::DEPLOYMENT_MODE_REMOTE_RUNTIME], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid site deployment mode "%s".', $deploymentMode));
		}
		$this->deploymentMode = $deploymentMode;

		return $this;
	}

	public function isRemoteRuntime(): bool
	{
		return self::DEPLOYMENT_MODE_REMOTE_RUNTIME === $this->getDeploymentMode();
	}

	/**
	 * Returns stored active plugin slugs merged with core defaults.
	 *
	 * Runtime manifest-aware activation checks (honoring `activation_mode` and
	 * `scope`) should prefer {@see \iikiti\CMS\Plugin\PluginActivationChecker}.
	 *
	 * @return string[]
	 */
	public function getEnabledPlugins(): array
	{
		$configuration = $this->getConfiguration();
		$requiredPlugins = ['iikiti/components'];
		$defaultActive = ['iikiti-content-optimization', 'forma-2026'];

		return array_values(array_unique(array_merge(
			$requiredPlugins,
			$configuration->getActivePlugins($defaultActive),
		)));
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
