<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventOccurrence;
use iikiti\Extension\Events\Entity\EventTicketTier;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Pipeline\EventsPipelineTriggerProvider;
use iikiti\Extension\Events\Repository\EventRepository;
use iikiti\Extension\Events\Service\EventsEcommerceBridge;
use iikiti\Extension\Events\Service\OccurrenceSyncService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/events')]
final class EventsAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly EventRepository $eventRepository,
		private readonly OccurrenceSyncService $syncService,
		private readonly EventsEcommerceBridge $ecommerceBridge,
		private readonly AuditRecorder $auditRecorder,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[Route('', name: 'api_admin_events_list', methods: ['GET'])]
	public function list(): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$events = $this->eventRepository->findUpcomingForSite($siteId, 200, 0, includePast: true);

		return $this->json([
			'ecommerceCheckoutActive' => $this->ecommerceBridge->isCheckoutActive($siteId),
			'items' => array_map($this->serializeEvent(...), $events),
		]);
	}

	#[Route('/{eventId}', name: 'api_admin_events_get', requirements: ['eventId' => '\d+'], methods: ['GET'])]
	public function getOne(int $eventId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		if (null === $event || (int) $event->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		/** @var list<EventTicketTier> $tiers */
		$tiers = $this->entityManager->getRepository(EventTicketTier::class)->findBy(['siteId' => $siteId, 'eventId' => $eventId], ['position' => 'ASC']);

		return $this->json(array_merge($this->serializeEvent($event), [
			'description' => $event->getDescription(),
			'onlineUrl' => $event->getOnlineUrl(),
			'exdates' => $event->getExdates(),
			'tiers' => array_map(static fn (EventTicketTier $t): array => [
				'id' => $t->getId(),
				'code' => $t->getCode(),
				'name' => $t->getName(),
				'tierKind' => $t->getTierKind(),
				'priceMinor' => $t->getPriceMinor(),
				'depositMinor' => $t->getDepositMinor(),
				'currencyCode' => $t->getCurrencyCode(),
				'capacity' => $t->getCapacity(),
				'minPerOrder' => $t->getMinPerOrder(),
				'maxPerOrder' => $t->getMaxPerOrder(),
				'issueTicketsOnDeposit' => $t->isIssueTicketsOnDeposit(),
				'enabled' => $t->isEnabled(),
			], $tiers),
		]));
	}

	#[Route('', name: 'api_admin_events_create', methods: ['POST'])]
	public function create(Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$slug = is_string($data['slug'] ?? null) ? strtolower(trim($data['slug'])) : '';
		$title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
		if ('' === $slug || '' === $title) {
			return $this->json(['error' => 'slug and title are required.'], 422);
		}

		$registryTable = $this->tableNames->resolve('events_slug_registry');
		$existing = $this->entityManager->getConnection()->fetchOne(
			sprintf('SELECT event_id FROM %s WHERE site_id = :siteId AND slug = :slug', $registryTable),
			['siteId' => $siteId, 'slug' => $slug],
		);
		if (false !== $existing) {
			return $this->json(['error' => 'An event with this slug already exists on this site.'], 409);
		}

		$event = new Event();
		$event->setSiteId($siteId);
		$event->setSlug($slug);
		$event->setTitle($title);

		try {
			$this->applyEventPayload($event, $data);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($event);
		$this->entityManager->flush();

		$this->entityManager->getConnection()->executeStatement(
			sprintf('INSERT INTO %s (site_id, slug, event_id) VALUES (:siteId, :slug, :eventId)', $registryTable),
			['siteId' => $siteId, 'slug' => $slug, 'eventId' => $event->getId()],
		);

		$synced = $this->syncService->syncForEvent($event);

		$this->auditRecorder->record(
			action: 'events_event_created',
			summary: sprintf('Created event "%s" (%s)', $title, $slug),
			objectType: 'event',
			objectId: $event->getId(),
			siteId: $siteId,
		);

		return $this->json(['id' => $event->getId(), 'slug' => $event->getSlug(), 'occurrencesSynced' => $synced], 201);
	}

	#[Route('/{eventId}', name: 'api_admin_events_update', requirements: ['eventId' => '\d+'], methods: ['PUT'])]
	public function update(int $eventId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		if (null === $event || (int) $event->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			if (is_string($data['title'] ?? null) && '' !== trim($data['title'])) {
				$event->setTitle($data['title']);
			}
			$this->applyEventPayload($event, $data);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();
		$synced = $this->syncService->syncForEvent($event);

		$this->auditRecorder->record(
			action: 'events_event_updated',
			summary: sprintf('Updated event "%s" (#%d)', $event->getTitle(), $eventId),
			objectType: 'event',
			objectId: $eventId,
			siteId: $siteId,
		);

		return $this->json(['id' => $eventId, 'occurrencesSynced' => $synced]);
	}

	#[Route('/{eventId}', name: 'api_admin_events_delete', requirements: ['eventId' => '\d+'], methods: ['DELETE'])]
	public function delete(int $eventId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		if (null === $event || (int) $event->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		$title = $event->getTitle();
		$this->entityManager->remove($event);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			action: 'events_event_deleted',
			summary: sprintf('Deleted event "%s" (#%d)', $title, $eventId),
			objectType: 'event',
			objectId: $eventId,
			siteId: $siteId,
		);

		return $this->json(['deleted' => true]);
	}

	#[Route('/{eventId}/tiers', name: 'api_admin_events_create_tier', requirements: ['eventId' => '\d+'], methods: ['POST'])]
	public function createTier(int $eventId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		if (null === $event || (int) $event->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$code = is_string($data['code'] ?? null) ? strtolower(trim($data['code'])) : '';
		$name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
		if ('' === $code || '' === $name) {
			return $this->json(['error' => 'code and name are required.'], 422);
		}

		try {
			$tier = new EventTicketTier(
				siteId: $siteId,
				eventId: $eventId,
				code: $code,
				name: $name,
				tierKind: is_string($data['tierKind'] ?? null) ? $data['tierKind'] : EventTicketTier::KIND_FREE,
				priceMinor: (int) ($data['priceMinor'] ?? 0),
				currencyCode: is_string($data['currencyCode'] ?? null) ? $data['currencyCode'] : 'USD',
			);
			$this->applyTierPayload($tier, $data);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->persist($tier);
		$this->entityManager->flush();

		$syncedVariants = null;
		if (EventTicketTier::KIND_FREE !== $tier->getTierKind() && true === ($data['syncToEcommerce'] ?? false)) {
			$syncedVariants = $this->ecommerceBridge->syncTierToCatalog($event, $tier);
		}

		return $this->json([
			'id' => $tier->getId(),
			'code' => $tier->getCode(),
			'tierKind' => $tier->getTierKind(),
			'ecommerceVariants' => $syncedVariants,
		], 201);
	}

	#[Route('/{eventId}/tiers/{tierId}', name: 'api_admin_events_update_tier', requirements: ['eventId' => '\d+', 'tierId' => '\d+'], methods: ['PUT'])]
	public function updateTier(int $eventId, int $tierId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		$tier = $this->entityManager->find(EventTicketTier::class, $tierId);
		if (null === $event || (int) $event->getSiteId() !== $siteId || null === $tier || $tier->getSiteId() !== $siteId || $tier->getEventId() !== $eventId) {
			return $this->json(['error' => 'Ticket tier not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		try {
			if (is_string($data['name'] ?? null) && '' !== trim($data['name'])) {
				$tier->setName($data['name']);
			}
			if (is_string($data['tierKind'] ?? null)) {
				$tier->setTierKind($data['tierKind']);
			}
			if (isset($data['priceMinor'])) {
				$tier->setPriceMinor((int) $data['priceMinor']);
			}
			if (is_string($data['currencyCode'] ?? null)) {
				$tier->setCurrencyCode($data['currencyCode']);
			}
			$this->applyTierPayload($tier, $data);
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		}

		$this->entityManager->flush();

		$syncedVariants = null;
		if (EventTicketTier::KIND_FREE !== $tier->getTierKind() && true === ($data['syncToEcommerce'] ?? false)) {
			$syncedVariants = $this->ecommerceBridge->syncTierToCatalog($event, $tier);
		}

		return $this->json(['id' => $tierId, 'ecommerceVariants' => $syncedVariants]);
	}

	#[Route('/{eventId}/tiers/{tierId}', name: 'api_admin_events_delete_tier', requirements: ['eventId' => '\d+', 'tierId' => '\d+'], methods: ['DELETE'])]
	public function deleteTier(int $eventId, int $tierId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$tier = $this->entityManager->find(EventTicketTier::class, $tierId);
		if (null === $tier || $tier->getSiteId() !== $siteId || $tier->getEventId() !== $eventId) {
			return $this->json(['error' => 'Ticket tier not found.'], 404);
		}

		$this->entityManager->remove($tier);
		$this->entityManager->flush();

		return $this->json(['deleted' => true]);
	}

	#[Route('/{eventId}/sync-occurrences', name: 'api_admin_events_sync_occurrences', requirements: ['eventId' => '\d+'], methods: ['POST'])]
	public function syncOccurrences(int $eventId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$event = $this->entityManager->find(Event::class, $eventId);
		if (null === $event || (int) $event->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Event not found.'], 404);
		}

		$count = $this->syncService->syncForEvent($event);

		return $this->json(['eventId' => $eventId, 'syncedCount' => $count]);
	}

	#[Route('/occurrences/{occurrenceId}/cancel', name: 'api_admin_events_cancel_occurrence', requirements: ['occurrenceId' => '\d+'], methods: ['POST'])]
	public function cancelOccurrence(int $occurrenceId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$occ = $this->entityManager->find(EventOccurrence::class, $occurrenceId);
		if (null === $occ || $occ->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Occurrence not found.'], 404);
		}

		$occ->setStatus(EventOccurrence::STATUS_CANCELLED);
		$occ->setIsOverride(true);
		$this->entityManager->flush();

		$bookingsTable = $this->tableNames->resolve('events_bookings');
		$affected = (int) $this->entityManager->getConnection()->fetchOne(
			sprintf("SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND occurrence_id = :occId AND state IN ('confirmed', 'deposit_paid')", $bookingsTable),
			['siteId' => $siteId, 'occId' => $occurrenceId],
		);

		$this->auditRecorder->record(
			action: 'events_occurrence_cancelled',
			summary: sprintf('Cancelled event occurrence %s (#%d)', $occ->getOccurrenceKey(), $occurrenceId),
			objectType: 'events_occurrences',
			objectId: $occurrenceId,
			siteId: $siteId,
			details: ['affectedBookings' => $affected],
		);

		$this->pipelineDispatcher?->dispatch(
			siteId: $siteId,
			triggerKey: EventsPipelineTriggerProvider::TRIGGER_OCCURRENCE_CANCELLED,
			triggerPayload: [
				'site_id' => $siteId,
				'event_id' => $occ->getEventId(),
				'occurrence_id' => $occurrenceId,
				'occurrence_key' => $occ->getOccurrenceKey(),
				'start_at' => $occ->getStartAt()->format(\DateTimeInterface::ATOM),
				'affected_booking_count' => $affected,
			],
			idempotencyKey: sprintf('evt_occ_cancel:%d:%d', $siteId, $occurrenceId),
		);

		return $this->json(['cancelled' => true, 'affectedBookingCount' => $affected]);
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyEventPayload(Event $event, array $data): void
	{
		if (is_string($data['description'] ?? null)) {
			$event->setDescription($data['description']);
		}
		if (is_string($data['timezone'] ?? null) && '' !== $data['timezone']) {
			$event->setTimezone($data['timezone']);
		}
		if (is_string($data['startAt'] ?? null) && '' !== $data['startAt']) {
			$event->setStartAt(new \DateTimeImmutable($data['startAt']));
		}
		if (is_string($data['endAt'] ?? null) && '' !== $data['endAt']) {
			$event->setEndAt(new \DateTimeImmutable($data['endAt']));
		}
		if (is_string($data['rrule'] ?? null)) {
			$event->setRrule($data['rrule']);
		}
		if (is_string($data['attendanceMode'] ?? null)) {
			$event->setAttendanceMode($data['attendanceMode']);
		}
		if (is_string($data['status'] ?? null)) {
			$event->setStatus($data['status']);
		}
		if (is_string($data['venueName'] ?? null)) {
			$event->setVenueName($data['venueName']);
		}
		if (is_string($data['onlineUrl'] ?? null) && '' !== trim($data['onlineUrl'])) {
			$sanitized = UriHelper::sanitizeWebUrl(trim($data['onlineUrl']), ['https', 'http'], false);
			if (null === $sanitized) {
				throw new \InvalidArgumentException('Invalid onlineUrl: must be an absolute http(s) URL.');
			}
			$event->setOnlineUrl($sanitized);
		}
		if (array_key_exists('capacityTotal', $data)) {
			$event->setCapacityTotal(null === $data['capacityTotal'] ? null : (int) $data['capacityTotal']);
		}
		if (array_key_exists('isFeatured', $data)) {
			$event->setIsFeatured((bool) $data['isFeatured']);
		}
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private function applyTierPayload(EventTicketTier $tier, array $data): void
	{
		if (array_key_exists('depositMinor', $data)) {
			$deposit = null === $data['depositMinor'] ? null : (int) $data['depositMinor'];
			if (EventTicketTier::KIND_DEPOSIT === $tier->getTierKind() && (null === $deposit || $deposit <= 0 || $deposit >= $tier->getPriceMinor())) {
				throw new \InvalidArgumentException('Deposit amount must be > 0 and strictly less than priceMinor.');
			}
			$tier->setDepositMinor($deposit);
		}
		if (array_key_exists('capacity', $data)) {
			$tier->setCapacity(null === $data['capacity'] ? null : (int) $data['capacity']);
		}
		if (isset($data['minPerOrder'])) {
			$tier->setMinPerOrder((int) $data['minPerOrder']);
		}
		if (isset($data['maxPerOrder'])) {
			$tier->setMaxPerOrder((int) $data['maxPerOrder']);
		}
		if (is_string($data['saleStartAt'] ?? null) && '' !== $data['saleStartAt']) {
			$tier->setSaleStartAt(new \DateTimeImmutable($data['saleStartAt']));
		}
		if (is_string($data['saleEndAt'] ?? null) && '' !== $data['saleEndAt']) {
			$tier->setSaleEndAt(new \DateTimeImmutable($data['saleEndAt']));
		}
		if (is_string($data['taxClassCode'] ?? null)) {
			$tier->setTaxClassCode($data['taxClassCode']);
		}
		if (isset($data['position'])) {
			$tier->setPosition((int) $data['position']);
		}
		if (array_key_exists('enabled', $data)) {
			$tier->setEnabled((bool) $data['enabled']);
		}
		if (array_key_exists('issueTicketsOnDeposit', $data)) {
			$tier->setIssueTicketsOnDeposit((bool) $data['issueTicketsOnDeposit']);
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private function serializeEvent(Event $e): array
	{
		return [
			'id' => $e->getId(),
			'slug' => $e->getSlug(),
			'title' => $e->getTitle(),
			'timezone' => $e->getTimezone(),
			'startAt' => $e->getStartAt()?->format(\DateTimeInterface::ATOM),
			'endAt' => $e->getEndAt()?->format(\DateTimeInterface::ATOM),
			'rrule' => $e->getRrule(),
			'attendanceMode' => $e->getAttendanceMode(),
			'status' => $e->getStatus(),
			'venueName' => $e->getVenueName(),
			'capacityTotal' => $e->getCapacityTotal(),
			'isFeatured' => $e->isFeatured(),
			'isPublished' => true === $e->isPublished(),
		];
	}

	private function requireAuthorizedSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('Site context is required.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) $site->getId();
		if ($siteId <= 0) {
			throw $this->createNotFoundException('Valid site context is required.');
		}
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			throw $this->createAccessDeniedException('Site management access required.');
		}

		return $siteId;
	}
}
