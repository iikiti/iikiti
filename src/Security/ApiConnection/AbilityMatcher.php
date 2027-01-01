<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use iikiti\CMS\Entity\Security\ApiConnection;

/**
 * Evaluates deny-wins glob-style ability grants for custom API/MCP connections.
 */
final class AbilityMatcher
{
	public function matches(ApiConnection $connection, string $requiredAbility, ?string $mcpApiId = null): bool
	{
		$candidates = [$requiredAbility];
		if (null !== $mcpApiId && '' !== $mcpApiId) {
			$candidates[] = 'mcp.tool.'.$mcpApiId;
		}

		foreach ($connection->getDeniedAbilities() as $deniedPattern) {
			foreach ($candidates as $candidate) {
				if (self::patternMatches($deniedPattern, $candidate)) {
					return false;
				}
			}
		}

		foreach ($connection->getAbilities() as $allowedPattern) {
			foreach ($candidates as $candidate) {
				if (self::patternMatches($allowedPattern, $candidate)) {
					return true;
				}
			}
		}

		return false;
	}

	public function hasGrantedSudoAbility(ApiConnection $connection, string $requiredAbility): bool
	{
		foreach ($connection->getDeniedAbilities() as $deniedPattern) {
			if (self::patternMatches($deniedPattern, $requiredAbility)) {
				return false;
			}
		}

		foreach ($connection->getGrantedSudoAbilities() as $grantedPattern) {
			if (self::patternMatches($grantedPattern, $requiredAbility)) {
				return true;
			}
		}

		return false;
	}

	public static function patternMatches(string $pattern, string $ability): bool
	{
		if ($pattern === $ability) {
			return true;
		}
		if (!str_contains($pattern, '*')) {
			return false;
		}

		$regex = '/^'.str_replace('\*', '.*', preg_quote($pattern, '/')).'$/i';

		return 1 === preg_match($regex, $ability);
	}
}
