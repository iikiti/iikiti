<?php

declare(strict_types=1);

namespace iikiti\CMS\Doctrine;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\DbObject;
use Symfony\Component\Uid\Uuid;

/**
 * Generates a time-ordered UUIDv7 for new DbObject rows when none has been
 * explicitly assigned (e.g. by a cross-environment import in PRESERVE mode).
 */
#[AsDoctrineListener(event: Events::prePersist)]
final class DbObjectUuidListener
{
	public function prePersist(PrePersistEventArgs $args): void
	{
		$entity = $args->getObject();
		if (!$entity instanceof DbObject || null !== $entity->getUuid()) {
			return;
		}

		$entity->assignUuid(Uuid::v7()->toRfc4122());
	}
}
