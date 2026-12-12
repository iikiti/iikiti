<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

/**
 * Normalized operational health alert surfaced in the Ops Health Console.
 */
final readonly class OpsHealthAlert
{
	public const string SEVERITY_CRITICAL = 'critical';
	public const string SEVERITY_WARNING = 'warning';
	public const string SEVERITY_INFO = 'info';

	/**
	 * @param array<string,mixed> $metadata
	 */
	public function __construct(
		public string $id,
		public string $category,
		public string $severity,
		public string $title,
		public string $summary,
		public string $resourceType,
		public int|string|null $resourceId = null,
		public int|string|null $siteId = null,
		public ?\DateTimeImmutable $expiresAt = null,
		public ?string $actionPath = null,
		public array $metadata = [],
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'id' => $this->id,
			'category' => $this->category,
			'severity' => $this->severity,
			'title' => $this->title,
			'summary' => $this->summary,
			'resourceType' => $this->resourceType,
			'resourceId' => $this->resourceId,
			'siteId' => $this->siteId,
			'expiresAt' => $this->expiresAt?->format(\DateTimeInterface::ATOM),
			'actionPath' => $this->actionPath,
			'metadata' => $this->metadata,
		];
	}
}
