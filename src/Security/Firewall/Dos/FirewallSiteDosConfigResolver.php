<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Dos;

/**
 * Provides default/effective firewall DoS auto-ban configuration for plugins
 * (such as iikiti-forms) calling FirewallAutoBanManager::recordStrike().
 */
final readonly class FirewallSiteDosConfigResolver
{
	/**
	 * @return array<string,mixed>
	 */
	public function resolveForSite(int $siteId): array
	{
		return [
			'autoBanEnabled' => true,
			'autoBanWindow' => 300,
			'autoBanStrikeThreshold' => 5,
			'autoBanAction' => 'enforce',
			'autoBanDurations' => [300, 900, 3600, 86400],
		];
	}
}
