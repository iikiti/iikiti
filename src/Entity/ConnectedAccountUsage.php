<?php

declare(strict_types=1);

namespace iikiti\CMS\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\CMS\Repository\ConnectedAccountUsageRepository;

/**
 * Operational "Where Used" registry tracking every site head tag, plugin rule,
 * and form referencing a ConnectedAccount.
 */
#[ORM\Entity(repositoryClass: ConnectedAccountUsageRepository::class)]
#[ORM\Table(name: 'connected_account_usages')]
class ConnectedAccountUsage
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'account_id', type: Types::BIGINT)]
	private int $accountId;

	#[ORM\Column(name: 'site_link_id', type: Types::BIGINT, nullable: true)]
	private ?int $siteLinkId = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'consumer_plugin', type: Types::STRING, length: 80)]
	private string $consumerPlugin;

	#[ORM\Column(name: 'consumer_type', type: Types::STRING, length: 64)]
	private string $consumerType;

	#[ORM\Column(name: 'consumer_id', type: Types::STRING, length: 128)]
	private string $consumerId;

	#[ORM\Column(name: 'consumer_label', type: Types::STRING, length: 200)]
	private string $consumerLabel;

	#[ORM\Column(type: Types::STRING, length: 255)]
	private string $purpose;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(
		int $accountId,
		?int $siteLinkId,
		int $siteId,
		string $consumerPlugin,
		string $consumerType,
		string $consumerId,
		string $consumerLabel,
		string $purpose,
	) {
		$this->accountId = $accountId;
		$this->siteLinkId = $siteLinkId;
		$this->siteId = $siteId;
		$this->consumerPlugin = mb_substr(trim($consumerPlugin), 0, 80);
		$this->consumerType = mb_substr(trim($consumerType), 0, 64);
		$this->consumerId = mb_substr(trim($consumerId), 0, 128);
		$this->consumerLabel = mb_substr(trim($consumerLabel), 0, 200);
		$this->purpose = mb_substr(trim($purpose), 0, 255);
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getAccountId(): int
	{
		return $this->accountId;
	}

	public function getSiteLinkId(): ?int
	{
		return $this->siteLinkId;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getConsumerPlugin(): string
	{
		return $this->consumerPlugin;
	}

	public function getConsumerType(): string
	{
		return $this->consumerType;
	}

	public function getConsumerId(): string
	{
		return $this->consumerId;
	}

	public function getConsumerLabel(): string
	{
		return $this->consumerLabel;
	}

	public function getPurpose(): string
	{
		return $this->purpose;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'accountId' => $this->accountId,
			'siteLinkId' => $this->siteLinkId,
			'siteId' => $this->siteId,
			'consumerPlugin' => $this->consumerPlugin,
			'consumerType' => $this->consumerType,
			'consumerId' => $this->consumerId,
			'consumerLabel' => $this->consumerLabel,
			'purpose' => $this->purpose,
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
