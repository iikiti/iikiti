<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnClearEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\DbObject;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Keeps revisions with their target when it changes site. The DbObject field is
 * named `site` (column `site_id`). Relocation runs in postUpdate, i.e. after the
 * object_lookup trigger already updated object_identity.site_id.
 */
#[AsDoctrineListener(event: Events::preUpdate)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::onClear)]
final class RevisionSiteRelocationListener implements ResetInterface
{
	/** @var array<int,array{id:int, old:int|string, new:int|string}> keyed by spl_object_id */
	private array $pendingMoves = [];

	public function __construct(private readonly RevisionSiteRelocator $relocator)
	{
	}

	public function preUpdate(PreUpdateEventArgs $event): void
	{
		$object = $event->getObject();
		if (!$object instanceof DbObject || null === $object->getId() || !$event->hasChangedField('site')) {
			return;
		}

		$this->pendingMoves[spl_object_id($object)] = [
			'id' => (int) $object->getId(),
			'old' => $event->getOldValue('site'),
			'new' => $event->getNewValue('site'),
		];
	}

	public function postUpdate(PostUpdateEventArgs $event): void
	{
		$key = spl_object_id($event->getObject());
		$move = $this->pendingMoves[$key] ?? null;
		if (null === $move) {
			return;
		}
		unset($this->pendingMoves[$key]);

		$this->relocator->relocate($move['id'], $move['old'], $move['new']);
	}

	public function onClear(OnClearEventArgs $event): void
	{
		$this->reset();
	}

	#[\Override]
	public function reset(): void
	{
		$this->pendingMoves = [];
	}
}
