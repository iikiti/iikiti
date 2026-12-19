<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis\Pos;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\BusinessLocations\Entity\BusinessLocation;
use iikiti\Extension\BusinessLocations\Repository\BusinessLocationRepository;
use iikiti\Extension\EcommerceBopis\Entity\PosSession;
use iikiti\Extension\EcommerceBopis\Entity\PosTerminal;
use iikiti\Extension\EcommerceBopis\Entity\PosTerminalCheckout;
use iikiti\Extension\EcommerceBopis\Event\PosOrderCompletedEvent;
use iikiti\Extension\EcommerceBopis\Mail\BopisEmailSenderProvider;
use iikiti\Extension\EcommerceBopis\Message\SendPickupEmailMessage;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Service\PriceableCartSnapshot;
use iikiti\Extension\EcommerceCore\Contract\PosTerminalDriverInterface;
use iikiti\Extension\EcommerceCore\Contract\PriceableLineItem;
use iikiti\Extension\EcommerceCore\Contract\PriceResolverInterface;
use iikiti\Extension\EcommerceCore\Contract\TaxCalculatorInterface;
use iikiti\Extension\EcommerceCore\Money\Money;
use iikiti\Extension\EcommerceCore\Repository\StoreSettingsRepository;
use iikiti\Extension\EcommerceInventory\Entity\StockReservation;
use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use iikiti\Extension\EcommercePayments\Service\PaymentService;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Orchestrates Tablet POS checkout:
 *   1. Reserves store-warehouse stock and creates Order + PaymentTransaction + PosTerminalCheckout in DB TX.
 *   2. Calls external terminal driver (Stripe/Square/Cash) OUTSIDE any DB lock.
 *   3. Idempotently finalizes on immediate response, status poll, or webhook via PESSIMISTIC_WRITE.
 */
final class PosCheckoutService
{
	/** @var array<string, PosTerminalDriverInterface> */
	private array $drivers = [];

	/** @var list<PriceResolverInterface> */
	private array $priceResolvers = [];

	/** @var list<TaxCalculatorInterface> */
	private array $taxCalculators = [];

	/**
	 * @param iterable<PosTerminalDriverInterface> $drivers
	 * @param iterable<PriceResolverInterface>     $priceResolvers
	 * @param iterable<TaxCalculatorInterface>     $taxCalculators
	 */
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly StoreSettingsRepository $settingsRepository,
		private readonly BusinessLocationRepository $locationRepository,
		private readonly InventoryReservationService $reservationService,
		private readonly PaymentService $paymentService,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
		private readonly EventDispatcherInterface $eventDispatcher,
		#[Target('ecommerce_order')]
		private readonly WorkflowInterface $orderWorkflow,
		#[AutowireIterator('iikiti.ecommerce.pos_terminal_driver')]
		iterable $drivers = [],
		#[AutowireIterator('iikiti.ecommerce.price_resolver')]
		iterable $priceResolvers = [],
		#[AutowireIterator('iikiti.ecommerce.tax_calculator')]
		iterable $taxCalculators = [],
	) {
		foreach ($drivers as $driver) {
			$this->drivers[$driver->getCode()] = $driver;
		}
		foreach ($priceResolvers as $resolver) {
			$this->priceResolvers[] = $resolver;
		}
		usort($this->priceResolvers, static fn (PriceResolverInterface $a, PriceResolverInterface $b): int => $b->getPriority() <=> $a->getPriority());
		foreach ($taxCalculators as $calc) {
			$this->taxCalculators[] = $calc;
		}
	}

	/**
	 * @return list<array{externalId: string, label: string, status: string, deviceType?: string}>
	 */
	public function discoverReaders(int $siteId, string $driverCode, ?string $locationFilter = null): array
	{
		$driver = $this->drivers[$driverCode] ?? null;
		if (null === $driver) {
			throw new \InvalidArgumentException(sprintf('Unknown POS terminal driver "%s".', $driverCode));
		}

		return $driver->listReaders($siteId, $locationFilter);
	}

	/**
	 * @param list<array{variantId: int, quantity: int}> $items
	 */
	public function initiateCheckout(
		int $siteId,
		int $sessionId,
		int $terminalId,
		array $items,
		string $idempotencyKey,
		?string $customerEmail = null,
		?int $cashTenderedMinor = null,
	): PosTerminalCheckout {
		if ([] === $items) {
			throw new \DomainException('POS cart cannot be empty.');
		}

		$session = $this->entityManager->find(PosSession::class, $sessionId);
		if (!$session instanceof PosSession || $session->getSiteId() !== $siteId || PosSession::STATUS_OPEN !== $session->getStatus()) {
			throw new \DomainException('An open POS session is required.');
		}

		$terminal = $this->entityManager->find(PosTerminal::class, $terminalId);
		if (!$terminal instanceof PosTerminal || $terminal->getSiteId() !== $siteId || PosTerminal::STATUS_ACTIVE !== $terminal->getStatus()) {
			throw new \DomainException('Selected POS terminal is not active.');
		}
		if ($terminal->getBusinessLocationId() !== $session->getBusinessLocationId()) {
			throw new \DomainException('Selected POS terminal does not belong to the session location.');
		}
		if (null !== $session->getTerminalId() && $session->getTerminalId() !== $terminalId) {
			throw new \DomainException('Selected POS terminal does not match the terminal bound to this session.');
		}

		$driver = $this->drivers[$terminal->getDriverCode()] ?? null;
		if (null === $driver) {
			throw new \DomainException(sprintf('Terminal driver "%s" is not available.', $terminal->getDriverCode()));
		}

		$existing = $this->entityManager->getRepository(PosTerminalCheckout::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => trim($idempotencyKey),
		]);
		if ($existing instanceof PosTerminalCheckout) {
			return $existing;
		}

		$tenderType = 'cash' === $terminal->getDriverCode() ? PosTerminalCheckout::TENDER_CASH : PosTerminalCheckout::TENDER_CARD_PRESENT;
		$safeEmail = null !== $customerEmail && '' !== trim($customerEmail) && false !== filter_var(trim($customerEmail), FILTER_VALIDATE_EMAIL) ?
			strtolower(trim($customerEmail)) :
			'walkin@pos.local';

		// Step 1: Reserve stock and persist pending records inside DB transaction.
		try {
			/** @var array{checkout: PosTerminalCheckout, orderNumber: string, amount: Money} $prepared */
			$prepared = $this->entityManager->wrapInTransaction(function () use (
				$siteId,
				$session,
				$terminal,
				$items,
				$idempotencyKey,
				$tenderType,
				$safeEmail,
			): array {
				$conn = $this->entityManager->getConnection();
				$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

				$settings = $this->settingsRepository->getOrCreateForSite($siteId);
				if (null !== $settings->getId()) {
					$this->entityManager->lock($settings, LockMode::PESSIMISTIC_WRITE);
					$this->entityManager->refresh($settings);
				}
				$currency = $settings->getBaseCurrency();

				// Aggregate duplicate variant IDs and sort ascending to prevent advisory-lock deadlocks.
				$quantitiesByVariant = [];
				foreach ($items as $item) {
					$vid = (int) ($item['variantId'] ?? 0);
					$qty = (int) ($item['quantity'] ?? 0);
					if ($vid <= 0 || $qty <= 0) {
						throw new \DomainException('One or more POS items are unavailable.');
					}
					$quantitiesByVariant[$vid] = ($quantitiesByVariant[$vid] ?? 0) + $qty;
				}
				ksort($quantitiesByVariant, SORT_NUMERIC);

				$variantIds = array_keys($quantitiesByVariant);
				$variantRows = $conn->fetchAllAssociative(
					sprintf('SELECT id, product_id, sku, price_minor FROM %s.ecommerce_product_variants WHERE id IN (:ids) AND site_id = :siteId AND enabled = TRUE', $qSchema),
					['ids' => $variantIds, 'siteId' => $siteId],
					['ids' => ArrayParameterType::INTEGER],
				);
				$variantsById = [];
				foreach ($variantRows as $row) {
					$variantsById[(int) $row['id']] = $row;
				}

				$subtotalMinor = 0;
				$snapshots = [];
				$priceableItems = [];
				foreach ($quantitiesByVariant as $vid => $qty) {
					if (!isset($variantsById[$vid])) {
						throw new \DomainException('One or more POS items are unavailable.');
					}
					$unitMinor = (int) ($variantsById[$vid]['price_minor'] ?? 0);
					foreach ($this->priceResolvers as $resolver) {
						$resolved = $resolver->resolveUnitPrice($siteId, $vid, $qty, $currency, []);
						if (null !== $resolved) {
							$unitMinor = $resolved->amountMinor;
							break;
						}
					}
					$unitMinor = max(0, $unitMinor);
					$lineTotal = $unitMinor * $qty;
					$subtotalMinor += $lineTotal;
					$sku = is_string($variantsById[$vid]['sku'] ?? null) ? $variantsById[$vid]['sku'] : 'SKU-'.$vid;
					$snapshots[] = [
						'variantId' => $vid,
						'sku' => $sku,
						'quantity' => $qty,
						'unitPriceMinor' => $unitMinor,
						'totalMinor' => $lineTotal,
					];
					$priceableItems[] = new PriceableLineItem(
						productId: (int) ($variantsById[$vid]['product_id'] ?? 0),
						variantId: $vid,
						sku: $sku,
						quantity: $qty,
						unitPrice: Money::ofMinor($unitMinor, $currency),
						lineTotal: Money::ofMinor($lineTotal, $currency),
					);
				}

				// Compute store-location sales tax when tax calculators and location address are available.
				$taxMinor = 0;
				if ([] !== $this->taxCalculators) {
					$location = $this->locationRepository->find($session->getBusinessLocationId());
					$address = $location instanceof BusinessLocation ? $location->getAddress() : [];
					$country = isset($address['addressCountry']) && is_string($address['addressCountry']) ? strtoupper(trim($address['addressCountry'])) : '';
					if ('' !== $country) {
						$dest = ['country' => $country];
						if (isset($address['addressRegion']) && is_string($address['addressRegion']) && '' !== trim($address['addressRegion'])) {
							$dest['state'] = trim($address['addressRegion']);
						}
						if (isset($address['postalCode']) && is_string($address['postalCode']) && '' !== trim($address['postalCode'])) {
							$dest['postalCode'] = trim($address['postalCode']);
						}
						$snapshot = new PriceableCartSnapshot(
							siteId: $siteId,
							currencyCode: $currency,
							userId: null,
							customerGroupIds: [],
							items: $priceableItems,
							subtotal: Money::ofMinor($subtotalMinor, $currency),
							shippingTotal: Money::zero($currency),
							appliedCouponCode: null,
						);
						$taxMoney = $this->taxCalculators[0]->calculate($snapshot, $dest, Money::zero($currency), $settings->isTaxInclusive());
						$taxMinor = max(0, $taxMoney->amountMinor);
					}
				}

				$totalMinor = $settings->isTaxInclusive() ? $subtotalMinor : ($subtotalMinor + $taxMinor);
				$seq = $settings->getNextOrderSequence();
				$settings->setNextOrderSequence($seq + 1);
				$orderNumber = $settings->getOrderNumberPrefix().$seq;

				$amount = Money::ofMinor($totalMinor, $currency);
				$order = new Order($siteId, $orderNumber, $safeEmail, $amount, null);
				$order->setFulfillmentMode('pos');
				$order->setSalesChannel('pos');
				$order->setPickupLocationId($session->getBusinessLocationId());
				$this->entityManager->persist($order);
				$this->entityManager->flush();

				$orderId = (int) $order->getId();
				foreach ($snapshots as $snap) {
					$conn->executeStatement(
						sprintf('INSERT INTO %s.ecommerce_order_items (order_id, variant_id, sku, title, quantity, unit_price_minor, total_minor) VALUES (:orderId, :variantId, :sku, :title, :quantity, :unitPriceMinor, :totalMinor)', $qSchema),
						[
							'orderId' => $orderId,
							'variantId' => $snap['variantId'],
							'sku' => $snap['sku'],
							'title' => $snap['sku'],
							'quantity' => $snap['quantity'],
							'unitPriceMinor' => $snap['unitPriceMinor'],
							'totalMinor' => $snap['totalMinor'],
						],
					);
					$this->reservationService->reserveAtWarehouse(
						siteId: $siteId,
						warehouseId: $session->getWarehouseId(),
						variantId: $snap['variantId'],
						quantity: $snap['quantity'],
						ownerType: 'pos_checkout',
						ownerId: $orderId,
						ttlSeconds: 900,
					);
				}
				if ($taxMinor > 0) {
					$conn->executeStatement(
						sprintf('INSERT INTO %s.ecommerce_order_adjustments (order_id, type, label, amount_minor) VALUES (:orderId, :type, :label, :amountMinor)', $qSchema),
						[
							'orderId' => $orderId,
							'type' => 'tax',
							'label' => 'Tax',
							'amountMinor' => $taxMinor,
						],
					);
				}

				if ($this->orderWorkflow->can($order, 'submit_checkout')) {
					$this->orderWorkflow->apply($order, 'submit_checkout');
				}

				$paymentTx = new PaymentTransaction(
					siteId: $siteId,
					orderId: $orderId,
					gatewayCode: $terminal->getDriverCode(),
					idempotencyKey: $idempotencyKey,
					amount: $amount,
				);
				$this->entityManager->persist($paymentTx);
				$this->entityManager->flush();

				$checkout = new PosTerminalCheckout(
					siteId: $siteId,
					posSessionId: (int) $session->getId(),
					terminalId: (int) $terminal->getId(),
					driverCode: $terminal->getDriverCode(),
					idempotencyKey: $idempotencyKey,
					amountMinor: $totalMinor,
					currencyCode: $currency,
					tenderType: $tenderType,
					orderId: $orderId,
					paymentTransactionId: $paymentTx->getId(),
				);
				$this->entityManager->persist($checkout);
				$this->entityManager->flush();

				return [
					'checkout' => $checkout,
					'orderNumber' => $orderNumber,
					'amount' => $amount,
				];
			});
		} catch (UniqueConstraintViolationException) {
			$concurrent = $this->entityManager->getRepository(PosTerminalCheckout::class)->findOneBy([
				'siteId' => $siteId,
				'idempotencyKey' => trim($idempotencyKey),
			]);
			if ($concurrent instanceof PosTerminalCheckout) {
				return $concurrent;
			}
			throw new \DomainException('Concurrent POS checkout conflict.');
		}

		/** @var PosTerminalCheckout $checkout */
		$checkout = $prepared['checkout'];

		// Step 2: Invoke external terminal API OUTSIDE the DB transaction / row locks.
		$metadata = [
			'order_number' => $prepared['orderNumber'],
			'pos_checkout_id' => (string) $checkout->getId(),
		];
		if (null !== $cashTenderedMinor) {
			$metadata['cash_tendered_minor'] = $cashTenderedMinor;
		}

		try {
			$result = $driver->initiatePayment(
				siteId: $siteId,
				externalTerminalId: $terminal->getExternalTerminalId() ?? 'cash_drawer',
				amount: $prepared['amount'],
				idempotencyKey: $idempotencyKey,
				metadata: $metadata,
			);
		} catch (\Throwable) {
			return $this->finalizeFailed($siteId, (int) $checkout->getId(), 'failed', 'Terminal payment initiation error.');
		}

		$checkoutId = (int) $checkout->getId();
		$checkout = $this->entityManager->wrapInTransaction(function () use ($checkoutId, $result, $tenderType, $cashTenderedMinor): PosTerminalCheckout {
			/** @var PosTerminalCheckout $locked */
			$locked = $this->entityManager->find(PosTerminalCheckout::class, $checkoutId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked->isTerminal()) {
				$locked->setExternalCheckoutId($result->externalCheckoutId);
				if (PosTerminalCheckout::TENDER_CASH === $tenderType && null !== $cashTenderedMinor) {
					$locked->setCashAmounts($cashTenderedMinor, $result->cashChangeMinor);
				}
				if ('in_progress' === $result->state || 'pending' === $result->state) {
					$locked->setState(PosTerminalCheckout::STATE_IN_PROGRESS);
				}
			}
			$this->entityManager->flush();

			return $locked;
		});

		if ($checkout->isTerminal()) {
			return $checkout;
		}
		if ('succeeded' === $result->state) {
			return $this->finalizeSucceeded($siteId, $checkoutId, $customerEmail);
		}
		if ('failed' === $result->state || 'cancelled' === $result->state) {
			return $this->finalizeFailed($siteId, $checkoutId, $result->state, $result->failureReason);
		}

		return $checkout;
	}

	public function pollStatus(int $siteId, int $checkoutId): PosTerminalCheckout
	{
		$checkout = $this->entityManager->find(PosTerminalCheckout::class, $checkoutId);
		if (!$checkout instanceof PosTerminalCheckout || $checkout->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('POS checkout not found.');
		}
		if ($checkout->isTerminal()) {
			return $checkout;
		}

		$driver = $this->drivers[$checkout->getDriverCode()] ?? null;
		$extId = $checkout->getExternalCheckoutId();
		if (null === $driver || null === $extId) {
			return $checkout;
		}

		$status = $driver->getPaymentStatus($siteId, $extId);
		if ('succeeded' === $status->state) {
			return $this->finalizeSucceeded($siteId, $checkoutId);
		}
		if ('failed' === $status->state || 'cancelled' === $status->state) {
			return $this->finalizeFailed($siteId, $checkoutId, $status->state, $status->failureReason);
		}

		return $checkout;
	}

	public function cancelCheckout(int $siteId, int $checkoutId): PosTerminalCheckout
	{
		$checkout = $this->entityManager->find(PosTerminalCheckout::class, $checkoutId);
		if (!$checkout instanceof PosTerminalCheckout || $checkout->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('POS checkout not found.');
		}
		if ($checkout->isTerminal()) {
			return $checkout;
		}

		$terminal = $this->entityManager->find(PosTerminal::class, $checkout->getTerminalId());
		$driver = $this->drivers[$checkout->getDriverCode()] ?? null;
		$extId = $checkout->getExternalCheckoutId();
		if (null !== $driver && null !== $extId) {
			$driver->cancelPayment($siteId, $terminal?->getExternalTerminalId() ?? '', $extId);
		}

		return $this->finalizeFailed($siteId, $checkoutId, 'cancelled', 'Cancelled by staff.');
	}

	public function finalizeByExternalReference(int $siteId, string $externalCheckoutId, string $state, ?string $reason = null): void
	{
		$checkout = $this->entityManager->getRepository(PosTerminalCheckout::class)->findOneBy([
			'siteId' => $siteId,
			'externalCheckoutId' => $externalCheckoutId,
		]);
		if (!$checkout instanceof PosTerminalCheckout || $checkout->isTerminal()) {
			return;
		}

		if ('succeeded' === $state) {
			$this->finalizeSucceeded($siteId, (int) $checkout->getId());
		} elseif ('failed' === $state || 'cancelled' === $state) {
			$this->finalizeFailed($siteId, (int) $checkout->getId(), $state, $reason);
		}
	}

	private function finalizeSucceeded(int $siteId, int $checkoutId, ?string $receiptEmail = null): PosTerminalCheckout
	{
		$orderNumber = '';
		$businessLocationId = 0;
		$sessionId = 0;
		$orderCustomerEmail = null;

		/** @var PosTerminalCheckout $checkout */
		$checkout = $this->entityManager->wrapInTransaction(function () use ($siteId, $checkoutId, &$orderNumber, &$businessLocationId, &$sessionId, &$orderCustomerEmail): PosTerminalCheckout {
			$locked = $this->entityManager->find(PosTerminalCheckout::class, $checkoutId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PosTerminalCheckout || $locked->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException('POS checkout not found.');
			}
			if ($locked->isTerminal()) {
				return $locked;
			}

			$locked->setState(PosTerminalCheckout::STATE_SUCCEEDED);
			$sessionId = $locked->getPosSessionId();

			if (null !== $locked->getOrderId()) {
				/** @var list<StockReservation> $reservations */
				$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
					'siteId' => $siteId,
					'ownerType' => 'pos_checkout',
					'ownerId' => $locked->getOrderId(),
					'status' => StockReservation::STATUS_ACTIVE,
				]);
				foreach ($reservations as $reservation) {
					$this->reservationService->commitReservation($reservation, 'pos_sold', 'pos_checkout', $locked->getOrderId());
				}

				$order = $this->entityManager->find(Order::class, $locked->getOrderId(), LockMode::PESSIMISTIC_WRITE);
				if ($order instanceof Order) {
					$orderNumber = $order->getOrderNumber();
					$orderCustomerEmail = $order->getCustomerEmail();
					$businessLocationId = (int) ($order->getPickupLocationId() ?? 0);
					if ($this->orderWorkflow->can($order, 'confirm_payment')) {
						$this->orderWorkflow->apply($order, 'confirm_payment');
					}
					if ($this->orderWorkflow->can($order, 'complete_direct')) {
						$this->orderWorkflow->apply($order, 'complete_direct');
					}
				}
			}

			if (null !== $locked->getPaymentTransactionId()) {
				$tx = $this->entityManager->find(PaymentTransaction::class, $locked->getPaymentTransactionId(), LockMode::PESSIMISTIC_WRITE);
				if ($tx instanceof PaymentTransaction) {
					$tx->setGatewayReference($locked->getExternalCheckoutId());
					if (PaymentTransaction::STATE_PENDING === $tx->getState()) {
						$this->paymentService->transition($tx, 'authorize', $locked->getExternalCheckoutId());
					}
					if (PaymentTransaction::STATE_AUTHORIZED === $tx->getState()) {
						$this->paymentService->transition($tx, 'capture', $locked->getExternalCheckoutId());
					}
				}
			}

			if (PosTerminalCheckout::TENDER_CASH === $locked->getTenderType()) {
				$session = $this->entityManager->find(PosSession::class, $locked->getPosSessionId(), LockMode::PESSIMISTIC_WRITE);
				if ($session instanceof PosSession) {
					$session->addExpectedCashMinor($locked->getAmountMinor());
				}
			}

			$this->entityManager->flush();

			return $locked;
		});

		if ('' !== $orderNumber) {
			$this->auditRecorder->record(
				summary: sprintf('Completed POS order %s (%s)', $orderNumber, $checkout->getTenderType()),
				action: 'ecom_pos_order_completed',
				objectType: 'ecommerce_orders',
				objectId: $checkout->getOrderId(),
				siteId: $siteId,
			);

			$this->eventDispatcher->dispatch(new PosOrderCompletedEvent(
				siteId: $siteId,
				orderId: (int) $checkout->getOrderId(),
				orderNumber: $orderNumber,
				businessLocationId: $businessLocationId,
				posSessionId: $sessionId,
				tenderType: $checkout->getTenderType(),
				amountMinor: $checkout->getAmountMinor(),
				currencyCode: $checkout->getCurrencyCode(),
			));

			$effectiveEmail = $receiptEmail ?? $orderCustomerEmail;
			if (
				null !== $effectiveEmail &&
				'walkin@pos.local' !== strtolower(trim($effectiveEmail)) &&
				false !== filter_var(trim($effectiveEmail), FILTER_VALIDATE_EMAIL)
			) {
				$this->messageBus->dispatch(new SendPickupEmailMessage(
					siteId: $siteId,
					senderKey: BopisEmailSenderProvider::POS_RECEIPT,
					recipientEmail: strtolower(trim($effectiveEmail)),
					context: [
						'order_number' => $orderNumber,
						'total_formatted' => sprintf('%s %.2f', $checkout->getCurrencyCode(), $checkout->getAmountMinor() / 100),
					],
				));
			}
		}

		return $checkout;
	}

	private function finalizeFailed(int $siteId, int $checkoutId, string $targetState, ?string $reason = null): PosTerminalCheckout
	{
		/** @var PosTerminalCheckout $checkout */
		$checkout = $this->entityManager->wrapInTransaction(function () use ($siteId, $checkoutId, $targetState, $reason): PosTerminalCheckout {
			$locked = $this->entityManager->find(PosTerminalCheckout::class, $checkoutId, LockMode::PESSIMISTIC_WRITE);
			if (!$locked instanceof PosTerminalCheckout || $locked->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException('POS checkout not found.');
			}
			if ($locked->isTerminal()) {
				return $locked;
			}

			$locked->setState('cancelled' === $targetState ? PosTerminalCheckout::STATE_CANCELLED : PosTerminalCheckout::STATE_FAILED);
			$locked->setFailureReason($reason);

			if (null !== $locked->getOrderId()) {
				/** @var list<StockReservation> $reservations */
				$reservations = $this->entityManager->getRepository(StockReservation::class)->findBy([
					'siteId' => $siteId,
					'ownerType' => 'pos_checkout',
					'ownerId' => $locked->getOrderId(),
					'status' => StockReservation::STATUS_ACTIVE,
				]);
				foreach ($reservations as $reservation) {
					$this->reservationService->release($reservation, 'pos_'.$targetState);
				}

				$order = $this->entityManager->find(Order::class, $locked->getOrderId(), LockMode::PESSIMISTIC_WRITE);
				if ($order instanceof Order && $this->orderWorkflow->can($order, 'cancel')) {
					$this->orderWorkflow->apply($order, 'cancel');
				}
			}

			if (null !== $locked->getPaymentTransactionId()) {
				$tx = $this->entityManager->find(PaymentTransaction::class, $locked->getPaymentTransactionId(), LockMode::PESSIMISTIC_WRITE);
				if ($tx instanceof PaymentTransaction) {
					// ecommerce_payment workflow only allows 'void' from authorized; use 'fail' from pending.
					if (PaymentTransaction::STATE_AUTHORIZED === $tx->getState()) {
						$this->paymentService->transition($tx, 'void', $locked->getExternalCheckoutId());
					} elseif (PaymentTransaction::STATE_PENDING === $tx->getState()) {
						$this->paymentService->transition($tx, 'fail', $locked->getExternalCheckoutId());
					}
				}
			}

			$this->entityManager->flush();

			return $locked;
		});

		return $checkout;
	}
}
