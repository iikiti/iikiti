<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\ConsentManagement\Repository\ConsentGroupRepository;

#[ORM\Entity(repositoryClass: ConsentGroupRepository::class)]
#[ORM\Table(name: 'consent_groups')]
#[ORM\UniqueConstraint(name: 'uniq_consent_groups_slug', columns: ['slug'])]
class ConsentGroup
{
	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(type: Types::STRING, length: 64)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 160)]
	private string $name;

	#[ORM\Column(name: 'cookie_domain', type: Types::STRING, length: 255, nullable: true)]
	private ?string $cookieDomain = null;

	#[ORM\Column(name: 'policy_version', type: Types::INTEGER)]
	private int $policyVersion = 1;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'config_json', type: Types::JSON)]
	private array $config = [];

	#[ORM\Column(name: 'created_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIME_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(string $slug, string $name)
	{
		$this->slug = $slug;
		$this->name = $name;
		$now = new \DateTimeImmutable();
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): void
	{
		$this->slug = $slug;
		$this->touch();
	}

	public function getName(): string
	{
		return $this->name;
	}

	public function setName(string $name): void
	{
		$this->name = $name;
		$this->touch();
	}

	public function getCookieDomain(): ?string
	{
		return $this->cookieDomain;
	}

	public function setCookieDomain(?string $cookieDomain): void
	{
		$this->cookieDomain = $cookieDomain;
		$this->touch();
	}

	public function getPolicyVersion(): int
	{
		return $this->policyVersion;
	}

	public function setPolicyVersion(int $policyVersion): void
	{
		$this->policyVersion = max(1, $policyVersion);
		$this->touch();
	}

	/** @return array<string,mixed> */
	public function getConfig(): array
	{
		return $this->config;
	}

	/** @param array<string,mixed> $config */
	public function setConfig(array $config): void
	{
		$this->config = $config;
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
		$this->updatedAt = new \DateTimeImmutable();
	}
}
