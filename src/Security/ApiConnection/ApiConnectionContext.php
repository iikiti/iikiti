<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\ApiConnection;

use iikiti\CMS\Entity\Security\ApiConnection;

/**
 * Request-scoped container exposing the authenticated `ApiConnection` to
 * authorization subscribers, `SudoModeGuard`, and MCP tool filters.
 */
final readonly class ApiConnectionContext
{
	public const REQUEST_ATTRIBUTE = 'iikiti.api_connection';

	public function __construct(
		public ApiConnection $connection,
	) {
	}
}
