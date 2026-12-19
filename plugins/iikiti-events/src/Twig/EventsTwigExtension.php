<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Twig;

use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\StructuredData\EventsJsonLdBuilder;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class EventsTwigExtension extends AbstractExtension
{
	public function __construct(
		private readonly EventsJsonLdBuilder $jsonLdBuilder,
	) {
	}

	public function getFunctions(): array
	{
		return [
			new TwigFunction('iikiti_event_jsonld', [$this, 'renderJsonLd'], ['is_safe' => ['html']]),
		];
	}

	/**
	 * @param list<EventTicketTier>                  $tiers
	 * @param array<int, array{remaining: int|null}> $availabilityByTierId
	 */
	public function renderJsonLd(
		Event $event,
		string $canonicalUrl,
		?EventOccurrence $occurrence = null,
		array $tiers = [],
		array $availabilityByTierId = [],
	): string {
		$node = $this->jsonLdBuilder->buildEventNode($event, $canonicalUrl, $occurrence, $tiers, $availabilityByTierId);

		return '<script type="application/ld+json">'.$this->jsonLdBuilder->encode($node).'</script>';
	}
}
