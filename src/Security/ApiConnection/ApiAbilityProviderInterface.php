<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by plugins that expose custom API/MCP connection abilities.
 */
#[AutoconfigureTag('iikiti.api.ability_provider')]
interface ApiAbilityProviderInterface
{
	/**
	 * @return list<array{key: string, label: string, group: string, requiresSudo?: bool}>
	 */
	public function getAbilities(): array;
}
