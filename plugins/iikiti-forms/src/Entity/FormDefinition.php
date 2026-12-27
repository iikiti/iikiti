<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;

#[ORM\Entity(repositoryClass: FormDefinitionRepository::class)]
#[ORM\Table(name: 'form_definitions')]
class FormDefinition
{
	public const TYPE_STANDARD = 'standard';
	public const TYPE_POLL = 'poll';
	public const TYPE_SURVEY = 'survey';
	public const TYPE_QUIZ = 'quiz';

	public const SUBMISSION_MODE_STANDARD = 'standard';
	public const SUBMISSION_MODE_CONTENT_INTAKE = 'content_intake';

	public const STATUS_ACTIVE = 'active';
	public const STATUS_PAUSED = 'paused';
	public const STATUS_ARCHIVED = 'archived';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 200)]
	private string $title;

	#[ORM\Column(type: Types::TEXT, nullable: true)]
	private ?string $description = null;

	#[ORM\Column(name: 'form_type', type: Types::STRING, length: 24)]
	private string $formType = self::TYPE_STANDARD;

	#[ORM\Column(name: 'submission_mode', type: Types::STRING, length: 24)]
	private string $submissionMode = self::SUBMISSION_MODE_STANDARD;

	#[ORM\Column(type: Types::STRING, length: 24)]
	private string $status = self::STATUS_ACTIVE;

	#[ORM\Column(name: 'ajax_enabled', type: Types::BOOLEAN)]
	private bool $ajaxEnabled = true;

	/** @var list<array<string,mixed>> */
	#[ORM\Column(name: 'fields_schema', type: Types::JSON, options: ['jsonb' => true])]
	private array $fieldsSchema = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'type_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $typeConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'a11y_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $a11yConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'confirmation_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $confirmationConfig = ['mode' => 'message', 'message' => 'Thank you for your submission.'];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'spam_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $spamConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'upload_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $uploadConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'retention_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $retentionConfig = ['mode' => 'inherit'];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'save_resume_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $saveResumeConfig = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'pdf_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $pdfConfig = [];

	/** @var list<array<string,mixed>> */
	#[ORM\Column(name: 'object_mappings', type: Types::JSON, options: ['jsonb' => true])]
	private array $objectMappings = [];

	#[ORM\Column(name: 'capture_workflow_key', type: Types::STRING, length: 128, nullable: true)]
	private ?string $captureWorkflowKey = null;

	#[ORM\Column(type: Types::INTEGER)]
	private int $version = 1;

	#[ORM\Column(name: 'content_epoch', type: Types::INTEGER)]
	private int $contentEpoch = 0;

	#[ORM\Column(name: 'editing_mode', type: Types::STRING, length: 16)]
	private string $editingMode = 'inherit';

	#[ORM\Column(name: 'last_captured_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $lastCapturedHash = null;

	#[ORM\Column(name: 'last_saved_by', type: Types::BIGINT, nullable: true)]
	private ?int $lastSavedBy = null;

	#[ORM\Column(name: 'last_saved_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $lastSavedAt = null;

	#[ORM\Column(name: 'created_by', type: Types::BIGINT, nullable: true)]
	private ?int $createdBy = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $slug, string $title, ?int $createdBy = null)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->slug = strtolower(trim($slug));
		$this->title = mb_substr(trim($title), 0, 200);
		$this->createdBy = $createdBy;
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

	public function getSlug(): string
	{
		return $this->slug;
	}

	public function setSlug(string $slug): self
	{
		$this->slug = strtolower(trim($slug));
		$this->touch();

		return $this;
	}

	public function getTitle(): string
	{
		return $this->title;
	}

	public function setTitle(string $title): self
	{
		$this->title = mb_substr(trim($title), 0, 200);
		$this->touch();

		return $this;
	}

	public function getDescription(): ?string
	{
		return $this->description;
	}

	public function setDescription(?string $description): self
	{
		$this->description = $description;
		$this->touch();

		return $this;
	}

	public function getFormType(): string
	{
		return $this->formType;
	}

	public function setFormType(string $formType): self
	{
		$this->formType = in_array($formType, [self::TYPE_STANDARD, self::TYPE_POLL, self::TYPE_SURVEY, self::TYPE_QUIZ], true) ?
			$formType :
			self::TYPE_STANDARD;
		$this->touch();

		return $this;
	}

	public function isAjaxEnabled(): bool
	{
		return $this->ajaxEnabled;
	}

	public function setAjaxEnabled(bool $ajaxEnabled): self
	{
		$this->ajaxEnabled = $ajaxEnabled;
		$this->touch();

		return $this;
	}

	public function getStatus(): string
	{
		return $this->status;
	}

	public function setStatus(string $status): self
	{
		$this->status = in_array($status, [self::STATUS_ACTIVE, self::STATUS_PAUSED, self::STATUS_ARCHIVED], true) ?
			$status :
			self::STATUS_ACTIVE;
		$this->touch();

		return $this;
	}

	/** @return list<array<string,mixed>> */
	public function getFieldsSchema(): array
	{
		return $this->fieldsSchema;
	}

	/** @param list<array<string,mixed>> $fieldsSchema */
	public function setFieldsSchema(array $fieldsSchema): self
	{
		$this->fieldsSchema = $fieldsSchema;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getTypeConfig(): array
	{
		return $this->typeConfig;
	}

	/** @param array<string,mixed> $typeConfig */
	public function setTypeConfig(array $typeConfig): self
	{
		$this->typeConfig = $typeConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getA11yConfig(): array
	{
		return $this->a11yConfig;
	}

	/** @return array<string,mixed> */
	public function getSaveResumeConfig(): array
	{
		return $this->saveResumeConfig;
	}

	/** @param array<string,mixed> $saveResumeConfig */
	public function setSaveResumeConfig(array $saveResumeConfig): self
	{
		$this->saveResumeConfig = $saveResumeConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getPdfConfig(): array
	{
		return $this->pdfConfig;
	}

	/** @param array<string,mixed> $pdfConfig */
	public function setPdfConfig(array $pdfConfig): self
	{
		$this->pdfConfig = $pdfConfig;
		$this->touch();

		return $this;
	}

	/** @param array<string,mixed> $a11yConfig */
	public function setA11yConfig(array $a11yConfig): self
	{
		$this->a11yConfig = $a11yConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getConfirmationConfig(): array
	{
		return $this->confirmationConfig;
	}

	/** @param array<string,mixed> $confirmationConfig */
	public function setConfirmationConfig(array $confirmationConfig): self
	{
		$this->confirmationConfig = $confirmationConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getSpamConfig(): array
	{
		return $this->spamConfig;
	}

	/** @param array<string,mixed> $spamConfig */
	public function setSpamConfig(array $spamConfig): self
	{
		$this->spamConfig = $spamConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getUploadConfig(): array
	{
		return $this->uploadConfig;
	}

	/** @param array<string,mixed> $uploadConfig */
	public function setUploadConfig(array $uploadConfig): self
	{
		$this->uploadConfig = $uploadConfig;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getRetentionConfig(): array
	{
		return $this->retentionConfig;
	}

	/** @param array<string,mixed> $retentionConfig */
	public function setRetentionConfig(array $retentionConfig): self
	{
		$this->retentionConfig = $retentionConfig;
		$this->touch();

		return $this;
	}

	/** @return list<array<string,mixed>> */
	public function getObjectMappings(): array
	{
		return $this->objectMappings;
	}

	/** @param list<array<string,mixed>> $objectMappings */
	public function setObjectMappings(array $objectMappings): self
	{
		$this->objectMappings = $objectMappings;
		$this->touch();

		return $this;
	}

	public function getCaptureWorkflowKey(): ?string
	{
		return $this->captureWorkflowKey;
	}

	public function getSubmissionMode(): string
	{
		return $this->submissionMode;
	}

	public function setSubmissionMode(string $submissionMode): self
	{
		$normalized = strtolower(trim($submissionMode));
		if (!in_array($normalized, [self::SUBMISSION_MODE_STANDARD, self::SUBMISSION_MODE_CONTENT_INTAKE], true)) {
			throw new \InvalidArgumentException(sprintf('Invalid submission mode "%s".', $submissionMode));
		}
		$this->submissionMode = $normalized;
		$this->touch();

		return $this;
	}

	public function isContentIntake(): bool
	{
		return self::SUBMISSION_MODE_CONTENT_INTAKE === $this->submissionMode;
	}

	public function setCaptureWorkflowKey(?string $captureWorkflowKey): self
	{
		$this->captureWorkflowKey = null !== $captureWorkflowKey && '' !== trim($captureWorkflowKey) ? trim($captureWorkflowKey) : null;
		$this->touch();

		return $this;
	}

	public function getVersion(): int
	{
		return $this->version;
	}

	public function incrementVersion(): self
	{
		++$this->version;
		$this->touch();

		return $this;
	}

	public function getContentEpoch(): int
	{
		return $this->contentEpoch;
	}

	public function incrementContentEpoch(): self
	{
		++$this->contentEpoch;
		$this->touch();

		return $this;
	}

	public function getEditingMode(): string
	{
		return $this->editingMode;
	}

	public function setEditingMode(string $editingMode): self
	{
		$this->editingMode = in_array($editingMode, ['inherit', 'collaborative', 'exclusive'], true) ? $editingMode : 'inherit';
		$this->touch();

		return $this;
	}

	public function getLastCapturedHash(): ?string
	{
		return $this->lastCapturedHash;
	}

	public function setLastCapturedHash(?string $lastCapturedHash): self
	{
		$this->lastCapturedHash = $lastCapturedHash;

		return $this;
	}

	public function getLastSavedBy(): ?int
	{
		return $this->lastSavedBy;
	}

	public function setLastSavedBy(?int $lastSavedBy): self
	{
		$this->lastSavedBy = $lastSavedBy;

		return $this;
	}

	public function getLastSavedAt(): ?\DateTimeImmutable
	{
		return $this->lastSavedAt;
	}

	public function setLastSavedAt(?\DateTimeImmutable $lastSavedAt): self
	{
		$this->lastSavedAt = $lastSavedAt;

		return $this;
	}

	public function computeEtag(): string
	{
		return sprintf('W/"form-%d-v%d-e%d"', $this->id ?? 0, $this->version, $this->contentEpoch);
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
			'slug' => $this->slug,
			'title' => $this->title,
			'description' => $this->description,
			'formType' => $this->formType,
			'submissionMode' => $this->submissionMode,
			'status' => $this->status,
			'ajaxEnabled' => $this->ajaxEnabled,
			'fieldsSchema' => $this->fieldsSchema,
			'typeConfig' => $this->typeConfig,
			'a11yConfig' => $this->a11yConfig,
			'confirmationConfig' => $this->confirmationConfig,
			'spamConfig' => $this->spamConfig,
			'uploadConfig' => $this->uploadConfig,
			'retentionConfig' => $this->retentionConfig,
			'saveResumeConfig' => $this->saveResumeConfig,
			'pdfConfig' => $this->pdfConfig,
			'objectMappings' => $this->objectMappings,
			'captureWorkflowKey' => $this->captureWorkflowKey,
			'version' => $this->version,
			'contentEpoch' => $this->contentEpoch,
			'etag' => $this->computeEtag(),
			'editingMode' => $this->editingMode,
			'lastSavedBy' => $this->lastSavedBy,
			'lastSavedAt' => $this->lastSavedAt?->format(\DateTimeInterface::ATOM),
			'createdBy' => $this->createdBy,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
