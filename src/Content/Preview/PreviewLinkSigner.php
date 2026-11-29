<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use iikiti\CMS\Entity\Content\ContentPreviewLink;
use Psr\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\UriSigner;

/**
 * Generates and verifies HMAC-SHA256 signed shareable preview URLs using
 * Symfony's {@see UriSigner} and a rotating `PREVIEW_SIGNING_SECRET` keyring.
 */
final readonly class PreviewLinkSigner
{
	private const TOKEN_PATTERN = '/^[a-f0-9]{32}$/';

	public function __construct(
		#[Autowire('%preview_signing_secret%')]
		private string $signingSecret = '',
		#[Autowire('%kernel.secret%')]
		private string $applicationSecret = '',
		private ?ClockInterface $clock = null,
	) {
	}

	public function sign(ContentPreviewLink $link): string
	{
		$unsignedUri = '/_preview/'.$link->getTokenId();
		$expiresTimestamp = $link->getExpiresAt()->getTimestamp();

		return $this->createSigner()->sign($unsignedUri, $expiresTimestamp, self::stateToken($link));
	}

	public function verify(ContentPreviewLink $link, int $expiresAt, string $signature, ?int $now = null): bool
	{
		if (1 !== preg_match(self::TOKEN_PATTERN, $link->getTokenId())) {
			return false;
		}
		if ('' === $signature || 1 !== preg_match('/^[A-Za-z0-9_-]{43}$/', $signature)) {
			return false;
		}

		$canonicalUri = '/_preview/'.$link->getTokenId().'?'.http_build_query([
			'_expiration' => (string) $expiresAt,
			'_hash' => $signature,
		], '', '&', PHP_QUERY_RFC3986);

		return $this->createSigner($now)->check($canonicalUri, self::stateToken($link));
	}

	public static function stateToken(ContentPreviewLink $link): string
	{
		return hash('sha256', implode('|', [
			$link->getTokenId(),
			(string) $link->getSiteId(),
			$link->getObjectType(),
			(string) $link->getObjectId(),
			$link->getMode(),
			(string) ($link->getRevisionNumber() ?? ''),
			$link->getPreviewAt()?->format('U') ?? '',
			$link->getStateSalt(),
		]));
	}

	private function createSigner(?int $now = null): UriSigner
	{
		$clock = null !== $now ? new class($now) implements ClockInterface {
			public function __construct(private readonly int $timestamp)
			{
			}

			public function now(): \DateTimeImmutable
			{
				return \DateTimeImmutable::createFromTimestamp($this->timestamp);
			}
		} : $this->clock;

		return new UriSigner($this->secrets(), '_hash', '_expiration', $clock);
	}

	/** @return non-empty-list<string> */
	private function secrets(): array
	{
		if ('' !== trim($this->signingSecret)) {
			$parts = array_values(array_filter(
				array_map('trim', explode(',', $this->signingSecret)),
				static fn (string $secret): bool => '' !== $secret,
			));
			if ([] !== $parts) {
				return $parts;
			}
		}

		$fallback = trim($this->applicationSecret);
		if ('' === $fallback) {
			throw new \RuntimeException('A preview signing secret or APP_SECRET must be configured.');
		}

		return [$fallback];
	}
}
