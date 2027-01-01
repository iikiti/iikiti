<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Security;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Rotating OAuth 2.1 refresh token linked to the issued `ApiConnection`.
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_refresh_tokens')]
#[ORM\Index(name: 'idx_oauth_refresh_client_user', columns: ['client_id', 'user_id'])]
#[ORM\Index(name: 'idx_oauth_refresh_expires', columns: ['expires_at'])]
class OAuthRefreshToken
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'token_hash', type: Types::STRING, length: 64, unique: true)]
	private string $tokenHash;

	#[ORM\Column(name: 'client_id', type: Types::STRING, length: 64)]
	private string $clientId;

	#[ORM\Column(name: 'api_connection_id', type: Types::BIGINT)]
	private int $apiConnectionId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	/** @var list<string> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $scopes;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/** @param list<string> $scopes */
	public function __construct(
		string $tokenHash,
		string $clientId,
		int $apiConnectionId,
		int $userId,
		array $scopes,
		\DateTimeImmutable $expiresAt,
	) {
		$this->tokenHash = $tokenHash;
		$this->clientId = $clientId;
		$this->apiConnectionId = $apiConnectionId;
		$this->userId = $userId;
		$this->scopes = array_values(array_unique($scopes));
		$this->expiresAt = $expiresAt;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getClientId(): string
	{
		return $this->clientId;
	}

	public function getApiConnectionId(): int
	{
		return $this->apiConnectionId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	/** @return list<string> */
	public function getScopes(): array
	{
		return $this->scopes;
	}

	public function isActive(?\DateTimeImmutable $now = null): bool
	{
		if (null !== $this->revokedAt) {
			return false;
		}
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this->expiresAt > $now;
	}

	public function revoke(): self
	{
		$this->revokedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		return $this;
	}
}
