<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Api;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\PublishedContentContext;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventOccurrenceTierStock;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Repository\BookableResourceRepository;
use iikiti\Extension\Events\Repository\EventRepository;
use iikiti\Extension\Events\Service\ResourceAvailabilityService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[Route('/api/events/v1')]
final class PublicEventsController extends AbstractController
{
	public function __construct(
		private readonly EventRepository $eventRepository,
		private readonly BookableResourceRepository $resourceRepository,
		private readonly EntityManagerInterface $entityManager,
		private readonly ResourceAvailabilityService $availabilityService,
		private readonly PublishedContentContext $publishedContext,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	#[Route('/events', name: 'api_events_v1_list', methods: ['GET'])]
	public function listEvents(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$limit = max(1, min(100, (int) $request->query->get('limit', '25')));
		$offset = max(0, (int) $request->query->get('offset', '0'));

		$items = $this->publishedContext->runLiveOnly(function () use ($siteId, $limit, $offset): array {
			$events = $this->eventRepository->findUpcomingForSite($siteId, $limit, $offset);
			if ([] === $events) {
				return [];
			}

			$eventIds = array_map(static fn (Event $e): int => (int) $e->getId(), $events);
			$tiersTable = $this->tableNames->resolve('events_ticket_tiers');
			$tierRows = $this->entityManager->getConnection()->fetchAllAssociative(
				sprintf(
					'SELECT event_id, MIN(price_minor) AS min_price, MIN(currency_code) AS currency
					 FROM %s
					 WHERE site_id = :siteId AND event_id IN (:ids) AND enabled = TRUE
					 GROUP BY event_id',
					$tiersTable,
				),
				['siteId' => $siteId, 'ids' => $eventIds],
				['ids' => ArrayParameterType::INTEGER],
			);
			$pricesByEvent = [];
			foreach ($tierRows as $row) {
				$pricesByEvent[(int) $row['event_id']] = [
					'minPriceMinor' => (int) $row['min_price'],
					'currencyCode' => (string) $row['currency'],
				];
			}

			$out = [];
			foreach ($events as $event) {
				$id = (int) $event->getId();
				$out[] = [
					'id' => $id,
					'slug' => $event->getSlug(),
					'title' => $event->getTitle(),
					'description' => $event->getDescription(),
					'timezone' => $event->getTimezone(),
					'startAt' => $event->getStartAt()?->format(\DateTimeInterface::ATOM),
					'endAt' => $event->getEndAt()?->format(\DateTimeInterface::ATOM),
					'attendanceMode' => $event->getAttendanceMode(),
					'status' => $event->getStatus(),
					'venueName' => $event->getVenueName(),
					'isFeatured' => $event->isFeatured(),
					'icsUrl' => '/events/'.$event->getSlug().'.ics',
					'startingPrice' => $pricesByEvent[$id] ?? null,
				];
			}

			return $out;
		});

		return $this->json(['items' => $items, 'limit' => $limit, 'offset' => $offset]);
	}

	#[Route('/events/{slug}', name: 'api_events_v1_detail', methods: ['GET'])]
	public function getEvent(string $slug): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$event = $this->publishedContext->runLiveOnly(fn () => $this->eventRepository->findBySiteAndSlug($siteId, $slug));
		if (null === $event) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		/** @var list<EventOccurrence> $occurrences */
		$occurrences = $this->entityManager->getRepository(EventOccurrence::class)->findBy(
			['siteId' => $siteId, 'eventId' => $event->getId()],
			['startAt' => 'ASC'],
			100,
		);
		/** @var list<EventTicketTier> $tiers */
		$tiers = $this->entityManager->getRepository(EventTicketTier::class)->findBy(
			['siteId' => $siteId, 'eventId' => $event->getId(), 'enabled' => true],
			['position' => 'ASC'],
		);

		// Batch-load all stock rows for these occurrences in a single query (zero N+1).
		$occIds = array_values(array_filter(array_map(static fn (EventOccurrence $o): ?int => $o->getId(), $occurrences), static fn (?int $id): bool => null !== $id));
		$stockByKey = [];
		$usedByOcc = [];
		if ([] !== $occIds) {
			/** @var list<EventOccurrenceTierStock> $stocks */
			$stocks = $this->entityManager->createQueryBuilder()->
				select('s')->
				from(EventOccurrenceTierStock::class, 's')->
				where('s.siteId = :siteId AND s.occurrenceId IN (:occIds)')->
				setParameter('siteId', $siteId)->
				setParameter('occIds', $occIds)->
				getQuery()->
				getResult();
			foreach ($stocks as $stock) {
				$key = $stock->getOccurrenceId().':'.$stock->getTierId();
				$stockByKey[$key] = $stock;
				$usedByOcc[$stock->getOccurrenceId()] = ($usedByOcc[$stock->getOccurrenceId()] ?? 0) + $stock->getReservedCount() + $stock->getSoldCount();
			}
		}

		$tierList = [];
		foreach ($tiers as $tier) {
			$tierList[] = [
				'id' => $tier->getId(),
				'code' => $tier->getCode(),
				'name' => $tier->getName(),
				'tierKind' => $tier->getTierKind(),
				'priceMinor' => $tier->getPriceMinor(),
				'depositMinor' => $tier->getDepositMinor(),
				'currencyCode' => $tier->getCurrencyCode(),
				'capacity' => $tier->getCapacity(),
				'minPerOrder' => $tier->getMinPerOrder(),
				'maxPerOrder' => $tier->getMaxPerOrder(),
			];
		}

		$occList = [];
		foreach ($occurrences as $occ) {
			$occId = (int) $occ->getId();
			$eventCap = $occ->getCapacityOverride() ?? $event->getCapacityTotal();
			$eventRemaining = null !== $eventCap ? max(0, $eventCap - ($usedByOcc[$occId] ?? 0)) : null;

			$availability = [];
			foreach ($tiers as $tier) {
				$tierId = (int) $tier->getId();
				$stock = $stockByKey[$occId.':'.$tierId] ?? null;
				$cap = null !== $stock ? $stock->getCapacity() : $tier->getCapacity();
				$reserved = null !== $stock ? $stock->getReservedCount() : 0;
				$sold = null !== $stock ? $stock->getSoldCount() : 0;
				$remaining = null !== $cap ? max(0, $cap - $reserved - $sold) : null;
				if (null !== $eventRemaining) {
					$remaining = null === $remaining ? $eventRemaining : min($remaining, $eventRemaining);
				}

				$availability[(string) $tierId] = [
					'capacity' => $cap,
					'reserved' => $reserved,
					'sold' => $sold,
					'remaining' => $remaining,
				];
			}

			$occList[] = [
				'id' => $occId,
				'occurrenceKey' => $occ->getOccurrenceKey(),
				'startAt' => $occ->getStartAt()->format(\DateTimeInterface::ATOM),
				'endAt' => $occ->getEndAt()->format(\DateTimeInterface::ATOM),
				'status' => $occ->getStatus(),
				'venueOverride' => $occ->getVenueOverride(),
				'onlineUrlOverride' => $occ->getOnlineUrlOverride(),
				'availability' => $availability,
			];
		}

		return $this->json([
			'id' => $event->getId(),
			'slug' => $event->getSlug(),
			'title' => $event->getTitle(),
			'description' => $event->getDescription(),
			'timezone' => $event->getTimezone(),
			'startAt' => $event->getStartAt()?->format(\DateTimeInterface::ATOM),
			'endAt' => $event->getEndAt()?->format(\DateTimeInterface::ATOM),
			'rrule' => $event->getRrule(),
			'attendanceMode' => $event->getAttendanceMode(),
			'status' => $event->getStatus(),
			'venueName' => $event->getVenueName(),
			'venueAddress' => $event->getVenueAddress(),
			'onlineUrl' => $event->getOnlineUrl(),
			'organizer' => $event->getOrganizer(),
			'icsUrl' => '/events/'.$event->getSlug().'.ics',
			'tiers' => $tierList,
			'occurrences' => $occList,
		]);
	}

	#[Route('/resources', name: 'api_events_v1_resources', methods: ['GET'])]
	public function listResources(): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$resources = $this->resourceRepository->findEnabledForSite($siteId);

		$items = array_map(static fn (BookableResource $r): array => [
			'id' => $r->getId(),
			'slug' => $r->getSlug(),
			'name' => $r->getName(),
			'description' => $r->getDescription(),
			'kind' => $r->getKind(),
			'timezone' => $r->getTimezone(),
			'slotDurationMin' => $r->getSlotDurationMin(),
			'capacity' => $r->getCapacity(),
			'priceMinor' => $r->getPriceMinor(),
			'depositMinor' => $r->getDepositMinor(),
			'currencyCode' => $r->getCurrencyCode(),
		], $resources);

		return $this->json(['items' => $items]);
	}

	#[Route('/resources/{slug}/slots', name: 'api_events_v1_resource_slots', methods: ['GET'])]
	public function resourceSlots(string $slug, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		$resource = $this->resourceRepository->findBySiteAndSlug($siteId, $slug);
		if (null === $resource || !$resource->isEnabled()) {
			return $this->json(['error' => 'Bookable resource not found.'], 404);
		}

		$utc = new \DateTimeZone('UTC');
		try {
			$from = $request->query->has('from') ?
				new \DateTimeImmutable((string) $request->query->get('from'), $utc) :
				new \DateTimeImmutable('now', $utc);
			$to = $request->query->has('to') ?
				new \DateTimeImmutable((string) $request->query->get('to'), $utc) :
				$from->modify('+14 days');
		} catch (\Throwable) {
			return $this->json(['error' => 'Invalid from/to date parameter.'], 422);
		}

		$slots = $this->availabilityService->listAvailableSlots($resource, $from, $to);

		return $this->json([
			'resourceId' => $resource->getId(),
			'slug' => $resource->getSlug(),
			'timezone' => $resource->getTimezone(),
			'slots' => array_map(static fn ($s): array => $s->toArray(), $slots),
		]);
	}

	private function requireSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('Site context is required.');
		}
		$siteId = (int) SiteRegistry::getCurrent()->getId();
		if ($siteId <= 0) {
			throw $this->createNotFoundException('Valid site context is required.');
		}

		return $siteId;
	}
}
