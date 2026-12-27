<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'content_health_compliance_overrides')]
#[ORM\Index(name: 'idx_ch_overrides_lookup', columns: ['site_id', 'object_type', 'object_id', 'content_hash', 'expires_at'])]
class ContentHealthComplianceOverride
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private int|string|null $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int|string $siteId;

	#[ORM\Column(name: 'object_type', type: Types::STRING, length: 64)]
	private string $objectType;

	#[ORM\Column(name: 'object_id', type: Types::BIGINT)]
	private int|string $objectId;

	#[ORM\Column(name: 'content_locale', type: Types::STRING, length: 16)]
	private string $contentLocale = '';

	#[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64)]
	private string $contentHash;

	/** @var list<string> */
	#[ORM\Column(name: 'overridden_codes', type: Types::JSON)]
	private array $overriddenCodes = [];

	#[ORM\Column(type: Types::TEXT)]
	private string $reason;

	#[ORM\Column(name: 'granted_by_user_id', type: Types::BIGINT)]
	private int|string $grantedByUserId;

	#[ORM\Column(name: 'expires_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $expiresAt;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	/**
	 * @param list<string> $overriddenCodes
	 */
	public function __construct(
		int $siteId,
		string $objectType,
		int $objectId,
		string $contentLocale,
		string $contentHash,
		array $overriddenCodes,
		string $reason,
		int $grantedByUserId,
		\DateTimeImmutable $expiresAt,
	) {
		$this->siteId = $siteId;
		$this->objectType = strtolower(substr(trim($objectType), 0, 64));
		$this->objectId = $objectId;
		$this->contentLocale = ContentHealthStyleGuide::normalizeLocale($contentLocale);
		$this->contentHash = substr(trim($contentHash), 0, 64);
		$codes = [];
		foreach ($overriddenCodes as $code) {
			$clean = trim($code);
			if ('' !== $clean) {
				$codes[] = substr($clean, 0, 96);
			}
		}
		$this->overriddenCodes = array_values(array_unique($codes));
		$this->reason = mb_substr(trim($reason), 0, 1000, 'UTF-8');
		$this->grantedByUserId = $grantedByUserId;
		$this->expiresAt = $expiresAt;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return null === $this->id ? null : (int) $this->id;
	}

	public function getSiteId(): int
	{
		return (int) $this->siteId;
	}

	public function getObjectType(): string
	{
		return $this->objectType;
	}

	public function getObjectId(): int
	{
		return (int) $this->objectId;
	}

	public function getContentLocale(): string
	{
		return $this->contentLocale;
	}

	public function getContentHash(): string
	{
		return $this->contentHash;
	}

	/** @return list<string> */
	public function getOverriddenCodes(): array
	{
		return $this->overriddenCodes;
	}

	public function getReason(): string
	{
		return $this->reason;
	}

	public function getGrantedByUserId(): int
	{
		return (int) $this->grantedByUserId;
	}

	public function getExpiresAt(): \DateTimeImmutable
	{
		return $this->expiresAt;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->getId(),
			'siteId' => $this->getSiteId(),
			'objectType' => $this->objectType,
			'objectId' => $this->getObjectId(),
			'contentLocale' => $this->contentLocale,
			'contentHash' => $this->contentHash,
			'overriddenCodes' => $this->overriddenCodes,
			'reason' => $this->reason,
			'grantedByUserId' => $this->getGrantedByUserId(),
			'expiresAt' => $this->expiresAt->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
		];
	}
}
