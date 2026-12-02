<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Content\Revision\Target\RevisionTargetProviderInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;

/**
 * Resolved workflow subject for any publishable DbObject or `site_home`.
 */
final readonly class ContentWorkflowSubject
{
	public function __construct(
		public string $objectType,
		public int $objectId,
		public DbObject $object,
		public ContentPublishingTypeDefinition $typeDefinition,
		public ?RevisionTargetProviderInterface $revisionTarget = null,
	) {
	}

	public function getEffectiveSiteId(): int
	{
		if ('site_home' === $this->objectType) {
			return $this->objectId;
		}
		if ($this->object instanceof AbstractDigitalAsset) {
			return 0;
		}

		return (int) $this->object->getSiteId();
	}

	public function getRevisionTargetType(): ?string
	{
		return $this->revisionTarget?->type();
	}
}
