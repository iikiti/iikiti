<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Aggregated privacy/consent declarations for a single plugin.
 */
final readonly class ConsentPluginDeclaration
{
	/**
	 * @param list<CookieDeclaration>     $cookies
	 * @param list<StorageKeyDeclaration> $storageKeys
	 * @param list<ServiceDeclaration>    $services
	 */
	public function __construct(
		public string $pluginSlug,
		public array $cookies = [],
		public array $storageKeys = [],
		public array $services = [],
	) {
	}
}
