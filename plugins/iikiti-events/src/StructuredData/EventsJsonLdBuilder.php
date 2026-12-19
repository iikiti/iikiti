<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\StructuredData;

use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventTicketTier;

final class EventsJsonLdBuilder
{
	/** @var array<string, string> */
	private const array STATUS_MAP = [
		Event::STATUS_SCHEDULED => 'https://schema.org/EventScheduled',
		Event::STATUS_CANCELLED => 'https://schema.org/EventCancelled',
		Event::STATUS_POSTPONED => 'https://schema.org/EventPostponed',
		Event::STATUS_RESCHEDULED => 'https://schema.org/EventRescheduled',
		Event::STATUS_MOVED_ONLINE => 'https://schema.org/EventMovedOnline',
	];

	/** @var array<string, string> */
	private const array MODE_MAP = [
		Event::MODE_OFFLINE => 'https://schema.org/OfflineEventAttendanceMode',
		Event::MODE_ONLINE => 'https://schema.org/OnlineEventAttendanceMode',
		Event::MODE_MIXED => 'https://schema.org/MixedEventAttendanceMode',
	];

	/**
	 * @param list<EventTicketTier>                  $tiers
	 * @param array<int, array{remaining: int|null}> $availabilityByTierId
	 *
	 * @return array<string, mixed>
	 */
	public function buildEventNode(
		Event $event,
		string $canonicalUrl,
		?EventOccurrence $occurrence = null,
		array $tiers = [],
		array $availabilityByTierId = [],
	): array {
		$startAt = $occurrence?->getStartAt() ?? $event->getStartAt();
		$endAt = $occurrence?->getEndAt() ?? $event->getEndAt();

		$node = [
			'@context' => 'https://schema.org',
			'@type' => 'Event',
			'@id' => $canonicalUrl.'#event',
			'name' => $event->getTitle(),
			'url' => $canonicalUrl,
			'eventStatus' => self::STATUS_MAP[$occurrence?->getStatus() ?? $event->getStatus()] ?? 'https://schema.org/EventScheduled',
			'eventAttendanceMode' => self::MODE_MAP[$event->getAttendanceMode()] ?? 'https://schema.org/OfflineEventAttendanceMode',
		];

		if (null !== $startAt) {
			$node['startDate'] = $startAt->format(\DateTimeInterface::ATOM);
		}
		if (null !== $endAt) {
			$node['endDate'] = $endAt->format(\DateTimeInterface::ATOM);
		}
		$description = $event->getDescription();
		if ('' !== $description) {
			$node['description'] = $description;
		}

		$locations = $this->buildLocations($event, $occurrence);
		if (1 === count($locations)) {
			$node['location'] = $locations[0];
		} elseif ([] !== $locations) {
			$node['location'] = $locations;
		}

		$organizer = $event->getOrganizer();
		if (isset($organizer['name']) && is_string($organizer['name']) && '' !== trim($organizer['name'])) {
			$orgNode = ['@type' => 'Organization', 'name' => trim($organizer['name'])];
			if (isset($organizer['url']) && is_string($organizer['url']) && '' !== trim($organizer['url'])) {
				$safeOrgUrl = UriHelper::sanitizeWebUrl(trim($organizer['url']), ['https', 'http'], false);
				if (null !== $safeOrgUrl) {
					$orgNode['url'] = $safeOrgUrl;
				}
			}
			$node['organizer'] = $orgNode;
		}

		$offers = [];
		foreach ($tiers as $tier) {
			if (!$tier->isEnabled()) {
				continue;
			}
			$tierId = $tier->getId() ?? 0;
			$remaining = $availabilityByTierId[$tierId]['remaining'] ?? $tier->getCapacity();
			$availability = 0 === $remaining ? 'https://schema.org/SoldOut' : 'https://schema.org/InStock';

			$offer = [
				'@type' => 'Offer',
				'name' => $tier->getName(),
				'url' => $canonicalUrl,
				'price' => number_format($tier->getPriceMinor() / 100, 2, '.', ''),
				'priceCurrency' => $tier->getCurrencyCode(),
				'availability' => $availability,
			];
			if (null !== $tier->getSaleStartAt()) {
				$offer['validFrom'] = $tier->getSaleStartAt()->format(\DateTimeInterface::ATOM);
			}
			$offers[] = $offer;
		}
		if (1 === count($offers)) {
			$node['offers'] = $offers[0];
		} elseif ([] !== $offers) {
			$node['offers'] = $offers;
		}

		return $node;
	}

	/**
	 * Safely encodes JSON-LD for embedding inside `<script type="application/ld+json">`.
	 *
	 * @param array<string, mixed> $node
	 */
	public function encode(array $node): string
	{
		return json_encode(
			$node,
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR,
		);
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function buildLocations(Event $event, ?EventOccurrence $occurrence): array
	{
		$locations = [];
		$venueName = $occurrence?->getVenueOverride() ?? $event->getVenueName();
		$address = $event->getVenueAddress();

		if ((null !== $venueName && '' !== $venueName) || [] !== $address) {
			$place = ['@type' => 'Place'];
			if (null !== $venueName && '' !== $venueName) {
				$place['name'] = $venueName;
			}
			if ([] !== $address) {
				$postal = ['@type' => 'PostalAddress'];
				foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode', 'addressCountry'] as $field) {
					if (isset($address[$field]) && is_string($address[$field]) && '' !== trim($address[$field])) {
						$postal[$field] = trim($address[$field]);
					}
				}
				if (count($postal) > 1) {
					$place['address'] = $postal;
				}
			}
			$locations[] = $place;
		}

		$onlineUrl = $occurrence?->getOnlineUrlOverride() ?? $event->getOnlineUrl();
		if (null !== $onlineUrl && '' !== $onlineUrl) {
			$safeOnlineUrl = UriHelper::sanitizeWebUrl($onlineUrl, ['https', 'http'], false);
			if (null !== $safeOnlineUrl) {
				$locations[] = ['@type' => 'VirtualLocation', 'url' => $safeOnlineUrl];
			}
		}

		return $locations;
	}
}
