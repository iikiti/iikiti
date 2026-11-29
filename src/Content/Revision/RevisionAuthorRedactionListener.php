<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\Object\User;

/** Redacts revision authorship in the same transaction that removes the user. */
#[AsDoctrineListener(event: Events::preRemove)]
final readonly class RevisionAuthorRedactionListener
{
	public function __construct(private RevisionAuthorRedactor $redactor)
	{
	}

	public function preRemove(PreRemoveEventArgs $event): void
	{
		$user = $event->getObject();
		if (!$user instanceof User || null === $user->getId()) {
			return;
		}

		$this->redactor->redact($user->getId());
	}
}
