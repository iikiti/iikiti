<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Attribute;

/**
 * Declares the granular API/MCP connection ability required to invoke a
 * controller class or action when authenticated via an `ApiConnection`.
 */
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final readonly class RequireApiAbility
{
	public function __construct(
		public string $ability,
	) {
	}
}
