<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use iikiti\Extension\Directory\Repository\DirectorySubmissionProfileRepository;

#[ORM\Entity(repositoryClass: DirectorySubmissionProfileRepository::class)]
#[ORM\Table(name: 'directory_submission_profiles')]
#[ORM\UniqueConstraint(name: 'uniq_directory_profiles_site_slug', columns: ['site_id', 'slug'])]
class DirectorySubmissionProfile
{
	public const EDIT_POLICY_REMODERATE = 'remoderate';
	public const EDIT_POLICY_LIVE_UPDATE = 'live_update';
	public const EDIT_POLICY_DRAFT_ONLY = 'draft_only';

	public const INITIAL_TRANSITION_DRAFT = 'draft';
	public const INITIAL_TRANSITION_SUBMIT_FOR_REVIEW = 'submit_for_review';

	#[ORM\Id]
	#[ORM\GeneratedValue(strategy: 'IDENTITY')]
	#[ORM\Column(type: Types::BIGINT)]
	private ?int $id = null;

	#[ORM\Column(name: 'site_id', type: Types::BIGINT)]
	private int $siteId;

	#[ORM\Column(name: 'directory_id', type: Types::BIGINT, nullable: true)]
	private ?int $directoryId = null;

	#[ORM\Column(type: Types::STRING, length: 120)]
	private string $slug;

	#[ORM\Column(type: Types::STRING, length: 200)]
	private string $title;

	#[ORM\Column(name: 'form_id', type: Types::BIGINT)]
	private int $formId;

	#[ORM\Column(name: 'content_type_slug', type: Types::STRING, length: 64)]
	private string $contentTypeSlug;

	#[ORM\Column(name: 'title_field_path', type: Types::STRING, length: 160)]
	private string $titleFieldPath = 'title';

	/** @var array<string,string> */
	#[ORM\Column(name: 'field_map', type: Types::JSON, options: ['jsonb' => true])]
	private array $fieldMap = [];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'taxonomy_map', type: Types::JSON, options: ['jsonb' => true])]
	private array $taxonomyMap = [];

	/** @var array<string,string> */
	#[ORM\Column(name: 'media_map', type: Types::JSON, options: ['jsonb' => true])]
	private array $mediaMap = [];

	/** @var array<string,string> */
	#[ORM\Column(name: 'geo_map', type: Types::JSON, options: ['jsonb' => true])]
	private array $geoMap = [];

	#[ORM\Column(name: 'initial_workflow_transition', type: Types::STRING, length: 32)]
	private string $initialWorkflowTransition = self::INITIAL_TRANSITION_SUBMIT_FOR_REVIEW;

	#[ORM\Column(name: 'edit_policy', type: Types::STRING, length: 24)]
	private string $editPolicy = self::EDIT_POLICY_REMODERATE;

	#[ORM\Column(name: 'owner_edit_enabled', type: Types::BOOLEAN)]
	private bool $ownerEditEnabled = true;

	#[ORM\Column(name: 'owner_edit_ttl_seconds', type: Types::INTEGER)]
	private int $ownerEditTtlSeconds = 2_592_000;

	#[ORM\Column(name: 'owner_edit_max_uses', type: Types::INTEGER, nullable: true)]
	private ?int $ownerEditMaxUses = null;

	#[ORM\Column(name: 'submitter_email_field_path', type: Types::STRING, length: 160, nullable: true)]
	private ?string $submitterEmailFieldPath = null;

	#[ORM\Column(name: 'anonymous_uploads_enabled', type: Types::BOOLEAN)]
	private bool $anonymousUploadsEnabled = false;

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'upload_constraints', type: Types::JSON, options: ['jsonb' => true])]
	private array $uploadConstraints = [
		'maxFiles' => 5,
		'maxBytesPerFile' => 5_242_880,
		'allowedMimeTypes' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
	];

	/** @var array<string,mixed> */
	#[ORM\Column(name: 'confirmation_config', type: Types::JSON, options: ['jsonb' => true])]
	private array $confirmationConfig = [];

	#[ORM\Column(type: Types::BOOLEAN)]
	private bool $enabled = true;

	#[ORM\Column(name: 'created_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $createdAt;

	#[ORM\Column(name: 'updated_at', type: Types::DATETIMETZ_IMMUTABLE)]
	private \DateTimeImmutable $updatedAt;

	public function __construct(int $siteId, string $slug, string $title, int $formId, string $contentTypeSlug)
	{
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$this->siteId = $siteId;
		$this->slug = strtolower(trim($slug));
		$this->title = mb_substr(trim($title), 0, 200);
		$this->formId = $formId;
		$this->contentTypeSlug = strtolower(trim($contentTypeSlug));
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

	public function getDirectoryId(): ?int
	{
		return $this->directoryId;
	}

	public function setDirectoryId(?int $directoryId): self
	{
		$this->directoryId = $directoryId;
		$this->touch();

		return $this;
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

	public function getFormId(): int
	{
		return $this->formId;
	}

	public function setFormId(int $formId): self
	{
		$this->formId = $formId;
		$this->touch();

		return $this;
	}

	public function getContentTypeSlug(): string
	{
		return $this->contentTypeSlug;
	}

	public function setContentTypeSlug(string $contentTypeSlug): self
	{
		$this->contentTypeSlug = strtolower(trim($contentTypeSlug));
		$this->touch();

		return $this;
	}

	public function getTitleFieldPath(): string
	{
		return $this->titleFieldPath;
	}

	public function setTitleFieldPath(string $titleFieldPath): self
	{
		$this->titleFieldPath = trim($titleFieldPath);
		$this->touch();

		return $this;
	}

	/** @return array<string,string> */
	public function getFieldMap(): array
	{
		return $this->fieldMap;
	}

	/** @param array<string,string> $fieldMap */
	public function setFieldMap(array $fieldMap): self
	{
		$this->fieldMap = $fieldMap;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getTaxonomyMap(): array
	{
		return $this->taxonomyMap;
	}

	/** @param array<string,mixed> $taxonomyMap */
	public function setTaxonomyMap(array $taxonomyMap): self
	{
		$this->taxonomyMap = $taxonomyMap;
		$this->touch();

		return $this;
	}

	/** @return array<string,string> */
	public function getMediaMap(): array
	{
		return $this->mediaMap;
	}

	/** @param array<string,string> $mediaMap */
	public function setMediaMap(array $mediaMap): self
	{
		$this->mediaMap = $mediaMap;
		$this->touch();

		return $this;
	}

	/** @return array<string,string> */
	public function getGeoMap(): array
	{
		return $this->geoMap;
	}

	/** @param array<string,string> $geoMap */
	public function setGeoMap(array $geoMap): self
	{
		$this->geoMap = $geoMap;
		$this->touch();

		return $this;
	}

	public function getInitialWorkflowTransition(): string
	{
		return $this->initialWorkflowTransition;
	}

	public function setInitialWorkflowTransition(string $transition): self
	{
		$this->initialWorkflowTransition = in_array($transition, [self::INITIAL_TRANSITION_DRAFT, self::INITIAL_TRANSITION_SUBMIT_FOR_REVIEW], true) ?
			$transition :
			self::INITIAL_TRANSITION_SUBMIT_FOR_REVIEW;
		$this->touch();

		return $this;
	}

	public function getEditPolicy(): string
	{
		return $this->editPolicy;
	}

	public function setEditPolicy(string $policy): self
	{
		$this->editPolicy = in_array($policy, [self::EDIT_POLICY_REMODERATE, self::EDIT_POLICY_LIVE_UPDATE, self::EDIT_POLICY_DRAFT_ONLY], true) ?
			$policy :
			self::EDIT_POLICY_REMODERATE;
		$this->touch();

		return $this;
	}

	public function isOwnerEditEnabled(): bool
	{
		return $this->ownerEditEnabled;
	}

	public function setOwnerEditEnabled(bool $enabled): self
	{
		$this->ownerEditEnabled = $enabled;
		$this->touch();

		return $this;
	}

	public function getOwnerEditTtlSeconds(): int
	{
		return $this->ownerEditTtlSeconds;
	}

	public function setOwnerEditTtlSeconds(int $ttl): self
	{
		$this->ownerEditTtlSeconds = max(300, min(7_776_000, $ttl));
		$this->touch();

		return $this;
	}

	public function getOwnerEditMaxUses(): ?int
	{
		return $this->ownerEditMaxUses;
	}

	public function setOwnerEditMaxUses(?int $maxUses): self
	{
		$this->ownerEditMaxUses = null !== $maxUses && $maxUses > 0 ? $maxUses : null;
		$this->touch();

		return $this;
	}

	public function getSubmitterEmailFieldPath(): ?string
	{
		return $this->submitterEmailFieldPath;
	}

	public function setSubmitterEmailFieldPath(?string $path): self
	{
		$trimmed = null !== $path ? trim($path) : '';
		$this->submitterEmailFieldPath = '' !== $trimmed ? $trimmed : null;
		$this->touch();

		return $this;
	}

	public function isAnonymousUploadsEnabled(): bool
	{
		return $this->anonymousUploadsEnabled;
	}

	public function setAnonymousUploadsEnabled(bool $enabled): self
	{
		$this->anonymousUploadsEnabled = $enabled;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getUploadConstraints(): array
	{
		return $this->uploadConstraints;
	}

	/** @param array<string,mixed> $constraints */
	public function setUploadConstraints(array $constraints): self
	{
		$this->uploadConstraints = $constraints;
		$this->touch();

		return $this;
	}

	/** @return array<string,mixed> */
	public function getConfirmationConfig(): array
	{
		return $this->confirmationConfig;
	}

	/** @param array<string,mixed> $config */
	public function setConfirmationConfig(array $config): self
	{
		$this->confirmationConfig = $config;
		$this->touch();

		return $this;
	}

	public function isEnabled(): bool
	{
		return $this->enabled;
	}

	public function setEnabled(bool $enabled): self
	{
		$this->enabled = $enabled;
		$this->touch();

		return $this;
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
		$this->updatedAt = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'siteId' => $this->siteId,
			'directoryId' => $this->directoryId,
			'slug' => $this->slug,
			'title' => $this->title,
			'formId' => $this->formId,
			'contentTypeSlug' => $this->contentTypeSlug,
			'titleFieldPath' => $this->titleFieldPath,
			'fieldMap' => $this->fieldMap,
			'taxonomyMap' => $this->taxonomyMap,
			'mediaMap' => $this->mediaMap,
			'geoMap' => $this->geoMap,
			'initialWorkflowTransition' => $this->initialWorkflowTransition,
			'editPolicy' => $this->editPolicy,
			'ownerEditEnabled' => $this->ownerEditEnabled,
			'ownerEditTtlSeconds' => $this->ownerEditTtlSeconds,
			'ownerEditMaxUses' => $this->ownerEditMaxUses,
			'submitterEmailFieldPath' => $this->submitterEmailFieldPath,
			'anonymousUploadsEnabled' => $this->anonymousUploadsEnabled,
			'uploadConstraints' => $this->uploadConstraints,
			'confirmationConfig' => $this->confirmationConfig,
			'enabled' => $this->enabled,
			'createdAt' => $this->createdAt->format(\DateTimeInterface::ATOM),
			'updatedAt' => $this->updatedAt->format(\DateTimeInterface::ATOM),
		];
	}
}
