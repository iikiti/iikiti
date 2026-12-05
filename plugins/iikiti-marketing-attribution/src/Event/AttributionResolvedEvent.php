<?php

declare(strict_types=1);

namespace iikiti\Extension\MarketingAttribution\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class AttributionResolvedEvent extends Event
{
	public const NAME = 'iikiti.attribution.resolved';

	/**
	 * @param array<string,mixed> $attribution
	 */
	public function __construct(
		public readonly int $siteId,
		public readonly string $formSlug,
		public array $attribution,
	) {
	}
}
