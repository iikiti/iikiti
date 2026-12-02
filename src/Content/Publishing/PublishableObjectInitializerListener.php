<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\AbstractDigitalAsset;
use iikiti\CMS\Entity\DbObject;

/**
 * Initializes `is_published` and `publish_state` on newly persisted publishable
 * DbObjects so fail-closed visibility is guaranteed regardless of creation path.
 */
#[AsDoctrineListener(event: Events::prePersist)]
final readonly class PublishableObjectInitializerListener
{
	public function __construct(private ContentPublishingTypeRegistry $types)
	{
	}

	public function prePersist(PrePersistEventArgs $event): void
	{
		$entity = $event->getObject();
		if (!$entity instanceof DbObject) {
			return;
		}
		$type = $this->types->forObject($entity);
		if (null === $type) {
			return;
		}
		// Digital assets keep objects.is_published = NULL so PublishedObjectFilter stays governed by asset_visibility.
		if ($entity instanceof AbstractDigitalAsset) {
			if (null === $entity->getPublishState()) {
				$isPublic = AbstractDigitalAsset::VISIBILITY_PUBLIC === $entity->getVisibility();
				$entity->setPublishState($isPublic ? 'published' : 'draft');
			}

			return;
		}
		if (null === $entity->isPublished()) {
			$entity->setIsPublished($type->publishOnCreate);
		}
		if (null === $entity->getPublishState()) {
			$entity->setPublishState($type->publishOnCreate ? 'published' : 'draft');
		}
	}
}
