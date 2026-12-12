<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\SsoScim\Repository\ScimResourceRepository;

#[ORM\Entity(repositoryClass: ScimResourceRepository::class)]
#[ORM\Table(name: 'scim_resources')]
#[ORM\UniqueConstraint(name: 'uniq_scim_resource_scim_id', columns: ['scim_id'])]
#[ORM\UniqueConstraint(name: 'uniq_scim_resource_client_type_obj', columns: ['client_id', 'resource_type', 'cms_object_id'])]
#[ORM\Index(name: 'idx_scim_resource_client_type', columns: ['client_id', 'resource_type'])]
#[ORM\Index(name: 'idx_scim_resource_cms_object', columns: ['cms_object_id'])]
class ScimResource
{
	public const string TYPE_USER = 'User';
	public const string TYPE_GROUP = 'Group';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'client_id', type: Types::BIGINT)]
	private int $clientId;

	#[ORM\Column(name: 'resource_type', type: Types::STRING, length: 16)]
	private string $resourceType;

	#[ORM\Column(name: 'scim_id', type: Types::STRING, length: 36)]
	private string $scimId;

	#[ORM\Column(name: 'cms_object_id', type: Types::BIGINT)]
	private int $cmsObjectId;

	#[ORM\Column(name: 'external_id', type: Types::STRING, length: 255, nullable: true)]
	private ?string $externalId = null;

	#[ORM\Column(name: 'owns_object', type: Types::BOOLEAN)]
	private bool $ownsObject;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $active = true;

	/** @var array<int|string, list<string>> */
	#[ORM\Column(name: 'managed_roles', type: Types::JSON, options: ['jsonb' => true])]
	private array $managedRoles = [];

	/** @var array<string, mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $attributes = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $clientId,
		string $resourceType,
		string $scimId,
		int $cmsObjectId,
		bool $ownsObject,
		?string $externalId = null,
		?\DateTimeImmutable $now = null,
	) {
		$ts = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->clientId = $clientId;
		$this->resourceType = $resourceType;
		$this->scimId = $scimId;
		$this->cmsObjectId = $cmsObjectId;
		$this->ownsObject = $ownsObject;
		$this->externalId = $externalId;
		$this->createdAt = $ts;
		$this->updatedAt = $ts;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getClientId(): int
	{
		return $this->clientId;
	}

	public function getResourceType(): string
	{
		return $this->resourceType;
	}

	public function getScimId(): string
	{
		return $this->scimId;
	}

	public function getCmsObjectId(): int
	{
		return $this->cmsObjectId;
	}

	public function getExternalId(): ?string
	{
		return $this->externalId;
	}

	public function setExternalId(?string $externalId): void
	{
		$this->externalId = null !== $externalId && '' !== trim($externalId) ? trim($externalId) : null;
		$this->touch();
	}

	public function isOwnsObject(): bool
	{
		return $this->ownsObject;
	}

	public function isActive(): bool
	{
		return $this->active;
	}

	public function setActive(bool $active): void
	{
		$this->active = $active;
		$this->touch();
	}

	/**
	 * @return array<int|string, list<string>>
	 */
	public function getManagedRoles(): array
	{
		return $this->managedRoles;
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
		$this->touch();
	}

	/**
	 * @return array<string, mixed>
	 */
	public function getAttributes(): array
	{
		return $this->attributes;
	}

	/**
	 * @param array<string, mixed> $attributes
	 */
	public function setAttributes(array $attributes): void
	{
		$this->attributes = $attributes;
		$this->touch();
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getUpdatedAt(): \DateTimeImmutable
	{
		return $this->updatedAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->id,
			'clientId' => $this->clientId,
			'resourceType' => $this->resourceType,
			'scimId' => $this->scimId,
			'cmsObjectId' => $this->cmsObjectId,
			'externalId' => $this->externalId,
			'ownsObject' => $this->ownsObject,
			'active' => $this->active,
			'managedRoles' => $this->managedRoles,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
