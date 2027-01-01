<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Security;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Single-use, short-TTL OAuth 2.1 Authorization Code bound to a PKCE `S256`
 * challenge and exact redirect URI.
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_authorization_codes')]
#[ORM\Index(name: 'idx_oauth_codes_client', columns: ['client_id'])]
#[ORM\Index(name: 'idx_oauth_codes_expires', columns: ['expires_at'])]
class OAuthAuthorizationCode
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'code_hash', type: Types::STRING, length: 64, unique: true)]
	private string $codeHash;

	#[ORM\Column(name: 'client_id', type: Types::STRING, length: 64)]
	private string $clientId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'redirect_uri', type: Types::STRING, length: 512)]
	private string $redirectUri;

	/** @var list<string> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $scopes;

	/** @var list<string> */
	#[ORM\Column(name: 'sudo_scopes', type: Types::JSON, options: ['jsonb' => true])]
	private array $sudoScopes;

	#[ORM\Column(name: 'code_challenge', type: Types::STRING, length: 128)]
	private string $codeChallenge;

	#[ORM\Column(name: 'code_challenge_method', type: Types::STRING, length: 16)]
	private string $codeChallengeMethod;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'consumed_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $consumedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param list<string> $scopes
	 * @param list<string> $sudoScopes
	 */
	public function __construct(
		string $codeHash,
		string $clientId,
		int $userId,
		string $redirectUri,
		array $scopes,
		array $sudoScopes,
		string $codeChallenge,
		string $codeChallengeMethod,
		\DateTimeImmutable $expiresAt,
	) {
		$this->codeHash = $codeHash;
		$this->clientId = $clientId;
		$this->userId = $userId;
		$this->redirectUri = $redirectUri;
		$this->scopes = array_values(array_unique($scopes));
		$this->sudoScopes = array_values(array_unique($sudoScopes));
		$this->codeChallenge = $codeChallenge;
		$this->codeChallengeMethod = $codeChallengeMethod;
		$this->expiresAt = $expiresAt;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getClientId(): string
	{
		return $this->clientId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getRedirectUri(): string
	{
		return $this->redirectUri;
	}

	/** @return list<string> */
	public function getScopes(): array
	{
		return $this->scopes;
	}

	/** @return list<string> */
	public function getSudoScopes(): array
	{
		return $this->sudoScopes;
	}

	public function getCodeChallenge(): string
	{
		return $this->codeChallenge;
	}

	public function getCodeChallengeMethod(): string
	{
		return $this->codeChallengeMethod;
	}

	public function isExpired(?\DateTimeImmutable $now = null): bool
	{
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->expiresAt <= $now;
	}

	public function isConsumed(): bool
	{
		return null !== $this->consumedAt;
	}

	public function consume(): self
	{
		$this->consumedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
