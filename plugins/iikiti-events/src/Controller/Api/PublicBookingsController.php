<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Api;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Events\Entity\BookableResource;
use iikiti\Extension\Events\Entity\CapacityHold;
use iikiti\Extension\Events\Entity\Event;
use iikiti\Extension\Events\Entity\EventBooking;
use iikiti\Extension\Events\Entity\EventTicket;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\BookingService;
use iikiti\Extension\Events\Service\CapacityHoldService;
use iikiti\Extension\Events\Service\IcsCalendarBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[Route('/api/events/v1')]
final class PublicBookingsController extends AbstractController
{
	private const string CART_COOKIE_NAME = 'iikiti_cart';
	private const int MAX_CUSTOM_ANSWERS_BYTES = 16384;
	private const int MAX_CUSTOM_ANSWERS_KEYS = 50;
	private const int MAX_CUSTOM_ANSWERS_DEPTH = 3;

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly CapacityHoldService $holdService,
		private readonly BookingService $bookingService,
		private readonly IcsCalendarBuilder $icsBuilder,
		#[Autowire(service: 'limiter.events_hold_create')]
		private readonly RateLimiterFactory $holdCreateLimiter,
		#[Autowire(service: 'limiter.events_booking_create')]
		private readonly RateLimiterFactory $bookingCreateLimiter,
		#[Autowire(service: 'limiter.events_booking_lookup')]
		private readonly RateLimiterFactory $bookingLookupLimiter,
	) {
	}

	#[Route('/holds', name: 'api_events_v1_create_hold', methods: ['POST'])]
	public function createHold(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->holdCreateLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$rawOwnerToken = bin2hex(random_bytes(16));
		$ownerHash = hash('sha256', $rawOwnerToken);
		$quantity = max(1, (int) ($data['quantity'] ?? 1));

		try {
			if (isset($data['occurrenceId'], $data['tierId'])) {
				$hold = $this->holdService->holdTickets(
					siteId: $siteId,
					occurrenceId: (int) $data['occurrenceId'],
					tierId: (int) $data['tierId'],
					quantity: $quantity,
					ownerTokenHash: $ownerHash,
				);
			} elseif (isset($data['resourceId'], $data['slotStartAt'], $data['slotEndAt'])) {
				$hold = $this->holdService->holdResourceSlot(
					siteId: $siteId,
					resourceId: (int) $data['resourceId'],
					slotStartUtc: new \DateTimeImmutable((string) $data['slotStartAt']),
					slotEndUtc: new \DateTimeImmutable((string) $data['slotEndAt']),
					quantity: $quantity,
					ownerTokenHash: $ownerHash,
				);
			} else {
				return $this->json(['error' => 'Provide (occurrenceId, tierId) or (resourceId, slotStartAt, slotEndAt).'], 422);
			}
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		$response = $this->json([
			'holdId' => $hold->getId(),
			'ownerToken' => $rawOwnerToken,
			'quantity' => $hold->getQuantity(),
			'expiresAt' => $hold->getExpiresAt()->format(\DateTimeInterface::ATOM),
		], 201);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/holds/{holdId}', name: 'api_events_v1_release_hold', requirements: ['holdId' => '\d+'], methods: ['DELETE'])]
	public function releaseHold(int $holdId, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}

		// Header-only bearer token (never accept secret tokens in URL query strings).
		$token = trim($request->headers->get('X-Hold-Token') ?? '');
		$hold = $this->entityManager->find(CapacityHold::class, $holdId);
		if (null === $hold || $hold->getSiteId() !== $siteId) {
			return $this->json(['error' => 'Hold not found.'], 404);
		}
		if ('' === $token || !hash_equals($hold->getOwnerTokenHash(), hash('sha256', $token))) {
			return $this->json(['error' => 'Invalid hold token.'], 403);
		}
		if (CapacityHold::STATUS_ACTIVE !== $hold->getStatus() || null !== $hold->getBookingId()) {
			return $this->json(['error' => 'Only unattached active holds can be released publicly.'], 409);
		}

		$this->holdService->releaseHold($hold, CapacityHold::STATUS_RELEASED, [CapacityHold::STATUS_ACTIVE]);

		return $this->json(['released' => true]);
	}

	#[Route('/bookings', name: 'api_events_v1_create_booking', methods: ['POST'])]
	public function createBooking(Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->bookingCreateLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$name = is_string($data['attendeeName'] ?? null) ? trim($data['attendeeName']) : '';
		$email = is_string($data['attendeeEmail'] ?? null) ? strtolower(trim($data['attendeeEmail'])) : '';
		if ('' === $name || mb_strlen($name) > 191 || '' === $email || strlen($email) > 191 || false === filter_var($email, FILTER_VALIDATE_EMAIL)) {
			return $this->json(['error' => 'A valid attendeeName (<=191 chars) and attendeeEmail are required.'], 422);
		}

		$phone = is_string($data['attendeePhone'] ?? null) ? trim($data['attendeePhone']) : null;
		if (null !== $phone && strlen($phone) > 64) {
			return $this->json(['error' => 'attendeePhone must be at most 64 characters.'], 422);
		}

		$notes = is_string($data['notes'] ?? null) ? trim($data['notes']) : null;
		if (null !== $notes && mb_strlen($notes) > 2000) {
			return $this->json(['error' => 'notes must be at most 2000 characters.'], 422);
		}

		$customAnswers = null;
		if (isset($data['customAnswers'])) {
			if (!is_array($data['customAnswers']) || !$this->isBoundedAnswers($data['customAnswers'])) {
				return $this->json(['error' => 'customAnswers exceeds allowed size, key count, or nesting depth.'], 422);
			}
			$customAnswers = $data['customAnswers'];
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$quantity = max(1, (int) ($data['quantity'] ?? 1));
		$guestCartToken = $request->cookies->get(self::CART_COOKIE_NAME);
		$existingHoldId = isset($data['holdId']) ? (int) $data['holdId'] : null;
		$existingHoldToken = is_string($data['holdOwnerToken'] ?? null) ? $data['holdOwnerToken'] : $request->headers->get('X-Hold-Token');

		try {
			if (isset($data['occurrenceId'], $data['tierId'])) {
				$result = $this->bookingService->createEventBooking(
					siteId: $siteId,
					occurrenceId: (int) $data['occurrenceId'],
					tierId: (int) $data['tierId'],
					quantity: $quantity,
					attendeeName: $name,
					attendeeEmail: $email,
					attendeePhone: $phone,
					userId: $userId,
					guestCartToken: is_string($guestCartToken) ? $guestCartToken : null,
					customAnswers: $customAnswers,
					existingHoldId: $existingHoldId,
					existingHoldOwnerToken: is_string($existingHoldToken) ? $existingHoldToken : null,
				);
				$tickets = $result['tickets'];
			} elseif (isset($data['resourceId'], $data['slotStartAt'], $data['slotEndAt'])) {
				$result = $this->bookingService->createResourceBooking(
					siteId: $siteId,
					resourceId: (int) $data['resourceId'],
					slotStartUtc: new \DateTimeImmutable((string) $data['slotStartAt']),
					slotEndUtc: new \DateTimeImmutable((string) $data['slotEndAt']),
					quantity: $quantity,
					attendeeName: $name,
					attendeeEmail: $email,
					attendeePhone: $phone,
					userId: $userId,
					guestCartToken: is_string($guestCartToken) ? $guestCartToken : null,
					notes: $notes,
					existingHoldId: $existingHoldId,
					existingHoldOwnerToken: is_string($existingHoldToken) ? $existingHoldToken : null,
				);
				$tickets = [];
			} else {
				return $this->json(['error' => 'Provide (occurrenceId, tierId) or (resourceId, slotStartAt, slotEndAt).'], 422);
			}
		} catch (\DateMalformedStringException|\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], 422);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		$booking = $result['booking'];
		$payload = [
			'bookingId' => $booking->getId(),
			'bookingNumber' => $booking->getBookingNumber(),
			'state' => $booking->getState(),
			'totalMinor' => $booking->getTotalMinor(),
			'depositDueMinor' => $booking->getDepositDueMinor(),
			'currencyCode' => $booking->getCurrencyCode(),
			'tickets' => $tickets,
			'cartId' => $result['cartId'],
			'checkoutUrl' => $result['checkoutUrl'],
		];
		if (null !== $result['guestAccessToken']) {
			$payload['guestAccessToken'] = $result['guestAccessToken'];
		}

		$response = $this->json($payload, 201);
		$response->headers->set('Cache-Control', 'private, no-store');
		if (null !== $result['guestCartToken']) {
			$response->headers->setCookie($this->buildCartCookie($result['guestCartToken'], $request));
		}

		return $response;
	}

	// Register .ics route BEFORE /{bookingNumber} so it is never shadowed.
	#[Route('/bookings/{bookingNumber}.ics', name: 'api_events_v1_booking_ics', requirements: ['bookingNumber' => '[A-Za-z0-9-]+'], methods: ['GET'])]
	public function downloadBookingIcs(string $bookingNumber, Request $request): Response
	{
		$siteId = $this->requireSiteId();
		if (!$this->bookingLookupLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return new Response('Rate limit exceeded.', 429);
		}

		$booking = $this->findAuthorizedBooking($siteId, $bookingNumber, $request);
		if (null === $booking) {
			throw $this->createNotFoundException('Booking not found or access denied.');
		}

		$startAt = $booking->getSlotStartAt() ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$endAt = $booking->getSlotEndAt() ?? $startAt->modify('+1 hour');
		$title = $booking->getBookingNumber();
		$location = '';
		if (null !== $booking->getEventId()) {
			$event = $this->entityManager->find(Event::class, $booking->getEventId());
			if (null !== $event && (int) $event->getSiteId() === $siteId) {
				$title = $event->getTitle();
				$location = $event->getVenueName() ?? $event->getOnlineUrl() ?? '';
			}
		} elseif (null !== $booking->getResourceId()) {
			$resource = $this->entityManager->find(BookableResource::class, $booking->getResourceId());
			if (null !== $resource && (int) $resource->getSiteId() === $siteId) {
				$title = $resource->getName();
			}
		}

		$ics = $this->icsBuilder->buildForBooking(
			$booking,
			$title,
			$startAt,
			$endAt,
			$request->getHost(),
			'',
			$location,
			EventBooking::STATE_CANCELLED === $booking->getState(),
		);
		$safeName = strtolower(preg_replace('/[^a-z0-9-]/i', '', $booking->getBookingNumber()) ?? 'booking');

		return new Response($ics, 200, [
			'Content-Type' => 'text/calendar; charset=utf-8',
			'Content-Disposition' => sprintf('attachment; filename="%s.ics"', '' !== $safeName ? $safeName : 'booking'),
			'Cache-Control' => 'private, no-store',
		]);
	}

	#[Route('/bookings/{bookingNumber}', name: 'api_events_v1_get_booking', requirements: ['bookingNumber' => '[A-Za-z0-9-]+'], methods: ['GET'])]
	public function getBooking(string $bookingNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->bookingLookupLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$booking = $this->findAuthorizedBooking($siteId, $bookingNumber, $request);
		if (null === $booking) {
			return $this->json(['error' => 'Booking not found or access denied.'], 404);
		}

		/** @var list<EventTicket> $tickets */
		$tickets = $this->entityManager->getRepository(EventTicket::class)->findBy([
			'siteId' => $siteId,
			'bookingId' => $booking->getId(),
		]);

		$response = $this->json([
			'bookingNumber' => $booking->getBookingNumber(),
			'bookingKind' => $booking->getBookingKind(),
			'state' => $booking->getState(),
			'attendeeName' => $booking->getAttendeeName(),
			'totalMinor' => $booking->getTotalMinor(),
			'depositDueMinor' => $booking->getDepositDueMinor(),
			'amountPaidMinor' => $booking->getAmountPaidMinor(),
			'balanceDueMinor' => $booking->getBalanceDueMinor(),
			'currencyCode' => $booking->getCurrencyCode(),
			'slotStartAt' => $booking->getSlotStartAt()?->format(\DateTimeInterface::ATOM),
			'slotEndAt' => $booking->getSlotEndAt()?->format(\DateTimeInterface::ATOM),
			'tickets' => array_map(static fn (EventTicket $t): array => [
				'ticketCode' => $t->getTicketCode(),
				'holderName' => $t->getHolderName(),
				'status' => $t->getStatus(),
				'checkedInAt' => $t->getCheckedInAt()?->format(\DateTimeInterface::ATOM),
			], $tickets),
		]);
		$response->headers->set('Cache-Control', 'private, no-store');

		return $response;
	}

	#[Route('/bookings/{bookingNumber}/pay-balance', name: 'api_events_v1_pay_balance', requirements: ['bookingNumber' => '[A-Za-z0-9-]+'], methods: ['POST'])]
	public function payBalance(string $bookingNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}
		if (!$this->bookingCreateLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$booking = $this->findAuthorizedBooking($siteId, $bookingNumber, $request);
		if (null === $booking) {
			return $this->json(['error' => 'Booking not found or access denied.'], 404);
		}

		$user = $this->getUser();
		$userId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;
		$guestCartToken = $request->cookies->get(self::CART_COOKIE_NAME);

		try {
			$cartInfo = $this->bookingService->initiateBalancePayment($booking, $userId, is_string($guestCartToken) ? $guestCartToken : null);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		$response = $this->json([
			'bookingNumber' => $booking->getBookingNumber(),
			'balanceDueMinor' => $booking->getBalanceDueMinor(),
			'cartId' => $cartInfo['cartId'],
			'checkoutUrl' => $cartInfo['checkoutUrl'],
		]);
		$response->headers->set('Cache-Control', 'private, no-store');
		if (null !== $cartInfo['guestCartToken']) {
			$response->headers->setCookie($this->buildCartCookie($cartInfo['guestCartToken'], $request));
		}

		return $response;
	}

	#[Route('/bookings/{bookingNumber}/cancel', name: 'api_events_v1_cancel_booking', requirements: ['bookingNumber' => '[A-Za-z0-9-]+'], methods: ['POST'])]
	public function cancelBooking(string $bookingNumber, Request $request): JsonResponse
	{
		$siteId = $this->requireSiteId();
		if (!$this->isSameOriginSafe($request)) {
			return $this->json(['error' => 'Cross-origin request rejected.'], 403);
		}

		$booking = $this->findAuthorizedBooking($siteId, $bookingNumber, $request);
		if (null === $booking) {
			return $this->json(['error' => 'Booking not found or access denied.'], 404);
		}

		$data = json_decode($request->getContent(), true);
		$reason = is_array($data) && is_string($data['reason'] ?? null) ? mb_substr(trim($data['reason']), 0, 500) : 'Cancelled by attendee';
		try {
			$this->bookingService->cancelBooking($booking, $reason, notifyAttendee: true);
		} catch (\DomainException $e) {
			return $this->json(['error' => $e->getMessage()], 409);
		}

		return $this->json(['bookingNumber' => $booking->getBookingNumber(), 'state' => $booking->getState()]);
	}

	private function findAuthorizedBooking(int $siteId, string $bookingNumber, Request $request): ?EventBooking
	{
		/** @var EventBooking|null $booking */
		$booking = $this->entityManager->getRepository(EventBooking::class)->findOneBy([
			'siteId' => $siteId,
			'bookingNumber' => strtoupper(trim($bookingNumber)),
		]);
		if (null === $booking) {
			return null;
		}

		$user = $this->getUser();
		if ($user instanceof User && null !== $booking->getUserId() && (int) $user->getId() === $booking->getUserId()) {
			return $booking;
		}

		// Header-only bearer token (no query-string secret exposure).
		$guestToken = trim($request->headers->get('X-Booking-Token') ?? '');
		if ('' !== $guestToken && $this->bookingService->verifyGuestToken($booking, $guestToken)) {
			return $booking;
		}

		return null;
	}

	private function isSameOriginSafe(Request $request): bool
	{
		$secFetchSite = $request->headers->get('Sec-Fetch-Site');
		if (null !== $secFetchSite && '' !== $secFetchSite) {
			return 'same-origin' === strtolower(trim($secFetchSite));
		}

		$origin = $request->headers->get('Origin');
		if (null !== $origin && '' !== $origin) {
			$originNormalized = UriHelper::extractOrigin($origin);

			return null !== $originNormalized && $originNormalized === strtolower($request->getSchemeAndHttpHost());
		}

		$referer = $request->headers->get('Referer');
		if (null !== $referer && '' !== $referer) {
			$refererOrigin = UriHelper::extractOrigin($referer);

			return null !== $refererOrigin && $refererOrigin === strtolower($request->getSchemeAndHttpHost());
		}

		// Fail closed for cookie/session-authenticated state-changing requests missing all origin signals.
		return !$request->cookies->has(self::CART_COOKIE_NAME) && null === $this->getUser();
	}

	private function buildCartCookie(string $token, Request $request): Cookie
	{
		return Cookie::create(self::CART_COOKIE_NAME)->
			withValue($token)->
			withExpires(new \DateTimeImmutable('+14 days'))->
			withPath('/')->
			withSecure($request->isSecure())->
			withHttpOnly(true)->
			withSameSite(Cookie::SAMESITE_LAX);
	}

	/**
	 * @param array<mixed> $answers
	 */
	private function isBoundedAnswers(array $answers): bool
	{
		if (count($answers) > self::MAX_CUSTOM_ANSWERS_KEYS) {
			return false;
		}
		$encoded = json_encode($answers);
		if (false === $encoded || strlen($encoded) > self::MAX_CUSTOM_ANSWERS_BYTES) {
			return false;
		}

		return $this->checkDepth($answers, 1);
	}

	/**
	 * @param array<mixed> $value
	 */
	private function checkDepth(array $value, int $depth): bool
	{
		if ($depth > self::MAX_CUSTOM_ANSWERS_DEPTH) {
			return false;
		}
		foreach ($value as $item) {
			if (is_array($item) && !$this->checkDepth($item, $depth + 1)) {
				return false;
			}
		}

		return true;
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
