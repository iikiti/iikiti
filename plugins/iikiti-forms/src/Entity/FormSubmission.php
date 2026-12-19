<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: FormSubmissionRepository::class)]
#[ORM\Table(name: 'form_submissions')]
class FormSubmission
{
	public const STATUS_NEW = 'new';
	public const STATUS_READ = 'read';
	public const STATUS_SPAM = 'spam';
	public const STATUS_ARCHIVED = 'archived';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'form_id', type: Types::BIGINT)]
	private int $formId;

	#[ORM\Column(name: 'form_slug', type: Types::STRING, length: 120)]
	private string $formSlug;

	#[ORM\Column(name: 'submission_uuid', type: Types::STRING, length: 40)]
	private string $submissionUuid;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $source = 'block';

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_NEW;

	/** @var array<string,mixed> */
	#[ORM\Column(type: Types::JSON, options: ['jsonb' => true])]
	private array $payload = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'meta_json', type: Types::JSON, options: ['jsonb' => true])]
	private array $metaJson = [];

	#[ORM\Column(name: 'search_text', type: Types::TEXT)]
	private string $searchText = '';

	#[ORM\Column(name: 'spam_score', type: Types::SMALLINT)]
	private int $spamScore = 0;

	/** @var list<array<string,mixed>> */
	#[ORM\Column(name: 'spam_signals', type: Types::JSON, options: ['jsonb' => true])]
	private array $spamSignals = [];

	#[ORM\Column(name: 'content_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $contentHash = null;

	#[ORM\Column(name: 'ip_hash', type: Types::STRING, length: 64, nullable: true)]
	private ?string $ipHash = null;

	#[ORM\Column(name: 'user_agent', type: Types::STRING, length: 512, nullable: true)]
	private ?string $userAgent = null;

	#[ORM\Column(name: 'referer_url', type: Types::STRING, length: 2048, nullable: true)]
	private ?string $refererUrl = null;

	#[ORM\Column(name: 'page_url', type: Types::STRING, length: 2048, nullable: true)]
	private ?string $pageUrl = null;

	#[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
	private ?string $locale = null;

	#[ORM\Column(name: 'submitter_user_id', type: Types::BIGINT, nullable: true)]
	private ?int $submitterUserId = null;

	#[ORM\Column(name: 'anonymized_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $anonymizedAt = null;

	#[ORM\Column(name: 'read_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $readAt = null;

	#[ORM\Column(name: 'read_by', type: Types::BIGINT, nullable: true)]
	private ?int $readBy = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	/**
	 * @param array<string,mixed> $payload
	 */
	public function __construct(int $siteId, int $formId, string $formSlug, array $payload, string $source = 'block', ?string $submissionUuid = null)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->formId = $formId;
		$this->formSlug = $formSlug;
		$this->submissionUuid = null !== $submissionUuid && '' !== trim($submissionUuid) ? trim($submissionUuid) : 'sub_'.Uuid::v7()->toRfc4122();
		$this->payload = $payload;
		$this->source = $source;
		$this->createdAt = $now;
		$this->updatedAt = $now;
	}

	public function getId(): ?int
	{
		return $this->id;
	}

	public function getSiteId(): int
	{
		return $this->siteId;
	}

	public function getFormId(): int
	{
		return $this->formId;
	}

	public function getFormSlug(): string
	{
		return $this->formSlug;
	}

	public function getSubmissionUuid(): string
	{
		return $this->submissionUuid;
	}

	public function getSource(): string
	{
		return $this->source;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = $status;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getPayload(): array
	{
		return $this->payload;
	}

	/** @param array<string,mixed> $payload */
	public function setPayload(array $payload): self
	{
		$this->payload = $payload;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getMetaJson(): array
	{
		return $this->metaJson;
	}

	/** @param array<string,mixed> $metaJson */
	public function setMetaJson(array $metaJson): self
	{
		$this->metaJson = $metaJson;
		$this->touch();

		return $this;
	}

	public function setSearchText(string $searchText): self
	{
		$this->searchText = $searchText;

		return $this;
	}

	public function getSpamScore(): int
	{
		return $this->spamScore;
	}

	public function setSpamScore(int $spamScore): self
	{
		$this->spamScore = $spamScore;

		return $this;
	}

	/** @return list<array<string,mixed>> */
	public function getSpamSignals(): array
	{
		return $this->spamSignals;
	}

	/** @param list<array<string,mixed>> $spamSignals */
	public function setSpamSignals(array $spamSignals): self
	{
		$this->spamSignals = $spamSignals;

		return $this;
	}

	public function setContentHash(?string $contentHash): self
	{
		$this->contentHash = $contentHash;

		return $this;
	}

	public function setIpHash(?string $ipHash): self
	{
		$this->ipHash = $ipHash;

		return $this;
	}

	public function setUserAgent(?string $userAgent): self
	{
		$this->userAgent = null !== $userAgent ? mb_substr($userAgent, 0, 512) : null;

		return $this;
	}

	public function getUserAgent(): ?string
	{
		return $this->userAgent;
	}

	public function setRefererUrl(?string $refererUrl): self
	{
		$this->refererUrl = null !== $refererUrl ? mb_substr($refererUrl, 0, 2048) : null;

		return $this;
	}

	public function getRefererUrl(): ?string
	{
		return $this->refererUrl;
	}

	public function setPageUrl(?string $pageUrl): self
	{
		$this->pageUrl = null !== $pageUrl ? mb_substr($pageUrl, 0, 2048) : null;

		return $this;
	}

	public function getPageUrl(): ?string
	{
		return $this->pageUrl;
	}

	public function setLocale(?string $locale): self
	{
		$this->locale = $locale;

		return $this;
	}

	public function getLocale(): ?string
	{
		return $this->locale;
	}

	public function setSubmitterUserId(?int $submitterUserId): self
	{
		$this->submitterUserId = $submitterUserId;

		return $this;
	}

	public function markRead(?int $userId = null): self
	{
		if (self::STATUS_NEW === $this->status) {
			$this->status = self::STATUS_READ;
		}
		$this->readAt ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->readBy ??= $userId;
		$this->touch();

		return $this;
	}

	public function isAnonymized(): bool
	{
		return null !== $this->anonymizedAt;
	}

	public function markAnonymized(): self
	{
		$this->anonymizedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->ipHash = null;
		$this->userAgent = null;
		$this->searchText = '';
		$this->touch();

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}

	public function touch(): void
	{
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'formId' => $this->formId,
			'formSlug' => $this->formSlug,
			'submissionUuid' => $this->submissionUuid,
			'source' => $this->source,
			'status' => $this->status,
			'payload' => $this->payload,
			'meta' => $this->metaJson,
			'spamScore' => $this->spamScore,
			'spamSignals' => $this->spamSignals,
			'pageUrl' => $this->pageUrl,
			'locale' => $this->locale,
			'submitterUserId' => $this->submitterUserId,
			'anonymizedAt' => $this->anonymizedAt?->format(\DateTimeInterface::ATOM),
			'readAt' => $this->readAt?->format(\DateTimeInterface::ATOM),
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
