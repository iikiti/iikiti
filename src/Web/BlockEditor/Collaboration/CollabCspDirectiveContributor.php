<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Service\CspDirectiveContributorInterface;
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

		$parts = parse_url(trim($this->collabWsUrl));
		if (!is_array($parts)) {
			return [];
		}

		$scheme = strtolower((string) ($parts['scheme'] ?? ''));
		$host = (string) ($parts['host'] ?? '');
		if (!in_array($scheme, ['ws', 'wss'], true) || '' === $host) {
			return [];
		}

		$origin = $scheme.'://'.$host;
		if (isset($parts['port'])) {
			$origin .= ':'.$parts['port'];
		}

		return [
			'connect-src' => [$origin],
		];
	}
}
