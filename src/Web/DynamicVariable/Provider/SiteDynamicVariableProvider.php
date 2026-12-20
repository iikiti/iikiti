<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable\Provider;

use iikiti\CMS\Cache\Tag\CacheTag;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Url\UriHelper;
use iikiti\CMS\Web\DynamicVariable\ContextAwareDynamicVariableProviderInterface;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableContext;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableDefinition;
use iikiti\CMS\Web\DynamicVariable\DynamicVariableResolutionResult;

/**
 * Provides safe `{{site.*}}` dynamic variables scoped to the current site.
 */
final readonly class SiteDynamicVariableProvider implements ContextAwareDynamicVariableProviderInterface
{
	public function __construct(
		private ?CacheTag $cacheTag = null,
	) {
	}

	public function getNamespace(): string
	{
		return 'site';
	}

	public function definitionsForSite(?Site $site): array
	{
		return [
			new DynamicVariableDefinition('site', 'name', 'Site Name', 'Site', 'Display name of the current site', ['plain'], $this->readSiteName($site)),
			new DynamicVariableDefinition('site', 'domain', 'Site Domain', 'Site', 'Primary domain of the current site', ['plain'], $this->readDomain($site)),
			new DynamicVariableDefinition('site', 'url', 'Site URL', 'Site', 'Primary HTTPS URL of the current site', ['plain'], $this->readUrl($site)),
			new DynamicVariableDefinition('site', 'locale', 'Site Locale', 'Site', 'Default locale tag of the current site', ['plain'], $this->readLocale($site)),
			new DynamicVariableDefinition('site', 'timezone', 'Site Timezone', 'Site', 'Default IANA timezone of the current site', ['plain'], $this->readTimezone($site)),
			new DynamicVariableDefinition('site', 'tagline', 'Site Tagline', 'Site', 'Configured site tagline or description', ['plain'], $this->readTagline($site)),
		];
	}

	public function resolveBatch(array $requests, ?Site $site): DynamicVariableResolutionResult
	{
		return $this->resolveBatchWithContext($requests, new DynamicVariableContext(site: $site));
	}

	public function resolveBatchWithContext(array $requests, DynamicVariableContext $context): DynamicVariableResolutionResult
	{
		$site = $context->site;
		if (null === $site || [] === $requests) {
			return new DynamicVariableResolutionResult();
		}

		$values = [];
		foreach ($requests as $req) {
			$val = match ($req['key']) {
				'name' => $this->readSiteName($site),
				'domain' => $this->readDomain($site),
				'url' => $this->readUrl($site),
				'locale' => $context->locale ?? $this->readLocale($site),
				'timezone' => $this->readTimezone($site),
				'tagline' => $this->readTagline($site),
				default => null,
			};
			if (null !== $val) {
				$values[$req['token']] = $val;
			}
		}

		$cacheTags = [];
		$siteId = null !== $site->getId() ? (int) $site->getId() : 0;
		if ($siteId > 0) {
			$cacheTags[] = null !== $this->cacheTag ?
				$this->cacheTag->site($siteId) :
				'site_'.$siteId;
		}

		return new DynamicVariableResolutionResult(values: $values, htmlTokens: [], cacheTags: $cacheTags);
	}

	private function readSiteName(?Site $site): string
	{
		if (null === $site) {
			return '';
		}
		foreach (['name', 'title'] as $key) {
			$val = $this->readNonSecretScalar($site, $key);
			if ('' !== $val) {
				return $val;
			}
		}

		return $this->readDomain($site);
	}

	private function readDomain(?Site $site): string
	{
		if (null === $site) {
			return '';
		}

		return $this->readNonSecretScalar($site, Site::DOMAIN_PROPERTY_KEY);
	}

	private function readUrl(?Site $site): string
	{
		$domain = $this->readDomain($site);
		if ('' === $domain) {
			return '';
		}
		$candidate = str_starts_with($domain, 'http://') || str_starts_with($domain, 'https://') ?
			$domain :
			'https://'.$domain;

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($candidate, ['http', 'https'], allowCredentials: false, maxLength: 512);

		return null !== $parsed ? rtrim($parsed->toAsciiString(), '/') : '';
	}

	private function readLocale(?Site $site): string
	{
		if (null === $site) {
			return 'en';
		}
		$default = $site->getDefaultLocale();

		return null !== $default ? $default->getTag() : 'en';
	}

	private function readTimezone(?Site $site): string
	{
		if (null === $site) {
			return 'UTC';
		}
		$raw = $this->readNonSecretScalar($site, 'timezone');

		return '' !== $raw ? $raw : 'UTC';
	}

	private function readTagline(?Site $site): string
	{
		if (null === $site) {
			return '';
		}
		foreach (['tagline', 'description'] as $key) {
			$val = $this->readNonSecretScalar($site, $key);
			if ('' !== $val) {
				return $val;
			}
		}

		return '';
	}

	private function readNonSecretScalar(Site $site, string $propertyName): string
	{
		foreach ($site->getProperties() as $prop) {
			if ($prop->getName() !== $propertyName) {
				continue;
			}
			if ($prop->isSecret()) {
				return '';
			}
			$val = $prop->getValue();

			return is_scalar($val) ? trim((string) $val) : '';
		}

		return '';
	}
}
