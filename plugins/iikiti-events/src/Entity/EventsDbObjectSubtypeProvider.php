<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Entity;

use iikiti\CMS\Plugin\DbObjectSubtypeProviderInterface;

final readonly class EventsDbObjectSubtypeProvider implements DbObjectSubtypeProviderInterface
{
	#[\Override]
	public function getDbObjectSubtypes(): array
	{
		return [
			'event' => Event::class,
			'bookableresource' => BookableResource::class,
		];
	}
}
