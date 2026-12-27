<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Crypto;

/**
 * Domain-separated HMAC-SHA256 signer for directory owner-edit tokens:
 * `dir_edit1.<tokenId>.<expiresAtUnix>.<base64urlSig>`
 *
 * Supports comma-separated rotating secrets (first entry signs, all verify).
 */
final readonly class DirectoryOwnerEditTokenSigner
{
	private const PREFIX = 'dir_edit1';
	private const DOMAIN = 'iikiti:directory:owner-edit:v1';

	/** @var list<string> */
	private array $secrets;

	public function __construct(#[\SensitiveParameter] string $signingSecret)
	{
		$parts = array_values(array_filter(array_map('trim', explode(',', $signingSecret)), static fn (string $s): bool => '' !== $s));
		if ([] === $parts) {
			throw new \InvalidArgumentException('Directory owner-edit token signing secret cannot be empty.');
		}
		$this->secrets = $parts;
	}

	public function sign(
		string $tokenId,
		int $siteId,
		int $entryId,
		int $profileId,
		string $stateSalt,
		int $expiresAtUnix,
	): string {
		$canonical = $this->canonical($tokenId, $siteId, $entryId, $profileId, $stateSalt, $expiresAtUnix);
		$sig = $this->computeSignature($canonical, $this->secrets[0]);

		return sprintf('%s.%s.%d.%s', self::PREFIX, $tokenId, $expiresAtUnix, $sig);
	}

	/**
	 * @return array{tokenId:string,expiresAt:int,sig:string}|null
	 */
	public function parse(string $encoded): ?array
	{
		$trimmed = trim($encoded);
		if (1 !== preg_match('/^dir_edit1\.([a-f0-9]{32})\.(\d{1,12})\.([A-Za-z0-9_-]{43})$/', $trimmed, $m)) {
			return null;
		}

		return [
			'tokenId' => $m[1],
			'expiresAt' => (int) $m[2],
			'sig' => $m[3],
		];
	}

	public function verify(
		string $tokenId,
		int $siteId,
		int $entryId,
		int $profileId,
		string $stateSalt,
		int $expiresAtUnix,
		string $providedSig,
	): bool {
		$canonical = $this->canonical($tokenId, $siteId, $entryId, $profileId, $stateSalt, $expiresAtUnix);
		foreach ($this->secrets as $secret) {
			$expected = $this->computeSignature($canonical, $secret);
			if (hash_equals($expected, $providedSig)) {
				return true;
			}
		}

		return false;
	}

	private function canonical(
		string $tokenId,
		int $siteId,
		int $entryId,
		int $profileId,
		string $stateSalt,
		int $expiresAtUnix,
	): string {
		return sprintf('%s|%s|%d|%d|%d|%s|%d', self::DOMAIN, $tokenId, $siteId, $entryId, $profileId, $stateSalt, $expiresAtUnix);
	}

	private function computeSignature(string $canonical, #[\SensitiveParameter] string $secret): string
	{
		$derivedKey = hash_hmac('sha256', self::DOMAIN, $secret, true);
		$raw = hash_hmac('sha256', $canonical, $derivedKey, true);

		return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
	}
}
