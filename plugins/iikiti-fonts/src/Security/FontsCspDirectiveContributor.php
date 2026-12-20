<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Security;

use iikiti\CMS\Service\CspDirectiveContributorInterface;

/**
 * Ensures the default Content-Security-Policy explicitly permits only
 * same-origin webfonts (`font-src 'self'`), reinforcing GDPR privacy goals.
 */
final readonly class FontsCspDirectiveContributor implements CspDirectiveContributorInterface
{
	#[\Override]
	public function getDirectives(string $environment): array
	{
		return [
			'font-src' => ["'self'"],
		];
	}
}
