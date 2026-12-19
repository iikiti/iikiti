<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ecommerce_license_policies')]
#[ORM\Index(name: 'idx_ecom_lic_pol_site_prod', columns: ['site_id', 'product_id', 'enabled'])]
class LicensePolicy
{
	public const string MODE_DEVICE_FINGERPRINT = 'device_fingerprint';
	public const string MODE_DOMAIN = 'domain';
	public const string MODE_SEAT_SLOT = 'seat_slot';

	#[ORM\Id]
	#[ORM\GeneratedValue]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'product_id', type: Types::BIGINT)]
	private int $productId;

	#[ORM\Column(name: 'variant_id', type: Types::BIGINT, nullable: true)]
	private ?int $variantId;

	#[ORM\Column(name: 'key_prefix', type: Types::STRING, length: 12)]
	private string $keyPrefix;

	#[ORM\Column(name: 'max_seats', type: Types::INTEGER, nullable: true)]
	private ?int $maxSeats;

	#[ORM\Column(name: 'activation_mode', type: Types::STRING, length: 32)]
	private string $activationMode;

	#[ORM\Column(name: 'validity_days', type: Types::INTEGER, nullable: true)]
	private ?int $validityDays;

	#[ORM\Column(name: 'offline_lease_ttl_seconds', type: Types::INTEGER)]
	private int $offlineLeaseTtlSeconds;

	#[ORM\Column(name: 'allow_customer_deactivation', type: Types::BOOLEAN)]
	private bool $allowCustomerDeactivation;

	#[ORM\Column(name: 'include_key_in_email', type: Types::BOOLEAN)]
	private bool $includeKeyInEmail;

	#[ORM\Column(name: 'subscription_plan_id', type: Types::BIGINT, nullable: true)]
	private ?int $subscriptionPlanId;

	/** @var array<string, mixed> */
	#[ORM\Column(name: 'entitlements_json', type: Types::JSON)]
	private array $entitlementsJson;

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string, mixed> $entitlementsJson
	 */
	public function __construct(
		int $siteId,
		int $productId,
		?int $variantId = null,
		string $keyPrefix = 'LIC',
		?int $maxSeats = null,
		string $activationMode = self::MODE_DEVICE_FINGERPRINT,
		?int $validityDays = null,
		int $offlineLeaseTtlSeconds = 604800,
		bool $allowCustomerDeactivation = true,
		bool $includeKeyInEmail = false,
		?int $subscriptionPlanId = null,
		array $entitlementsJson = [],
		bool $enabled = true,
	) {
		$now = new \DateTimeImmutable();
		$this->siteId = $siteId;
		$this->productId = $productId;
		$this->variantId = $variantId;
		$this->keyPrefix = self::normalizePrefix($keyPrefix);
		$this->maxSeats = $maxSeats;
		$this->activationMode = self::validateMode($activationMode);
		$this->validityDays = $validityDays;
		$this->offlineLeaseTtlSeconds = max(0, $offlineLeaseTtlSeconds);
		$this->allowCustomerDeactivation = $allowCustomerDeactivation;
		$this->includeKeyInEmail = $includeKeyInEmail;
		$this->subscriptionPlanId = $subscriptionPlanId;
		$this->entitlementsJson = $entitlementsJson;
		$this->enabled = $enabled;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public static function normalizePrefix(string $prefix): string
	{
		$cleaned = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $prefix));
		$cleaned = substr($cleaned, 0, 12);

		return '' !== $cleaned ? $cleaned : 'LIC';
	}

	public static function validateMode(string $mode): string
	{
		return in_array($mode, [self::MODE_DEVICE_FINGERPRINT, self::MODE_DOMAIN, self::MODE_SEAT_SLOT], true) ?
			$mode :
			self::MODE_DEVICE_FINGERPRINT;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getProductId(): int
	{
		return $this->productId;
	}

	public function setProductId(int $productId): void
	{
		$this->productId = $productId;
		$this->touch();
	}

	public function getVariantId(): ?int
	{
		return $this->variantId;
	}

	public function setVariantId(?int $variantId): void
	{
		$this->variantId = $variantId;
		$this->touch();
	}

	public function getKeyPrefix(): string
	{
		return $this->keyPrefix;
	}

	public function setKeyPrefix(string $keyPrefix): void
	{
		$this->keyPrefix = self::normalizePrefix($keyPrefix);
		$this->touch();
	}

	public function getMaxSeats(): ?int
	{
		return $this->maxSeats;
	}

	public function setMaxSeats(?int $maxSeats): void
	{
		$this->maxSeats = null !== $maxSeats && $maxSeats >= 0 ? $maxSeats : null;
		$this->touch();
	}

	public function getActivationMode(): string
	{
		return $this->activationMode;
	}

	public function setActivationMode(string $activationMode): void
	{
		$this->activationMode = self::validateMode($activationMode);
		$this->touch();
	}

	public function getValidityDays(): ?int
	{
		return $this->validityDays;
	}

	public function setValidityDays(?int $validityDays): void
	{
		$this->validityDays = null !== $validityDays && $validityDays > 0 ? $validityDays : null;
		$this->touch();
	}

	public function getOfflineLeaseTtlSeconds(): int
	{
		return $this->offlineLeaseTtlSeconds;
	}

	public function setOfflineLeaseTtlSeconds(int $seconds): void
	{
		$this->offlineLeaseTtlSeconds = max(0, $seconds);
		$this->touch();
	}

	public function isAllowCustomerDeactivation(): bool
	{
		return $this->allowCustomerDeactivation;
	}

	public function setAllowCustomerDeactivation(bool $allow): void
	{
		$this->allowCustomerDeactivation = $allow;
		$this->touch();
	}

	public function isIncludeKeyInEmail(): bool
	{
		return $this->includeKeyInEmail;
	}

	public function setIncludeKeyInEmail(bool $include): void
	{
		$this->includeKeyInEmail = $include;
		$this->touch();
	}

	public function getSubscriptionPlanId(): ?int
	{
		return $this->subscriptionPlanId;
	}

	public function setSubscriptionPlanId(?int $subscriptionPlanId): void
	{
		$this->subscriptionPlanId = $subscriptionPlanId;
		$this->touch();
	}

	/** @return array<string, mixed> */
	public function getEntitlementsJson(): array
	{
		return $this->entitlementsJson;
	}

	/** @param array<string, mixed> $entitlementsJson */
	public function setEntitlementsJson(array $entitlementsJson): void
	{
		$this->entitlementsJson = $entitlementsJson;
		$this->touch();
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): void
	{
		$this->enabled = $enabled;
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

	/** @return array<string, mixed> */
	public function toPublicArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'productId' => $this->productId,
			'variantId' => $this->variantId,
			'keyPrefix' => $this->keyPrefix,
			'maxSeats' => $this->maxSeats,
			'activationMode' => $this->activationMode,
			'validityDays' => $this->validityDays,
			'offlineLeaseTtlSeconds' => $this->offlineLeaseTtlSeconds,
			'allowCustomerDeactivation' => $this->allowCustomerDeactivation,
			'includeKeyInEmail' => $this->includeKeyInEmail,
			'subscriptionPlanId' => $this->subscriptionPlanId,
			'entitlements' => $this->entitlementsJson,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
