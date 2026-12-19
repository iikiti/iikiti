<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Plugin\Events\Unit;

use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\StructuredData\EventsJsonLdBuilder;
use PHPUnit\Framework\TestCase;

final class EventsJsonLdBuilderTest extends TestCase
{
	public function testBuildsEventNodeWithPlaceVirtualLocationAndOffers(): void
	{
		$builder = new EventsJsonLdBuilder();

		$event = new Event();
		$event->setSiteId(1);
		$event->setSlug('tech-summit');
		$event->setTitle('Tech Summit </script><script>alert(1)</script>');
		$event->setStartAt(new \DateTimeImmutable('2026-12-22T14:00:00Z'));
		$event->setEndAt(new \DateTimeImmutable('2026-12-22T18:00:00Z'));
		$event->setAttendanceMode(Event::MODE_MIXED);
		$event->setVenueName('Grand Hall');
		$event->setVenueAddress(['streetAddress' => '100 Main St', 'addressLocality' => 'Boston', 'addressCountry' => 'US']);
		$event->setOnlineUrl('https://stream.example.com/summit');
		$event->setOrganizer(['name' => 'iikiti Org', 'url' => 'https://example.com']);

		$tier = new EventTicketTier(1, 10, 'ga', 'General Admission', EventTicketTier::KIND_PAID, 4900, 'USD');
		$tier->setCapacity(0);

		$node = $builder->buildEventNode($event, 'https://example.com/events/tech-summit', null, [$tier], [0 => ['remaining' => 0]]);
		$encoded = $builder->encode($node);

		self::assertSame('Event', $node['@type']);
		self::assertSame('https://schema.org/MixedEventAttendanceMode', $node['eventAttendanceMode']);
		self::assertCount(2, $node['location']);
		self::assertSame('Place', $node['location'][0]['@type']);
		self::assertSame('VirtualLocation', $node['location'][1]['@type']);
		self::assertSame('https://schema.org/SoldOut', $node['offers']['availability']);
		self::assertSame('49.00', $node['offers']['price']);
		self::assertStringNotContainsString('</script>', $encoded);
	}
}
