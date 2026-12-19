<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_license_activations')]
#[ORM\Index(name: 'idx_ecom_lic_act_site_lic', columns: ['site_id', 'license_id', 'deactivated_at'])]
class LicenseActivation
{
	public const string ACTOR_CLIENT = 'client';
	public const string ACTOR_CUSTOMER = 'customer';
	public const string ACTOR_ADMIN = 'admin';
	public const string ACTOR_SYSTEM = 'system';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'license_id', type: Types::BIGINT)]
	private int $licenseId;

	#[ORM\Column(name: 'machine_fingerprint_hash', type: Types::STRING, length: 64)]
	private string $machineFingerprintHash;

	#[ORM\Column(name: 'device_label', type: Types::STRING, length: 120)]
	private string $deviceLabel;

	#[ORM\Column(name: 'ip_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $ipHash;

	#[ORM\Column(name: 'user_agent', type: Types::STRING, length: 255, nullable: true)]
	private ?string $userAgent;

	#[ORM\Column(name: 'activated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $activatedAt;

	#[ORM\Column(name: 'last_heartbeat_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $lastHeartbeatAt;

	#[ORM\Column(name: 'deactivated_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $deactivatedAt;

	#[ORM\Column(name: 'deactivated_by', type: Types::STRING, length: 24, nullable: true)]
	private ?string $deactivatedBy;

	public function __construct(
		int $siteId,
		int $licenseId,
		string $machineFingerprintHash,
		string $deviceLabel = '',
		?string $ipHash = null,
		?string $userAgent = null,
	) {
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->licenseId = $licenseId;
		$this->machineFingerprintHash = $machineFingerprintHash;
		$this->deviceLabel = self::sanitizeLabel($deviceLabel);
		$this->ipHash = $ipHash;
		$this->userAgent = null !== $userAgent ? substr(trim($userAgent), 0, 255) : null;
		$this->activatedAt = $now;
		$this->lastHeartbeatAt = $now;
		$this->deactivatedAt = null;
		$this->deactivatedBy = null;
	}

	public static function sanitizeLabel(string $label): string
	{
		$cleaned = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', trim($label));

		return substr($cleaned, 0, 120);
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getLicenseId(): int
	{
		return $this->licenseId;
	}

	public function getMachineFingerprintHash(): string
	{
		return $this->machineFingerprintHash;
	}

	public function getDeviceLabel(): string
	{
		return $this->deviceLabel;
	}

	public function setDeviceLabel(string $deviceLabel): void
	{
		$this->deviceLabel = self::sanitizeLabel($deviceLabel);
	}

	public function getIpHash(): ?string
	{
		return $this->ipHash;
	}

	public function getUserAgent(): ?string
	{
		return $this->userAgent;
	}

	public function getActivatedAt(): \DateTimeImmutable
	{
		return $this->activatedAt;
	}

	public function getLastHeartbeatAt(): \DateTimeImmutable
	{
		return $this->lastHeartbeatAt;
	}

	public function recordHeartbeat(\DateTimeImmutable $now): void
	{
		$this->lastHeartbeatAt = $now;
	}

	public function getDeactivatedAt(): ?\DateTimeImmutable
	{
		return $this->deactivatedAt;
	}

	public function getDeactivatedBy(): ?string
	{
		return $this->deactivatedBy;
	}

	public function isActive(): bool
	{
		return null === $this->deactivatedAt;
	}

	public function deactivate(string $actorType): void
	{
		if (null !== $this->deactivatedAt) {
			return;
		}
		$this->deactivatedAt = new \DateTimeImmutable();
		$this->deactivatedBy = in_array($actorType, [self::ACTOR_CLIENT, self::ACTOR_CUSTOMER, self::ACTOR_ADMIN, self::ACTOR_SYSTEM], true) ?
			$actorType :
			self::ACTOR_SYSTEM;
	}

	/** @return array<string, mixed> */
	public function toPublicArray(): array
	{
		return [
			'id' => $this->id,
			'licenseId' => $this->licenseId,
			'deviceLabel' => $this->deviceLabel,
			'activatedAt' => $this->activatedAt->format(\DateTimeInterface::ATOM),
			'lastHeartbeatAt' => $this->lastHeartbeatAt->format(\DateTimeInterface::ATOM),
			'deactivatedAt' => $this->deactivatedAt?->format(\DateTimeInterface::ATOM),
			'deactivatedBy' => $this->deactivatedBy,
			'active' => $this->isActive(),
		];
	}
}
