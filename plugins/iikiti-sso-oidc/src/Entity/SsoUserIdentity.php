<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoOidc\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\SsoOidc\Repository\SsoUserIdentityRepository;

#[ORM\Entity(repositoryClass: SsoUserIdentityRepository::class)]
#[ORM\Table(name: 'sso_user_identities')]
#[ORM\UniqueConstraint(name: 'uniq_sso_identity_provider_subject', columns: ['provider_id', 'external_subject'])]
#[ORM\Index(name: 'idx_sso_identity_user', columns: ['user_id'])]
class SsoUserIdentity
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'provider_id', type: Types::BIGINT)]
	private int $providerId;

	#[ORM\Column(name: 'user_id', type: Types::BIGINT)]
	private int $userId;

	#[ORM\Column(name: 'external_subject', type: Types::STRING, length: 255)]
	private string $externalSubject;

	#[ORM\Column(name: 'external_email', type: Types::STRING, length: 320, nullable: true)]
	private ?string $externalEmail = null;

	/** @var array<int|string, list<string>> */
	#[ORM\Column(name: 'managed_roles', type: Types::JSON, options: ['jsonb' => true])]
	private array $managedRoles = [];

	#[ORM\Column(name: 'last_login_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastLoginAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $providerId,
		int $userId,
		string $externalSubject,
		?string $externalEmail = null,
		?\DateTimeImmutable $createdAt = null,
	) {
		$this->providerId = $providerId;
		$this->userId = $userId;
		$this->externalSubject = $externalSubject;
		$this->externalEmail = $externalEmail;
		$this->createdAt = $createdAt ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getProviderId(): int
	{
		return $this->providerId;
	}

	public function getUserId(): int
	{
		return $this->userId;
	}

	public function getExternalSubject(): string
	{
		return $this->externalSubject;
	}

	public function getExternalEmail(): ?string
	{
		return $this->externalEmail;
	}

	public function setExternalEmail(?string $externalEmail): void
	{
		$this->externalEmail = $externalEmail;
	}

	/**
	 * @return list<string>
	 */
	public function getManagedRolesForScope(int $siteId): array
	{
		return $this->managedRoles[$siteId] ?? $this->managedRoles[(string) $siteId] ?? [];
	}

	/**
	 * @param list<string> $roles
	 */
	public function setManagedRolesForScope(int $siteId, array $roles): void
	{
		$this->managedRoles[(string) $siteId] = array_values(array_unique($roles));
	}

	public function setLastLoginAt(\DateTimeImmutable $at): void
	{
		$this->lastLoginAt = $at;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->id,
			'providerId' => $this->providerId,
			'userId' => $this->userId,
			'externalSubject' => $this->externalSubject,
			'externalEmail' => $this->externalEmail,
			'managedRoles' => $this->managedRoles,
			'lastLoginAt' => $this->lastLoginAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
