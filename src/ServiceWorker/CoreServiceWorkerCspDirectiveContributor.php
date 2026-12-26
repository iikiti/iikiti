<?php

declare(strict_types=1);

namespace iikiti\CMS\ServiceWorker;

use iikiti\CMS\Service\CspDirectiveContributorInterface;

/**
 * Emits `worker-src 'self'` globally for the core-owned `/sw.js` endpoint so
 * both web-push-only and PWA sites allow root-scoped Service Worker registration.
 */
final readonly class CoreServiceWorkerCspDirectiveContributor implements CspDirectiveContributorInterface
{
	#[\Override]
	public function getDirectives(string $environment): array
	{
		return [
			'worker-src' => ["'self'"],
		];
	}
}
