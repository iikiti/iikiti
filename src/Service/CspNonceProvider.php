<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Provides a single per-request CSP nonce shared between response headers and error renderers.
 * Note: CSP headers are emitted on non-2xx/3xx error responses when site security headers use
 * `SITE_MODE_FORCED_ON`; default site mode suppresses security headers on error statuses.
 */
final class CspNonceProvider implements ResetInterface
{
	private const REQUEST_ATTRIBUTE = '_iikiti_csp_nonce';

	private ?string $fallbackNonce = null;

	public function __construct(
		private readonly ?RequestStack $requestStack = null,
	) {
	}

	public static function createResolver(self $provider): \Closure
	{
		return static fn (): string => $provider->getNonce();
	}

	public function getNonce(?Request $request = null): string
	{
		$targetRequest = $this->requestStack?->getMainRequest() ?? $request ?? $this->requestStack?->getCurrentRequest();
		if ($targetRequest instanceof Request) {
			$existing = $targetRequest->attributes->get(self::REQUEST_ATTRIBUTE);
			if (is_string($existing) && '' !== $existing) {
				return $existing;
			}

			$nonce = $this->generateNonce();
			$targetRequest->attributes->set(self::REQUEST_ATTRIBUTE, $nonce);

			return $nonce;
		}

		return $this->fallbackNonce ??= $this->generateNonce();
	}

	public function reset(): void
	{
		$this->fallbackNonce = null;
	}

	private function generateNonce(): string
	{
		return base64_encode(random_bytes(16));
	}
}
