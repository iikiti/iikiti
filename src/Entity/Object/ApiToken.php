<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ApiTokenRepository;

#[ORM\Entity(repositoryClass: ApiTokenRepository::class)]
class ApiToken extends DbObject
{
	public const SITE_SPECIFIC = false;
	public const TOKEN_PREFIX = 'v2_';

	public function __construct()
	{
		$this->setProperties(new ArrayCollection());
	}

	#[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
	private ?string $token = null;

	#[ORM\Column(name: 'api_token_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $tokenHash = null;

	/** Transient raw token held in memory only when freshly minted or matched from session. */
	private ?string $plainToken = null;

	#[ORM\ManyToOne(targetEntity: User::class)]
	#[ORM\JoinColumn(name: 'api_token_user_id', referencedColumnName: 'id', nullable: true)]
	private ?User $user = null;

	#[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $expiresAt = null;

	/** @var array<string, int>|null */
	#[ORM\Column(name: 'api_token_auth_proofs', type: Types::JSON, nullable: true)]
	private ?array $authenticationProofs = null;

	#[ORM\Column(name: 'api_token_impersonation_session_id', type: Types::BIGINT, nullable: true)]
	private int|string|null $impersonationSessionId = null;

	public function getToken(): string
	{
		return $this->plainToken ?? $this->token ?? throw new \LogicException('API token value is missing.');
	}

	public function setToken(string $token): void
	{
		$this->token = null;
		$this->plainToken = $token;
		$this->tokenHash = hash('sha256', $token);
	}

	public function getTokenHash(): ?string
	{
		return $this->tokenHash;
	}

	public function setTokenHash(?string $tokenHash): void
	{
		$this->tokenHash = $tokenHash;
	}

	public function clearLegacyPlaintextToken(): void
	{
		$this->token = null;
	}

	public function setPlainToken(?string $plainToken): void
	{
		$this->plainToken = $plainToken;
	}

	public function isCurrentVersion(): bool
	{
		if (null !== $this->tokenHash && '' !== $this->tokenHash) {
			return true;
		}

		return null !== $this->token && str_starts_with($this->token, self::TOKEN_PREFIX);
	}

	public function getUser(): User
	{
		return $this->user ?? throw new \LogicException('API token has no owner.');
	}

	public function setUser(User $user): void
	{
		$this->user = $user;
		$this->setCreatorId($user->getId() ?? 0);
	}

	public function getExpiresAt(): ?\DateTimeInterface
	{
		return $this->expiresAt;
	}

	public function setExpiresAt(\DateTimeImmutable $expiresAt): void
	{
		$this->expiresAt = $expiresAt;
	}

	public function isExpired(): bool
	{
		return null === $this->expiresAt || $this->expiresAt < new \DateTimeImmutable();
	}

	/**
	 * @return array<string, int>
	 */
	public function getAuthenticationProofs(): array
	{
		return $this->authenticationProofs ?? [];
	}

	/**
	 * @param array<array-key, mixed> $proofs
	 */
	public function setAuthenticationProofs(array $proofs): void
	{
		$normalized = [];
		foreach ($proofs as $method => $timestamp) {
			if (\is_string($method) && \is_int($timestamp)) {
				$normalized[$method] = $timestamp;
			}
		}

		$this->authenticationProofs = [] === $normalized ? null : $normalized;
	}

	public function getImpersonationSessionId(): ?int
	{
		return null !== $this->impersonationSessionId ? (int) $this->impersonationSessionId : null;
	}

	public function setImpersonationSessionId(?int $impersonationSessionId): void
	{
		$this->impersonationSessionId = $impersonationSessionId;
	}
}
