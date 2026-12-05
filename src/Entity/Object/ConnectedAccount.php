<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity\Object;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Repository\Object\ConnectedAccountRepository;

/**
 * Global external connected account (OAuth 2.0, API key, or manual ID) available
 * across sites and plugins. Encrypted credentials (access_token, refresh_token,
 * client_secret, api_key) are stored via SecretsApi on this DbObject.
 */
#[ORM\Entity(repositoryClass: ConnectedAccountRepository::class)]
class ConnectedAccount extends DbObject
{
	public const SITE_SPECIFIC = false;

	public const STATUS_CONNECTED = 'connected';
	public const STATUS_EXPIRED = 'expired';
	public const STATUS_ERROR = 'error';
	public const STATUS_MANUAL = 'manual';

	public const SECRET_ACCESS_TOKEN = 'connected_account.access_token';
	public const SECRET_REFRESH_TOKEN = 'connected_account.refresh_token';
	public const SECRET_API_KEY = 'connected_account.api_key';

	#[ORM\Column(name: 'connected_account_provider', type: Types::STRING, length: 64, nullable: true)]
	private ?string $provider = null;

	#[ORM\Column(name: 'connected_account_status', type: Types::STRING, length: 24, nullable: true)]
	private ?string $status = self::STATUS_CONNECTED;

	#[ORM\Column(name: 'connected_account_external_id', type: Types::STRING, length: 255, nullable: true)]
	private ?string $externalId = null;

	#[ORM\Column(name: 'connected_account_label', type: Types::STRING, length: 160, nullable: true)]
	private ?string $label = null;

	/** @var list<string>|null */
	#[ORM\Column(name: 'connected_account_scopes', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $scopes = null;

	/** @var array<string,mixed>|null */
	#[ORM\Column(name: 'connected_account_metadata', type: Types::JSON, nullable: true, options: ['jsonb' => true])]
	private ?array $metadata = null;

	#[ORM\Column(name: 'connected_account_token_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $tokenExpiresAt = null;

	public function __construct()
	{
		$this->setProperties(new ArrayCollection());
		$this->setSiteId(0);
		$this->setCreatedDate(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
	}

	public function getProvider(): string
	{
		return $this->provider ?? '';
	}

	public function setProvider(string $provider): self
	{
		$this->provider = trim($provider);

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status ?? self::STATUS_CONNECTED;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;

		return $this;
	}

	public function getExternalId(): ?string
	{
		return $this->externalId;
	}

	public function setExternalId(?string $externalId): self
	{
		$this->externalId = null !== $externalId ? trim($externalId) : null;

		return $this;
	}

	public function getLabel(): string
	{
		return $this->label ?? '';
	}

	public function setLabel(string $label): self
	{
		$this->label = mb_substr(trim($label), 0, 160);

		return $this;
	}

	/** @return list<string> */
	public function getScopes(): array
	{
		return $this->scopes ?? [];
	}

	/** @param list<string> $scopes */
	public function setScopes(array $scopes): self
	{
		$this->scopes = array_values(array_unique(array_filter($scopes, static fn (string $s): bool => '' !== trim($s))));

		return $this;
	}

	/** @return array<string,mixed> */
	public function getMetadata(): array
	{
		return $this->metadata ?? [];
	}

	/** @param array<string,mixed> $metadata */
	public function setMetadata(array $metadata): self
	{
		$this->metadata = $metadata;

		return $this;
	}

	public function getTokenExpiresAt(): ?\DateTimeImmutable
	{
		return $this->tokenExpiresAt;
	}

	public function setTokenExpiresAt(?\DateTimeImmutable $tokenExpiresAt): self
	{
		$this->tokenExpiresAt = $tokenExpiresAt;

		return $this;
	}

	public function isTokenExpired(int $leewaySeconds = 60): bool
	{
		if (null === $this->tokenExpiresAt) {
			return false;
		}

		return $this->tokenExpiresAt <= (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('+%d seconds', $leewaySeconds));
	}

	/** @return array<string,mixed> */
	public function toSummaryArray(): array
	{
		return [
			'id' => $this->getId(),
			'provider' => $this->getProvider(),
			'status' => $this->getStatus(),
			'externalId' => $this->getExternalId(),
			'label' => $this->getLabel(),
			'scopes' => $this->getScopes(),
			'metadata' => $this->getMetadata(),
			'tokenExpiresAt' => $this->tokenExpiresAt?->format(\DateTimeInterface::ATOM),
			'createdDate' => $this->getCreatedDate()?->format(\DateTimeInterface::ATOM),
		];
	}
}
