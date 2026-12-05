<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Service;

use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resolves the WebAuthn Relying Party ID, display name, and allowed origins
 * for the current request/site.
 */
final class WebauthnRelyingPartyResolver
{
	public function resolveRpId(Request $request): string
	{
		$requestHost = strtolower($request->getHost());
		$configured = $_ENV['IIKITI_WEBAUTHN_RP_ID'] ?? $_SERVER['IIKITI_WEBAUTHN_RP_ID'] ?? null;
		if (\is_string($configured) && '' !== trim($configured)) {
			$candidate = strtolower(trim($configured));
			if ($this->isValidRpIdForHost($candidate, $requestHost)) {
				return $candidate;
			}
		}

		return $requestHost;
	}

	public function resolveRpName(Request $request): string
	{
		try {
			$site = SiteRegistry::getCurrent();
			$name = $site->getProperties()->get('name')?->getValue();
			if (\is_string($name) && '' !== trim($name)) {
				return trim($name);
			}
		} catch (\Throwable) {
			// Fall back to host name when no site is resolved.
		}

		return $request->getHost();
	}

	/**
	 * @return list<string>
	 */
	public function resolveAllowedOrigins(Request $request): array
	{
		$scheme = $request->isSecure() ? 'https' : $request->getScheme();
		$host = strtolower($request->getHost());
		$port = $request->getPort();
		$origin = sprintf('%s://%s', $scheme, $host);
		if (null !== $port && !(('https' === $scheme && 443 === $port) || ('http' === $scheme && 80 === $port))) {
			$origin .= ':'.$port;
		}

		return [$origin];
	}

	public function isValidRpIdForHost(string $rpId, string $host): bool
	{
		$rpId = strtolower(trim($rpId));
		$host = strtolower(trim($host));
		if ('' === $rpId || '' === $host) {
			return false;
		}
		if ($rpId === $host) {
			return true;
		}

		return str_ends_with($host, '.'.$rpId);
	}
}
