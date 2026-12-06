<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Service\CspDirectiveContributorInterface;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds the configured `COLLAB_WS_URL` WebSocket origin to `connect-src` CSP
 * directives so live Yjs collaboration works without loosening `default-src`.
 */
final readonly class CollabCspDirectiveContributor implements CspDirectiveContributorInterface
{
	public function __construct(
		#[Autowire('%env(default::string:COLLAB_WS_URL)%')]
		private ?string $collabWsUrl = null,
	) {
	}

	#[\Override]
	public function getDirectives(string $environment): array
	{
		if (!is_string($this->collabWsUrl) || '' === trim($this->collabWsUrl)) {
			return [];
		}

		$origin = UriHelper::extractOrigin($this->collabWsUrl, ['ws', 'wss']);
		if (null === $origin) {
			return [];
		}

		return [
			'connect-src' => [$origin],
		];
	}
}
