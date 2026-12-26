<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\Security;

use iikiti\CMS\Service\CspDirectiveContributorInterface;

final readonly class PwaCspDirectiveContributor implements CspDirectiveContributorInterface
{
	#[\Override]
	public function getDirectives(string $environment): array
	{
		return [
			'manifest-src' => ["'self'"],
		];
	}
}
