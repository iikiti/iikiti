<?php

declare(strict_types=1);

namespace iikiti\CMS\Service;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Provides a single per-request CSP nonce shared between response headers and Twig templates.
 * Returns an empty string when edge CSP hash mode (`_iikiti_edge_csp_hash_mode`) is active so
 * per-request nonces are never baked into shared edge-cached HTML.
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
			if (true === $targetRequest->attributes->get('_iikiti_edge_csp_hash_mode')) {
				return '';
			}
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
