<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\EcommerceBopis\Entity\BopisLocationConfig;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use iikiti\Extension\EcommerceBopis\Mail\BopisEmailSenderProvider;
use iikiti\Extension\EcommerceBopis\Message\SendPickupEmailMessage;
use iikiti\Extension\EcommerceCore\Contract\FulfillmentOptionProviderInterface;
use iikiti\Extension\EcommerceCore\Contract\FulfillmentQuoteResult;
use iikiti\Extension\EcommerceCore\Contract\OrderFulfillmentProcessorInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableCartInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Schedule\StoreHoursEvaluator;
use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Integrates Click-and-Collect (BOPIS) into checkout via core Fulfillment SPI contracts.
 */
final class BopisFulfillmentProvider implements FulfillmentOptionProviderInterface, OrderFulfillmentProcessorInterface, ResetInterface
{
	/** @var array<string, SendPickupEmailMessage> */
	private array $pendingConfirmations = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BusinessLocationRepository $locationRepository,
		private readonly BopisAvailabilityService $availabilityService,
		private readonly BopisScheduleResolver $scheduleResolver,
		private readonly StoreHoursEvaluator $hoursEvaluator,
		private readonly InventoryReservationService $reservationService,
		private readonly ?MessageBusInterface $messageBus = null,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret = '',
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->pendingConfirmations = [];
	}

	#[\Override]
	public function getMode(): string
	{
		return 'pickup';
	}

	#[\Override]
	public function supportsMode(string $mode): bool
	{
		return 'pickup' === $mode;
	}

	#[\Override]
	public function getOptions(int $siteId, PriceableCartInterface $cart, array $context): array
	{
		$items = [];
		foreach ($cart->getPriceableItems() as $item) {
			$items[] = [
				'variantId' => $item->getVariantId(),
				'quantity' => $item->getQuantity(),
			];
		}

		$locations = $this->availabilityService->getAvailableLocations($siteId, $items);

		return [
			'available' => [] !== $locations,
			'locations' => $locations,
		];
	}

	#[\Override]
	public function resolveQuoteAndTaxDestination(int $siteId, PriceableCartInterface $cart, array $selection): FulfillmentQuoteResult
	{
		$locationId = isset($selection['pickupLocationId']) && is_numeric($selection['pickupLocationId']) ?
			(int) $selection['pickupLocationId'] :
			0;
		if ($locationId <= 0) {
			throw new \DomainException('A pickup location must be selected for in-store pickup.');
		}

		$windowStart = $selection['pickupWindowStart'] ?? null;
		$windowEnd = $selection['pickupWindowEnd'] ?? null;
		if (!$windowStart instanceof \DateTimeImmutable || !$windowEnd instanceof \DateTimeImmutable || $windowEnd <= $windowStart) {
			throw new \DomainException('A valid pickup window must be selected.');
		}

		[$config, $location] = $this->loadValidatedLocation($siteId, $locationId);
		$address = $location->getAddress();
		$country = isset($address['addressCountry']) && is_string($address['addressCountry']) ?
			strtoupper(trim($address['addressCountry'])) :
			'';
		if ('' === $country) {
			throw new \DomainException('Selected pickup location is missing a country address for tax calculation.');
		}

		$this->assertValidAlignedPickupWindow($siteId, $config, $location, $windowStart, $windowEnd);

		$taxDest = ['country' => $country];
		if (isset($address['addressRegion']) && is_string($address['addressRegion']) && '' !== trim($address['addressRegion'])) {
			$taxDest['state'] = trim($address['addressRegion']);
		}
		if (isset($address['postalCode']) && is_string($address['postalCode']) && '' !== trim($address['postalCode'])) {
			$taxDest['postalCode'] = trim($address['postalCode']);
		}

		return new FulfillmentQuoteResult(
			fulfillmentFee: Money::ofMinor($config->getPickupFeeMinor(), $cart->getCurrencyCode()),
			taxDestination: $taxDest,
			label: 'In-Store Pickup: '.$location->getLocationName(),
			metadata: [
				'businessLocationId' => $locationId,
				'warehouseId' => $config->getWarehouseId(),
			],
		);
	}

	#[\Override]
	public function processInTransaction(
		int $siteId,
		int $orderId,
		string $orderNumber,
		PriceableCartInterface $cart,
		array $selection,
		array $customerContext,
	): void {
		$locationId = (int) ($selection['pickupLocationId'] ?? 0);
		$windowStart = $selection['pickupWindowStart'] ?? null;
		$windowEnd = $selection['pickupWindowEnd'] ?? null;
		if ($locationId <= 0 || !$windowStart instanceof \DateTimeImmutable || !$windowEnd instanceof \DateTimeImmutable) {
			throw new \DomainException('Invalid pickup selection.');
		}

		[$config, $location] = $this->loadValidatedLocation($siteId, $locationId);
		$this->assertValidAlignedPickupWindow($siteId, $config, $location, $windowStart, $windowEnd);
		$warehouseId = (int) $config->getWarehouseId();

		// Serialize concurrent bookings for the same location & aligned slot.
		$conn = $this->entityManager->getConnection();
		$lockKey = sprintf('bopis_slot:%d:%d:%d', $siteId, $locationId, $windowStart->getTimestamp());
		$conn->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => $lockKey],
		);

		$maxPerSlot = $config->getMaxOrdersPerSlot();
		if (null !== $maxPerSlot) {
			$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
			$bookedCount = (int) $conn->fetchOne(
				sprintf(
					"SELECT COUNT(*) FROM %s.ecommerce_bopis_pickups
					 WHERE site_id = :siteId
					   AND business_location_id = :locId
					   AND pickup_window_start = :windowStart
					   AND state IN ('pending', 'preparing', 'ready_for_pickup')",
					$qSchema,
				),
				[
					'siteId' => $siteId,
					'locId' => $locationId,
					'windowStart' => $windowStart->format('Y-m-d H:i:sP'),
				],
			);
			if ($bookedCount >= $maxPerSlot) {
				throw new \DomainException('Selected pickup time slot is full. Please choose another window.');
			}
		}

		// Reserve stock at the store warehouse until pickup window end + hold period.
		$reservationExpiry = $windowEnd->modify(sprintf('+%d days', $config->getPickupHoldDays()));
		foreach ($cart->getPriceableItems() as $item) {
			$this->reservationService->reserveAtWarehouse(
				siteId: $siteId,
				warehouseId: $warehouseId,
				variantId: $item->getVariantId(),
				quantity: $item->getQuantity(),
				ownerType: 'bopis_pickup',
				ownerId: $orderId,
				expiresAt: $reservationExpiry,
			);
		}

		$rawPickupCode = self::generatePickupCode();
		$codeHash = self::hashPickupCode($siteId, $orderId, $rawPickupCode, $this->appSecret);

		$pickupOrder = new PickupOrder(
			siteId: $siteId,
			orderId: $orderId,
			orderNumber: $orderNumber,
			businessLocationId: $locationId,
			warehouseId: $warehouseId,
			pickupWindowStart: $windowStart,
			pickupWindowEnd: $windowEnd,
			pickupCodeHash: $codeHash,
			pickupPersonEmail: (string) ($customerContext['email'] ?? ''),
			pickupPersonName: isset($selection['pickupPersonName']) && is_string($selection['pickupPersonName']) ? $selection['pickupPersonName'] : null,
		);
		$pickupOrder->setExpiresAt($reservationExpiry);
		$this->entityManager->persist($pickupOrder);
		$this->entityManager->flush();

		$recipient = $pickupOrder->getPickupPersonEmail();
		if ('' !== $recipient) {
			// Stage for postCommit() so rolled-back transactions never email pickup codes.
			$this->pendingConfirmations[$siteId.':'.$orderId] = new SendPickupEmailMessage(
				siteId: $siteId,
				senderKey: BopisEmailSenderProvider::PICKUP_CONFIRMED,
				recipientEmail: $recipient,
				context: [
					'order_number' => $orderNumber,
					'pickup_code' => $rawPickupCode,
					'pickup_window_start' => $windowStart->format(\DateTimeInterface::ATOM),
					'pickup_window_end' => $windowEnd->format(\DateTimeInterface::ATOM),
				],
			);
		}
	}

	#[\Override]
	public function postCommit(int $siteId, int $orderId): void
	{
		$key = $siteId.':'.$orderId;
		$message = $this->pendingConfirmations[$key] ?? null;
		unset($this->pendingConfirmations[$key]);
		if (null !== $message && null !== $this->messageBus) {
			$this->messageBus->dispatch($message);
		}
	}

	/**
	 * Generates an 8-character Crockford Base32 pickup verification code.
	 */
	public static function generatePickupCode(): string
	{
		$alphabet = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';
		$bytes = random_bytes(8);
		$code = '';
		for ($i = 0; $i < 8; ++$i) {
			$code .= $alphabet[ord($bytes[$i]) & 31];
		}

		return $code;
	}

	public static function normalizePickupCode(string $code): string
	{
		return strtoupper((string) preg_replace('/[^A-Z0-9]/i', '', trim($code)));
	}

	public static function hashPickupCode(int $siteId, int $orderId, string $code, string $secret): string
	{
		$normalized = self::normalizePickupCode($code);
		$context = sprintf('%d:%d:%s', $siteId, $orderId, $normalized);

		return '' !== $secret ? hash_hmac('sha256', $context, $secret) : hash('sha256', $context);
	}

	private function assertValidAlignedPickupWindow(
		int $siteId,
		BopisLocationConfig $config,
		BusinessLocation $location,
		\DateTimeImmutable $windowStart,
		\DateTimeImmutable $windowEnd,
	): void {
		$now = new \DateTimeImmutable();
		$earliest = $now->modify(sprintf('+%d minutes', $config->getPrepLeadTimeMinutes()));
		$latest = $now->modify(sprintf('+%d days', $config->getMaxAdvanceDays()));

		if ($windowStart < $earliest) {
			throw new \DomainException('Selected pickup window violates the minimum preparation lead time.');
		}
		if ($windowEnd > $latest) {
			throw new \DomainException('Selected pickup window exceeds the maximum advance booking window.');
		}

		$expectedDurationSec = $config->getPickupSlotDurationMinutes() * 60;
		if (($windowEnd->getTimestamp() - $windowStart->getTimestamp()) !== $expectedDurationSec) {
			throw new \DomainException('Selected pickup window duration does not match the location slot size.');
		}

		$schedule = $this->scheduleResolver->resolveForLocation($siteId, $config, $location);
		$alignedSlots = $this->hoursEvaluator->generateSlots(
			$schedule,
			$windowStart->modify('-1 day'),
			$windowEnd->modify('+1 day'),
			$config->getPickupSlotDurationMinutes(),
		);
		$startTs = $windowStart->getTimestamp();
		$endTs = $windowEnd->getTimestamp();
		foreach ($alignedSlots as $slot) {
			if ($slot->start->getTimestamp() === $startTs && $slot->end->getTimestamp() === $endTs) {
				return;
			}
		}

		throw new \DomainException('Selected pickup window does not align to an available location pickup slot.');
	}

	/**
	 * @return array{0: BopisLocationConfig, 1: BusinessLocation}
	 */
	private function loadValidatedLocation(int $siteId, int $businessLocationId): array
	{
		$config = $this->entityManager->getRepository(BopisLocationConfig::class)->findOneBy([
			'siteId' => $siteId,
			'businessLocationId' => $businessLocationId,
			'pickupEnabled' => true,
		]);
		if (!$config instanceof BopisLocationConfig || null === $config->getWarehouseId()) {
			throw new \DomainException('Selected location does not support in-store pickup.');
		}

		$location = $this->locationRepository->find($businessLocationId);
		if (!$location instanceof BusinessLocation || (int) $location->getSiteId() !== $siteId) {
			throw new \DomainException('Selected pickup location was not found.');
		}

		return [$config, $location];
	}
}
