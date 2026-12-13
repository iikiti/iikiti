<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

use iikiti\CMS\Webhook\PublicHttpUrlValidator;
use Uri\Rfc3986\Uri;

/**
 * Enforces SSRF protection and strict per-vendor host allowlists on connector
 * webhook URLs and dynamic vendor instance URLs (e.g., Salesforce instance_url).
 */
final readonly class ConnectorWebhookUrlValidator
{
	public function __construct(
		private PublicHttpUrlValidator $publicUrlValidator,
	) {
	}

	/**
	 * Validates that $url is a safe HTTPS public URL whose host matches at least
	 * one exact host or wildcard suffix (e.g. '*.webhook.office.com').
	 *
	 * @param list<string> $allowedHostPatterns
	 *
	 * @throws \InvalidArgumentException
	 */
	public function assertValidForHosts(string $url, array $allowedHostPatterns): string
	{
		$validated = $this->publicUrlValidator->assertValid(trim($url));
		try {
			$uri = new Uri($validated);
		} catch (\Throwable $e) {
			throw new \InvalidArgumentException('Connector URL is malformed.', 0, $e);
		}

		$scheme = strtolower($uri->getScheme() ?? '');
		$host = strtolower($uri->getHost() ?? '');

		if ('https' !== $scheme) {
			throw new \InvalidArgumentException('Connector URL must use HTTPS.');
		}
		if ('' === $host) {
			throw new \InvalidArgumentException('Connector URL must include a valid host.');
		}
		if (null !== $uri->getUserInfo()) {
			throw new \InvalidArgumentException('Connector URL must not contain embedded credentials.');
		}

		foreach ($allowedHostPatterns as $pattern) {
			$normalized = strtolower(trim($pattern));
			if ('' === $normalized) {
				continue;
			}
			if (str_starts_with($normalized, '*.')) {
				$suffix = substr($normalized, 1);
				if (str_ends_with($host, $suffix) && strlen($host) > strlen($suffix)) {
					return $validated;
				}
			} elseif ($host === $normalized) {
				return $validated;
			}
		}

		throw new \InvalidArgumentException(sprintf('Host "%s" is not in the allowed host list for this connector.', $host));
	}
}
