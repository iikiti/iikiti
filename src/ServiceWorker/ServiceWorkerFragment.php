<?php

declare(strict_types=1);

namespace iikiti\CMS\ServiceWorker;

/**
 * Deterministic JavaScript fragment contributed to the composed root `/sw.js`.
 *
 * Fragments MUST NOT contain secrets, user data, or request-derived values,
 * and MUST NOT call `self.skipWaiting()` or `self.clients.claim()` directly
 * (the core ServiceWorkerComposer owns worker lifecycle).
 */
final readonly class ServiceWorkerFragment
{
	/**
	 * @param array<string, int|float|string|bool|null> $versionInputs       scalars hashed into IIKITI_SW_VERSION
	 * @param list<string>                              $activeCachePrefixes prefixes starting with `iikiti-` to retain during activate cleanup
	 */
	public function __construct(
		public string $script,
		public array $versionInputs = [],
		public bool $needsFetchHandler = false,
		public array $activeCachePrefixes = [],
	) {
	}
}
