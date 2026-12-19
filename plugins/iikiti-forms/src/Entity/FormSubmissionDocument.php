<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Forms\Repository\FormSubmissionDocumentRepository;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: FormSubmissionDocumentRepository::class)]
#[ORM\Table(name: 'form_submission_documents')]
#[ORM\UniqueConstraint(name: 'uniq_form_docs_submission_template', columns: ['submission_id', 'template_key'])]
#[ORM\Index(name: 'idx_form_docs_site_form', columns: ['site_id', 'form_id'])]
#[ORM\Index(name: 'idx_form_docs_download_exp', columns: ['download_expires_at'])]
class FormSubmissionDocument
{
	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'form_id', type: Types::BIGINT)]
	private int $formId;

	#[ORM\Column(name: 'submission_id', type: Types::BIGINT)]
	private int $submissionId;

	#[ORM\Column(name: 'document_uuid', type: Types::STRING, length: 48, unique: true)]
	private string $documentUuid;

	#[ORM\Column(name: 'template_key', type: Types::STRING, length: 64)]
	private string $templateKey;

	#[ORM\Column(name: 'storage_key', type: Types::STRING, length: 255)]
	private string $storageKey;

	#[ORM\Column(type: Types::STRING, length: 191)]
	private string $filename;

	#[ORM\Column(name: 'mime_type', type: Types::STRING, length: 64)]
	private string $mimeType = 'application/pdf';

	#[ORM\Column(name: 'size_bytes', type: Types::INTEGER)]
	private int $sizeBytes;

	#[ORM\Column(type: Types::STRING, length: 64, options: ['fixed' => true])]
	private string $sha256;

	#[ORM\Column(name: 'download_token_hash', type: Types::STRING, length: 64, nullable: true, options: ['fixed' => true])]
	private ?string $downloadTokenHash = null;

	#[ORM\Column(name: 'download_expires_at', type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
	private ?\DateTimeImmutable $downloadExpiresAt = null;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	public function __construct(
		int $siteId,
		int $formId,
		int $submissionId,
		string $templateKey,
		string $storageKey,
		string $filename,
		int $sizeBytes,
		string $sha256,
		string $mimeType = 'application/pdf',
		?string $documentUuid = null,
	) {
		$this->siteId = $siteId;
		$this->formId = $formId;
		$this->submissionId = $submissionId;
		$this->documentUuid = $documentUuid ?? ('doc_'.Uuid::v7()->toRfc4122());
		$this->templateKey = trim($templateKey);
		$this->storageKey = $storageKey;
		$this->filename = $filename;
		$this->sizeBytes = $sizeBytes;
		$this->sha256 = $sha256;
		$this->mimeType = $mimeType;
		$this->createdAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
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

	public function getSubmissionId(): int
	{
		return $this->submissionId;
	}

	public function getDocumentUuid(): string
	{
		return $this->documentUuid;
	}

	public function getTemplateKey(): string
	{
		return $this->templateKey;
	}

	public function getStorageKey(): string
	{
		return $this->storageKey;
	}

	public function getFilename(): string
	{
		return $this->filename;
	}

	public function getMimeType(): string
	{
		return $this->mimeType;
	}

	public function getSizeBytes(): int
	{
		return $this->sizeBytes;
	}

	public function getSha256(): string
	{
		return $this->sha256;
	}

	public function getDownloadTokenHash(): ?string
	{
		return $this->downloadTokenHash;
	}

	public function getDownloadExpiresAt(): ?\DateTimeImmutable
	{
		return $this->downloadExpiresAt;
	}

	public function setDownloadToken(?string $tokenHash, ?\DateTimeImmutable $expiresAt): self
	{
		$this->downloadTokenHash = $tokenHash;
		$this->downloadExpiresAt = $expiresAt;

		return $this;
	}

	public function updateRenderedFile(string $storageKey, string $filename, int $sizeBytes, string $sha256, string $mimeType = 'application/pdf'): self
	{
		$this->storageKey = $storageKey;
		$this->filename = $filename;
		$this->sizeBytes = $sizeBytes;
		$this->sha256 = $sha256;
		$this->mimeType = $mimeType;

		return $this;
	}

	public function getCreatedAt(): \DateTimeImmutable
	{
		return $this->createdAt;
	}
}
