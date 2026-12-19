<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_license_signing_keys')]
#[ORM\UniqueConstraint(name: 'uniq_ecom_lic_sig_site_kid', columns: ['site_id', 'kid'])]
#[ORM\Index(name: 'idx_ecom_lic_sig_site_status', columns: ['site_id', 'status'])]
class LicenseSigningKey
{
	public const string STATUS_ACTIVE = 'active';
	public const string STATUS_VERIFY_ONLY = 'verify_only';
	public const string STATUS_RETIRED = 'retired';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 32)]
	private string $kid;

	#[ORM\Column(name: 'public_key_b64', type: Types::STRING, length: 128)]
	private string $publicKeyB64;

	#[ORM\Column(name: 'encryption_key_id', type: Types::STRING, length: 64)]
	private string $encryptionKeyId;

	#[ORM\Column(name: 'private_key_ciphertext', type: Types::TEXT)]
	private string $privateKeyCiphertext;

	#[ORM\Column(type: Types::STRING, length: 16)]
	private string $status;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'rotated_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $rotatedAt;

	public function __construct(
		int $siteId,
		string $kid,
		string $publicKeyB64,
		string $encryptionKeyId,
		string $privateKeyCiphertext,
		string $status = self::STATUS_ACTIVE,
	) {
		$this->siteId = $siteId;
		$this->kid = substr(trim($kid), 0, 32);
		$this->publicKeyB64 = $publicKeyB64;
		$this->encryptionKeyId = $encryptionKeyId;
		$this->privateKeyCiphertext = $privateKeyCiphertext;
		$this->status = $status;
		$this->createdAt = new \DateTimeImmutable();
		$this->rotatedAt = null;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getKid(): string
	{
		return $this->kid;
	}

	public function getPublicKeyB64(): string
	{
		return $this->publicKeyB64;
	}

	public function getEncryptionKeyId(): string
	{
		return $this->encryptionKeyId;
	}

	public function getPrivateKeyCiphertext(): string
	{
		return $this->privateKeyCiphertext;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): void
	{
		$this->status = $status;
		if (self::STATUS_ACTIVE !== $status && null === $this->rotatedAt) {
			$this->rotatedAt = new \DateTimeImmutable();
		}
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function getRotatedAt(): ?\DateTimeImmutable
	{
		return $this->rotatedAt;
	}

	/** @return array<string, mixed> */
	public function toPublicJwk(): array
	{
		return [
			'kid' => $this->kid,
			'alg' => 'EdDSA',
			'crv' => 'Ed25519',
			'x' => $this->publicKeyB64,
			'status' => $this->status,
		];
	}
}
