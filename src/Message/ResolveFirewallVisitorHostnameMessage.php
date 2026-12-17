<?php

declare(strict_types=1);

namespace iikiti\CMS\Message;

/**
 * Asynchronous background job to resolve the reverse-DNS (PTR) hostname of a visitor IP
 * without blocking HTTP page rendering.
 */
final readonly class ResolveFirewallVisitorHostnameMessage
{
	public function __construct(
		public string $ipAddress,
		public int $siteId = 0,
		public string $requestedAt = '',
	) {
	}
}
