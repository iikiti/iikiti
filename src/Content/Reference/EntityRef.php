<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

/**
 * Canonical resolved descriptor for any core or plugin entity referenced
 * within the Cross-Entity Dependency & Impact Graph.
 */
final readonly class EntityRef
{
	public function __construct(
		public string $type,
		public string $id,
		public int $siteId,
		public string $label,
		public ?string $slug = null,
		public ?string $path = null,
		public string $status = 'active',
		public bool $isLive = true,
		public bool $exists = true,
		public ?string $adminUrl = null,
		public ?string $editorUrl = null,
		public ?string $siteName = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'type' => $this->type,
			'id' => $this->id,
			'siteId' => $this->siteId,
			'label' => $this->label,
			'slug' => $this->slug,
			'path' => $this->path,
			'status' => $this->status,
			'isLive' => $this->isLive,
			'exists' => $this->exists,
			'adminUrl' => $this->adminUrl,
			'editorUrl' => $this->editorUrl,
			'siteName' => $this->siteName,
		];
	}
}
