<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventOrderLink;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\BookingService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_SITE_MANAGER')]
#[Route('/api/admin/events/bookings')]
final class BookingsAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BookingService $bookingService,
		private readonly AuditRecorder $auditRecorder,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		#[Autowire(service: 'limiter.events_roster_export')]
		private readonly RateLimiterFactory $rosterExportLimiter,
	) {
	}

	#[Route('', name: 'api_admin_events_bookings_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$criteria = ['siteId' => $siteId];
		if ($request->query->has('eventId')) {
			$criteria['eventId'] = (int) $request->query->get('eventId');
		}
		if ($request->query->has('occurrenceId')) {
			$criteria['occurrenceId'] = (int) $request->query->get('occurrenceId');
		}
		if ($request->query->has('state') && '' !== (string) $request->query->get('state')) {
			$criteria['state'] = (string) $request->query->get('state');
		}

		/** @var list<EventBooking> $bookings */
		$bookings = $this->entityManager->getRepository(EventBooking::class)->findBy($criteria, ['createdAt' => 'DESC'], 200);

		return $this->json([
			'items' => array_map(static fn (EventBooking $b): array => [
				'id' => $b->getId(),
				'bookingNumber' => $b->getBookingNumber(),
				'bookingKind' => $b->getBookingKind(),
				'eventId' => $b->getEventId(),
				'occurrenceId' => $b->getOccurrenceId(),
				'resourceId' => $b->getResourceId(),
				'attendeeName' => $b->getAttendeeName(),
				'attendeeEmail' => $b->getAttendeeEmail(),
				'state' => $b->getState(),
				'totalMinor' => $b->getTotalMinor(),
				'depositDueMinor' => $b->getDepositDueMinor(),
				'amountPaidMinor' => $b->getAmountPaidMinor(),
				'balanceDueMinor' => $b->getBalanceDueMinor(),
				'currencyCode' => $b->getCurrencyCode(),
				'createdAt' => $b->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $bookings),
		]);
	}

	#[Route('/export.csv', name: 'api_admin_events_bookings_export_csv', methods: ['GET'])]
	public function exportCsv(Request $request): Response
	{
		$siteId = $this->requireAuthorizedSiteId();
		if (!$this->rosterExportLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return new Response('Rate limit exceeded.', 429);
		}

		/** @var list<EventBooking> $bookings */
		$bookings = $this->entityManager->getRepository(EventBooking::class)->findBy(['siteId' => $siteId], ['createdAt' => 'DESC'], 5000);

		$stream = fopen('php://temp', 'r+');
		if (false === $stream) {
			return new Response('Unable to create export stream.', 500);
		}
		fputcsv($stream, ['Booking Number', 'Kind', 'Attendee Name', 'Attendee Email', 'State', 'Total Minor', 'Paid Minor', 'Currency', 'Created At'], ',', '"', '');
		foreach ($bookings as $b) {
			fputcsv($stream, [
				$this->neutralizeCsv($b->getBookingNumber()),
				$this->neutralizeCsv($b->getBookingKind()),
				$this->neutralizeCsv($b->getAttendeeName()),
				$this->neutralizeCsv($b->getAttendeeEmail()),
				$this->neutralizeCsv($b->getState()),
				(string) $b->getTotalMinor(),
				(string) $b->getAmountPaidMinor(),
				$this->neutralizeCsv($b->getCurrencyCode()),
				$b->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], ',', '"', '');
		}
		rewind($stream);
		$csv = stream_get_contents($stream);
		fclose($stream);

		$this->auditRecorder->record(
			summary: sprintf('Exported %d event bookings to CSV.', count($bookings)),
			action: 'events_roster_exported',
			objectType: 'events_bookings',
			details: ['count' => count($bookings)],
			siteId: $siteId,
		);

		return new Response(false !== $csv ? $csv : '', 200, [
			'Content-Type' => 'text/csv; charset=utf-8',
			'Content-Disposition' => 'attachment; filename="events-bookings.csv"',
			'Cache-Control' => 'private, no-store',
		]);
	}

	#[Route('/{bookingId}/cancel', name: 'api_admin_events_bookings_cancel', requirements: ['bookingId' => '\d+'], methods: ['POST'])]
	public function cancel(int $bookingId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$booking = $this->entityManager->find(EventBooking::class, $bookingId);
		if (null === $booking || $booking->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Booking not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		$reason = is_array($data) && is_string($data['reason'] ?? null) ? mb_substr(trim($data['reason']), 0, 500) : 'Cancelled by admin';
		try {
			$this->bookingService->cancelBooking($booking, $reason, notifyAttendee: true);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['id' => $booking->getId(), 'state' => $booking->getState()]);
	}

	#[Route('/{bookingId}/refund', name: 'api_admin_events_bookings_refund', requirements: ['bookingId' => '\d+'], methods: ['POST'])]
	public function refund(int $bookingId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$booking = $this->entityManager->find(EventBooking::class, $bookingId);
		if (null === $booking || $booking->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Booking not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		$reason = is_array($data) && is_string($data['reason'] ?? null) ? mb_substr(trim($data['reason']), 0, 500) : 'Refunded by admin';
		try {
			$this->bookingService->cancelBooking($booking, $reason, notifyAttendee: true, refunded: true);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['id' => $booking->getId(), 'state' => $booking->getState()]);
	}

	#[Route('/{bookingId}/settle-balance', name: 'api_admin_events_bookings_settle_balance', requirements: ['bookingId' => '\d+'], methods: ['POST'])]
	public function settleBalance(int $bookingId, Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$booking = $this->entityManager->find(EventBooking::class, $bookingId);
		if (null === $booking || $booking->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Booking not found.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		$amount = is_array($data) && isset($data['amountMinor']) ? max(0, (int) $data['amountMinor']) : $booking->getBalanceDueMinor();
		$purpose = EventBooking::STATE_DEPOSIT_PAID === $booking->getState() ? EventOrderLink::PURPOSE_BALANCE : EventOrderLink::PURPOSE_FULL;

		$settled = $this->bookingService->settleBookingPayment($booking, $purpose, $amount);
		if (!$settled) {
			return $this->json(['error' => 'Booking cannot be settled in its current state.'], 409);
		}

		$this->entityManager->refresh($booking);

		return $this->json([
			'id' => $booking->getId(),
			'state' => $booking->getState(),
			'amountPaidMinor' => $booking->getAmountPaidMinor(),
			'balanceDueMinor' => $booking->getBalanceDueMinor(),
		]);
	}

	#[Route('/{bookingId}/no-show', name: 'api_admin_events_bookings_no_show', requirements: ['bookingId' => '\d+'], methods: ['POST'])]
	public function markNoShow(int $bookingId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$booking = $this->entityManager->find(EventBooking::class, $bookingId);
		if (null === $booking || $booking->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Booking not found.'], 404);
		}

		try {
			$this->bookingService->markNoShow($booking);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['id' => $booking->getId(), 'state' => $booking->getState()]);
	}

	/**
	 * Neutralizes spreadsheet formula injection (CWE-1236) including leading
	 * whitespace, newlines, and control characters.
	 */
	private function neutralizeCsv(string $value): string
	{
		if ('' !== $value && (1 === preg_match('/^[\s\r\n]*[=+\-@]/', $value) || in_array($value[0], ["\t", "\r", "\n"], true))) {
			return "'".$value;
		}

		return $value;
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
