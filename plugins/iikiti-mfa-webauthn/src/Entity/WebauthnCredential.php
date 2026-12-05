<?php

declare(strict_types=1);

namespace iikiti\Extension\MfaWebauthn\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\MfaWebauthn\Repository\WebauthnCredentialRepository;

/**
 * Standalone entity storing WebAuthn / FIDO2 public-key credentials owned by a User.
 *
 * Justified standalone exception (see docs/database-objects.md): cryptographic
 * credential material requiring global uniqueness on `credential_id_hash`,
 * binary/base64url COSE public keys, and atomic `sign_count` updates with
 * clone detection.
 */
#[ORM\Entity(repositoryClass: WebauthnCredentialRepository::class)]
#[ORM\Table(name: 'webauthn_credentials')]
#[ORM\UniqueConstraint(name: 'uniq_webauthn_credential_id_hash', columns: ['credential_id_hash'])]
#[ORM\Index(name: 'idx_webauthn_cred_user', columns: ['user_id'])]
#[ORM\Index(name: 'idx_webauthn_cred_handle', columns: ['user_handle'])]
class WebauthnCredential
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'credential_id_hash', type: Types::STRING, length: 64)]
	private string $credentialIdHash;

	#[ORM\Column(name: 'credential_id', type: Types::TEXT)]
	private string $credentialId;

	#[ORM\Column(name: 'public_key_cose', type: Types::TEXT)]
	private string $publicKeyCose;

	#[ORM\Column(name: 'user_handle', type: Types::STRING, length: 128)]
	private string $userHandle;

	#[ORM\Column(name: 'sign_count', type: Types::BIGINT, options: ['default' => 0])]
	private int $signCount = 0;

	#[ORM\Column(name: 'aaguid', type: Types::STRING, length: 36, nullable: true)]
	private ?string $aaguid = null;

	/** @var list<string> */
	#[ORM\Column(name: 'transports', type: Types::JSON, options: ['jsonb' => true])]
	private array $transports = [];

	#[ORM\Column(name: 'backup_eligible', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $backupEligible = false;

	#[ORM\Column(name: 'backup_state', type: Types::BOOLEAN, options: ['default' => false])]
	private bool $backupState = false;

	#[ORM\Column(name: 'label', type: Types::STRING, length: 120)]
	private string $label;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'last_used_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastUsedAt = null;

	#[ORM\Column(name: 'revoked_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $revokedAt = null;

	/**
	 * @param list<string> $transports
	 */
	public function __construct(
		int $userId,
		string $credentialId,
		string $publicKeyCose,
		string $userHandle,
		string $label,
		int $signCount = 0,
		?string $aaguid = null,
		array $transports = [],
		bool $backupEligible = false,
		bool $backupState = false,
		?\DateTimeImmutable $createdAt = null,
	) {
		$this->userId = $userId;
		$this->credentialId = $credentialId;
		$this->credentialIdHash = hash('sha256', $credentialId);
		$this->publicKeyCose = $publicKeyCose;
		$this->userHandle = $userHandle;
		$this->label = mb_substr('' !== trim($label) ? trim($label) : 'Passkey', 0, 120);
		$this->signCount = max(0, $signCount);
		$this->aaguid = $aaguid;
		$this->transports = array_values(array_filter($transports, static fn (string $t): bool => '' !== $t));
		$this->backupEligible = $backupEligible;
		$this->backupState = $backupState;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getCredentialIdHash(): string
	{
		return $this->credentialIdHash;
	}

	public function getCredentialId(): string
	{
		return $this->credentialId;
	}

	public function getPublicKeyCose(): string
	{
		return $this->publicKeyCose;
	}

	public function getUserHandle(): string
	{
		return $this->userHandle;
	}

	public function getSignCount(): int
	{
		return $this->signCount;
	}

	public function setSignCount(int $signCount): void
	{
		$this->signCount = max(0, $signCount);
	}

	public function getAaguid(): ?string
	{
		return $this->aaguid;
	}

	/** @return list<string> */
	public function getTransports(): array
	{
		return $this->transports;
	}

	public function isBackupEligible(): bool
	{
		return $this->backupEligible;
	}

	public function isBackupState(): bool
	{
		return $this->backupState;
	}

	public function setBackupState(bool $backupState): void
	{
		$this->backupState = $backupState;
	}

	public function getLabel(): string
	{
		return $this->label;
	}

	public function setLabel(string $label): void
	{
		$trimmed = trim($label);
		if ('' === $trimmed) {
			throw new \InvalidArgumentException('Passkey label cannot be empty.');
		}
		$this->label = mb_substr($trimmed, 0, 120);
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getLastUsedAt(): ?\DateTimeImmutable
	{
		return $this->lastUsedAt;
	}

	public function setLastUsedAt(?\DateTimeImmutable $lastUsedAt): void
	{
		$this->lastUsedAt = $lastUsedAt;
	}

	public function getRevokedAt(): ?\DateTimeImmutable
	{
		return $this->revokedAt;
	}

	public function isRevoked(): bool
	{
		return null !== $this->revokedAt;
	}

	public function revoke(?\DateTimeImmutable $at = null): void
	{
		$this->revokedAt = $at ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->id,
			'userId' => $this->userId,
			'label' => $this->label,
			'aaguid' => $this->aaguid,
			'transports' => $this->transports,
			'backupEligible' => $this->backupEligible,
			'backupState' => $this->backupState,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'lastUsedAt' => $this->lastUsedAt?->format(\DateTimeInterface::ATOM),
			'revokedAt' => $this->revokedAt?->format(\DateTimeInterface::ATOM),
		];
	}
}
