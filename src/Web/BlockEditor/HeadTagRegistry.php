<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Request-scoped deduplication registry for third-party `<head>` tags (e.g., GA4, GTM)
 * shared across core and plugin PageRenderContributorInterface implementations.
 */
final class HeadTagRegistry implements ResetInterface
{
	/** @var array<string,bool> */
	private array $claimed = [];

	/**
	 * Attempts to claim a provider + resource identifier pair for the current request.
	 * Returns true if this caller claimed it first, or false if already claimed.
	 */
	public function claim(string $provider, string $resourceId): bool
	{
		$key = strtolower(trim($provider)).':'.trim($resourceId);
		if ('' === $resourceId || isset($this->claimed[$key])) {
			return false;
		}
		$this->claimed[$key] = true;

		return true;
	}

	public function isClaimed(string $provider, string $resourceId): bool
	{
		$key = strtolower(trim($provider)).':'.trim($resourceId);

		return isset($this->claimed[$key]);
	}

	#[\Override]
	public function reset(): void
	{
		$this->claimed = [];
	}
}
