<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Security;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Url\UriHelper;

/**
 * Registered OAuth 2.1 client for remote MCP and API authorization flows.
 * Public clients (PKCE) leave `clientSecretHash` null.
 */
#[ORM\Entity]
#[ORM\Table(name: 'oauth_clients')]
#[ORM\Index(name: 'idx_oauth_clients_revoked', columns: ['revoked_at'])]
class OAuthClient
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'client_id', type: Types::STRING, length: 64, unique: true)]
	private string $clientId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $name;

	#[ORM\Column(name: 'client_secret_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $clientSecretHash;

	/** @var list<string> */
	#[ORM\Column(name: 'redirect_uris', type: Types::JSON, options: ['jsonb' => true])]
	private array $redirectUris;

	/** @var list<string> */
	#[ORM\Column(name: 'allowed_scopes', type: Types::JSON, options: ['jsonb' => true])]
	private array $allowedScopes;

	#[ORM\Column(type: Types::STRING, length: 16, options: ['default' => ApiConnection::CHANNEL_MCP])]
	private string $channel;

	#[ORM\Column(name: 'created_by_user_id', type: Types::BIGINT)]
	private int $createdByUserId;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param list<string> $redirectUris
	 * @param list<string> $allowedScopes
	 */
	public function __construct(
		string $clientId,
		string $name,
		array $redirectUris,
		array $allowedScopes,
		int $createdByUserId,
		?string $clientSecretHash = null,
		string $channel = ApiConnection::CHANNEL_MCP,
	) {
		$this->clientId = $clientId;
		$this->name = trim($name);
		$this->redirectUris = array_values(array_unique($redirectUris));
		$this->allowedScopes = array_values(array_unique($allowedScopes));
		$this->createdByUserId = $createdByUserId;
		$this->clientSecretHash = $clientSecretHash;
		$this->channel = $channel;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): int|string|null
	{
		return $this->id;
	}

	public function getClientId(): string
	{
		return $this->clientId;
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function getClientSecretHash(): ?string
	{
		return $this->clientSecretHash;
	}

	/** @return list<string> */
	public function getRedirectUris(): array
	{
		return $this->redirectUris;
	}

	/** @return list<string> */
	public function getAllowedScopes(): array
	{
		return $this->allowedScopes;
	}

	public function getChannel(): string
	{
		return $this->channel;
	}

	public function isActive(): bool
	{
		return null === $this->revokedAt;
	}

	public function revoke(): self
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->revokedAt = $now;
		$this->updatedAt = $now;

		return $this;
	}

	public function isRedirectUriAllowed(string $uri): bool
	{
		return in_array($uri, $this->redirectUris, true);
	}

	public static function isValidRedirectUri(string $uri): bool
	{
		$parsed = UriHelper::parseAbsoluteAuthorityUrl($uri, ['https', 'http'], allowCredentials: false, allowQuery: true, allowFragment: false);
		if (null === $parsed) {
			return false;
		}
		$scheme = strtolower($parsed->getScheme());
		$host = strtolower((string) UriHelper::extractNormalizedHost($uri, stripIpv6Brackets: false, stripTrailingDot: true));
		if ('https' === $scheme) {
			return true;
		}

		// Loopback HTTP is permitted by RFC 8252 / OAuth 2.1 for local native/MCP clients.
		return 'http' === $scheme && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
	}

	/** @return array<string, mixed> */
	public function toPublicArray(): array
	{
		return [
			'id' => null !== $this->id ? (int) $this->id : null,
			'clientId' => $this->clientId,
			'name' => $this->name,
			'isPublic' => null === $this->clientSecretHash,
			'redirectUris' => $this->redirectUris,
			'allowedScopes' => $this->allowedScopes,
			'channel' => $this->channel,
			'active' => $this->isActive(),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
