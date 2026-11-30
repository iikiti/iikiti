<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use iikiti\CMS\Content\Revision\RevisionSnapshot;
use iikiti\CMS\Entity\Content\ContentPreviewLink;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;

/**
 * Read-only preview state passed into {@see \iikiti\CMS\Web\BlockEditor\PageRendering}
 * without mutating Doctrine-managed entities in the identity map.
 */
final readonly class PreviewRenderContext
{
	/**
	 * @param array<string,list<array<string,mixed>>>|null $templateBlocksOverride
	 * @param array<string,mixed>|null                     $templateSettingsOverride
	 * @param array<string,list<array<string,mixed>>>|null $objectBlocksOverride
	 * @param array<string,mixed>|null                     $objectSettingsOverride
	 * @param array<string,mixed>|null                     $homeSettingsOverride
	 */
	public function __construct(
		public ContentPreviewLink $link,
		public string $objectType,
		public int $objectId,
		public ?DbObject $targetObject,
		public Site $site,
		public ?\DateTimeImmutable $previewAt = null,
		public ?array $templateBlocksOverride = null,
		public ?array $templateSettingsOverride = null,
		public ?array $objectBlocksOverride = null,
		public ?array $objectSettingsOverride = null,
		public ?array $homeSettingsOverride = null,
		public ?string $statusNotice = null,
	) {
	}

	public static function fromSnapshots(
		ContentPreviewLink $link,
		string $objectType,
		int $objectId,
		?DbObject $targetObject,
		Site $site,
		?\DateTimeImmutable $previewAt,
		?RevisionSnapshot $templateSnapshot = null,
		?RevisionSnapshot $objectSnapshot = null,
		?RevisionSnapshot $homeSnapshot = null,
		?string $statusNotice = null,
	): self {
		return new self(
			link: $link,
			objectType: $objectType,
			objectId: $objectId,
			targetObject: $targetObject,
			site: $site,
			previewAt: $previewAt,
			templateBlocksOverride: $templateSnapshot?->blocks,
			templateSettingsOverride: $templateSnapshot?->settings,
			objectBlocksOverride: $objectSnapshot?->blocks,
			objectSettingsOverride: $objectSnapshot?->settings,
			homeSettingsOverride: $homeSnapshot?->settings,
			statusNotice: $statusNotice,
		);
	}
}
