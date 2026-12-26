<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Security;

use iikiti\CMS\Service\CspDirectiveContributorInterface;

final readonly class WebPushCspDirectiveContributor implements CspDirectiveContributorInterface
{
	/** @return array<string, list<string>> */
	public function getDirectives(string $environment): array
	{
		// `worker-src 'self'` is now emitted globally by core's CoreServiceWorkerCspDirectiveContributor.
		return [];
	}
}
