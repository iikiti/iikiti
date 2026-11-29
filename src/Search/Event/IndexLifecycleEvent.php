<?php

declare(strict_types=1);

namespace iikiti\CMS\Search\Event;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Search\Entity\SearchIndex;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched when a search index structure or entry is created, rebuilt,
 * dropped, updated, or removed.
 */
final class IndexLifecycleEvent extends Event
{
	public function __construct(
		private readonly SearchIndex $index,
		private readonly ?DbObject $object = null,
		private readonly ?string $objectType = null,
		private readonly int|string|null $objectId = null,
	) {
	}

	public function getIndex(): SearchIndex
	{
		return $this->index;
	}

	public function getObject(): ?DbObject
	{
		return $this->object;
	}

	public function getObjectType(): ?string
	{
		if (null !== $this->objectType && '' !== $this->objectType) {
			return $this->objectType;
		}

		$type = $this->object?->getType();

		return null !== $type && '' !== $type ? $type : null;
	}

	public function getObjectId(): int|string|null
	{
		return $this->objectId ?? $this->object?->getId();
	}
}
