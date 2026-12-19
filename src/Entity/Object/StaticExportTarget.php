<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\StaticExportTargetRepository;

/**
 * Site-scoped static export or JAMstack deploy-hook target.
 *
 * Non-secret settings are stored in ObjectProperty metadata; sensitive
 * credentials (webhook URLs, signing secrets, GitHub PATs) are stored
 * encrypted per-site via `SecretsApi` under `static_export.target.<id>.*`.
 */
#[ORM\Entity(repositoryClass: StaticExportTargetRepository::class)]
class StaticExportTarget extends DbObject
{
	public const bool SITE_SPECIFIC = true;
	public const string MODE_STATIC_BUNDLE = 'static_bundle';
	public const string MODE_JAMSTACK_WEBHOOK = 'jamstack_webhook';
	public const array VALID_MODES = [self::MODE_STATIC_BUNDLE, self::MODE_JAMSTACK_WEBHOOK];
	public const array VALID_PROVIDERS = ['local', 'vercel', 'netlify', 'cloudflare', 'github', 'custom'];

	public function getName(): string
	{
		$val = $this->getProperties()->get('name')?->getValue();

		return is_string($val) ? $val : '';
	}

	public function setName(string $name): void
	{
		$this->setProperty('name', trim($name));
	}

	public function getMode(): string
	{
		$val = $this->getProperties()->get('mode')?->getValue();

		return is_string($val) && in_array($val, self::VALID_MODES, true) ? $val : self::MODE_STATIC_BUNDLE;
	}

	public function setMode(string $mode): void
	{
		$this->setProperty('mode', $mode);
	}

	public function getProvider(): string
	{
		$val = $this->getProperties()->get('provider')?->getValue();

		return is_string($val) && in_array($val, self::VALID_PROVIDERS, true) ? $val : 'local';
	}

	public function setProvider(string $provider): void
	{
		$this->setProperty('provider', $provider);
	}

	public function isEnabled(): bool
	{
		return true === $this->getProperties()->get('enabled')?->getValue();
	}

	public function setEnabled(bool $enabled): void
	{
		$this->setProperty('enabled', $enabled);
	}

	public function isAutoTriggerOnPublish(): bool
	{
		return true === $this->getProperties()->get('auto_trigger_on_publish')?->getValue();
	}

	public function setAutoTriggerOnPublish(bool $autoTrigger): void
	{
		$this->setProperty('auto_trigger_on_publish', $autoTrigger);
	}

	public function getDebounceSeconds(): int
	{
		$val = $this->getProperties()->get('debounce_seconds')?->getValue();
		$seconds = is_numeric($val) ? (int) $val : 30;

		return max(5, min(300, $seconds));
	}

	public function setDebounceSeconds(int $seconds): void
	{
		$this->setProperty('debounce_seconds', max(5, min(300, $seconds)));
	}

	public function getOutputPath(): ?string
	{
		$val = $this->getProperties()->get('output_path')?->getValue();

		return is_string($val) && '' !== trim($val) ? trim($val) : null;
	}

	public function setOutputPath(?string $path): void
	{
		$this->setProperty('output_path', null !== $path ? trim($path) : null);
	}

	public function includesAssets(): bool
	{
		$val = $this->getProperties()->get('include_assets')?->getValue();

		return null === $val ? true : (bool) $val;
	}

	public function setIncludeAssets(bool $includeAssets): void
	{
		$this->setProperty('include_assets', $includeAssets);
	}

	public function createsArchive(): bool
	{
		return true === $this->getProperties()->get('create_archive')?->getValue();
	}

	public function setCreateArchive(bool $createArchive): void
	{
		$this->setProperty('create_archive', $createArchive);
	}

	/** @return list<string> */
	public function getLocales(): array
	{
		$val = $this->getProperties()->get('locales')?->getValue();
		if (!is_array($val)) {
			return [];
		}

		return array_values(array_filter($val, 'is_string'));
	}

	/** @param list<string> $locales */
	public function setLocales(array $locales): void
	{
		$this->setProperty('locales', array_values(array_unique(array_filter(array_map('trim', $locales), static fn (string $l): bool => '' !== $l))));
	}

	public function getGithubRepo(): ?string
	{
		$val = $this->getProperties()->get('github_repo')?->getValue();

		return is_string($val) && '' !== trim($val) ? trim($val) : null;
	}

	public function setGithubRepo(?string $repo): void
	{
		$this->setProperty('github_repo', null !== $repo ? trim($repo) : null);
	}

	public function secretKeyPrefix(): string
	{
		return 'static_export.target.'.(string) ($this->getId() ?? '0');
	}
}
