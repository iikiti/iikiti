<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Security;

use iikiti\CMS\Service\CspDirectiveContributorInterface;

final readonly class WebPushCspDirectiveContributor implements CspDirectiveContributorInterface
{
	/** @return array<string, list<string>> */
	public function getDirectives(string $environment): array
	{
		return [
			'worker-src' => ["'self'"],
		];
	}
}
