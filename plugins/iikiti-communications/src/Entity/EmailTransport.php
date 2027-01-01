<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\Attribute\DbObjectDiscriminator;
use iikiti\CMS\Entity\DbObject;
use iikiti\Extension\Communications\Repository\EmailTransportRepository;

#[ORM\Entity(repositoryClass: EmailTransportRepository::class)]
#[ORM\Table(name: 'object_lookup')]
#[DbObjectDiscriminator('email_transport')]
class EmailTransport extends DbObject
{
	public const string PROVIDER_SES = 'ses';
	public const string PROVIDER_POSTMARK = 'postmark';
	public const string PROVIDER_RESEND = 'resend';
	public const string PROVIDER_SMTP = 'smtp';
	public const string PROVIDER_SYSTEM = 'system';

	#[ORM\Column(name: 'comm_transport_provider', type: Types::STRING, length: 32, nullable: true)]
	private ?string $provider = self::PROVIDER_SMTP;

	/** @var list<string>|null */
	#[ORM\Column(name: 'comm_transport_categories', type: Types::JSON, nullable: true)]
	private ?array $categories = null;

	#[ORM\Column(name: 'comm_transport_priority', type: Types::INTEGER, nullable: true)]
	private ?int $priority = 10;

	#[ORM\Column(name: 'comm_transport_enabled', type: Types::BOOLEAN, nullable: true)]
	private ?bool $enabled = true;

	/** @var array<string, mixed>|null */
	#[ORM\Column(name: 'comm_transport_config', type: Types::JSON, nullable: true)]
	private ?array $config = null;

	public function getProvider(): string
	{
		return $this->provider ?? self::PROVIDER_SMTP;
	}

	public function setProvider(string $provider): static
	{
		$this->provider = $provider;

		return $this;
	}

	/** @return list<string> */
	public function getCategories(): array
	{
		return $this->categories ?? [];
	}

	/** @param list<string> $categories */
	public function setCategories(array $categories): static
	{
		$this->categories = $categories;

		return $this;
	}

	public function getPriority(): int
	{
		return $this->priority ?? 10;
	}

	public function setPriority(int $priority): static
	{
		$this->priority = $priority;

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled ?? true;
	}

	public function setEnabled(bool $enabled): static
	{
		$this->enabled = $enabled;

		return $this;
	}

	/** @return array<string, mixed> */
	public function getConfig(): array
	{
		return $this->config ?? [];
	}

	/** @param array<string, mixed> $config */
	public function setConfig(array $config): static
	{
		$this->config = $config;

		return $this;
	}
}
