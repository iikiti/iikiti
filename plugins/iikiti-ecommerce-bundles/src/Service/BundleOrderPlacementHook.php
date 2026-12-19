<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\CartBundleSelection;
use iikiti\Extension\EcommerceBundles\Entity\OrderBundleSnapshot;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceBundles\Entity\UpsellOfferToken;
use iikiti\Extension\EcommerceCore\Contract\OrderPlacementHookInterface;
use iikiti\Extension\EcommerceCore\Event\StockAvailabilityChangedEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Hooks into StorefrontCheckoutController::placeOrder():
 * - inOrderTransaction(): reserves bundle components atomically (deadlock-free),
 *   writes OrderBundleSnapshot rows, deletes consumed CartBundleSelection rows,
 *   and marks accepted cart UpsellOfferTokens with createdOrderId.
 * - postCommitOrderPlaced(): dispatches collected StockAvailabilityChangedEvent
 *   transitions and the ecommerce.bundle.order_kitted async pipeline trigger.
 */
final class BundleOrderPlacementHook implements OrderPlacementHookInterface, ResetInterface
{
	/** @var array<int, list<array{siteId: int, variantId: int, previousAvailable: int, newAvailable: int, reason: string}>> */
	private array $pendingTransitions = [];

	/** @var array<int, list<array{bundleId: int, orderItemId: int, bundleQuantity: int}>> */
	private array $pendingKittedBundles = [];

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly BundleInventoryService $bundleInventoryService,
		private readonly ?EventDispatcherInterface $eventDispatcher = null,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->pendingTransitions = [];
		$this->pendingKittedBundles = [];
	}

	#[\Override]
	public function getPriority(): int
	{
		return 50;
	}

	#[\Override]
	public function inOrderTransaction(int $siteId, int $orderId, int $cartId, array $orderLineSnapshots): void
	{
		if ([] === $orderLineSnapshots) {
			return;
		}

		$variantIds = array_values(array_unique(array_map(
			static fn (array $line): int => $line['variantId'],
			$orderLineSnapshots,
		)));

		/** @var list<ProductBundle> $bundles */
		$bundles = $this->entityManager->getRepository(ProductBundle::class)->findBy([
			'siteId' => $siteId,
			'variantId' => $variantIds,
		]);
		$bundlesByVariant = [];
		foreach ($bundles as $bundle) {
			$bundlesByVariant[$bundle->getVariantId()] = $bundle;
		}

		if ([] !== $bundlesByVariant) {
			/** @var list<CartBundleSelection> $selections */
			$selections = $this->entityManager->getRepository(CartBundleSelection::class)->findBy([
				'siteId' => $siteId,
				'cartId' => $cartId,
			]);
			$selectionsByVariant = [];
			foreach ($selections as $sel) {
				$selectionsByVariant[$sel->getBundleVariantId()][] = $sel;
			}
			$consumedSelections = [];

			$componentRequirements = [];
			$snapshotSpecs = [];

			foreach ($orderLineSnapshots as $line) {
				$bundle = $bundlesByVariant[$line['variantId']] ?? null;
				if (null === $bundle || null === $bundle->getId()) {
					continue;
				}
				$bundleId = $bundle->getId();
				$qty = $line['quantity'];
				$resolvedComponents = [];

				if (ProductBundle::TYPE_MIX_AND_MATCH === $bundle->getBundleType()) {
					if (!isset($selectionsByVariant[$line['variantId']]) || [] === $selectionsByVariant[$line['variantId']]) {
						throw new \DomainException(sprintf('Missing bundle component selection for mix-and-match bundle variant #%d.', $line['variantId']));
					}
					$sel = array_shift($selectionsByVariant[$line['variantId']]);
					$consumedSelections[] = $sel;
					foreach ($sel->getSelectedComponents() as $sc) {
						$cvid = $sc['componentVariantId'];
						$perBundle = max(1, $sc['quantityPerBundle']);
						$totalQty = $perBundle * $qty;
						$componentRequirements[$cvid] = ($componentRequirements[$cvid] ?? 0) + $totalQty;
						$resolvedComponents[] = [
							'componentVariantId' => $cvid,
							'quantityPerBundle' => $perBundle,
							'totalQuantity' => $totalQty,
							'slotId' => $sc['slotId'],
						];
					}
				} else {
					/** @var list<BundleComponent> $components */
					$components = $this->entityManager->getRepository(BundleComponent::class)->findBy([
						'bundleId' => $bundleId,
						'siteId' => $siteId,
					]);
					foreach ($components as $comp) {
						$cvid = $comp->getComponentVariantId();
						$perBundle = $comp->getQuantity();
						$totalQty = $perBundle * $qty;
						$componentRequirements[$cvid] = ($componentRequirements[$cvid] ?? 0) + $totalQty;
						$resolvedComponents[] = [
							'componentVariantId' => $cvid,
							'quantityPerBundle' => $perBundle,
							'totalQuantity' => $totalQty,
							'slotId' => $comp->getSlotId(),
						];
					}
				}

				if ([] !== $resolvedComponents) {
					$snapshotSpecs[] = [
						'orderItemId' => $line['orderItemId'],
						'bundleId' => $bundleId,
						'bundleVariantId' => $line['variantId'],
						'bundleQuantity' => $qty,
						'components' => $resolvedComponents,
					];
				}
			}

			if ([] !== $snapshotSpecs) {
				$reserved = $this->bundleInventoryService->reserveComponentsInTransaction(
					$siteId,
					$orderId,
					$componentRequirements,
				);

				$kitted = [];
				foreach ($snapshotSpecs as $spec) {
					$componentsWithAllocs = [];
					foreach ($spec['components'] as $c) {
						$c['allocations'] = $reserved['byVariant'][$c['componentVariantId']] ?? [];
						$componentsWithAllocs[] = $c;
					}
					$this->entityManager->persist(new OrderBundleSnapshot(
						siteId: $siteId,
						orderId: $orderId,
						orderItemId: $spec['orderItemId'],
						bundleId: $spec['bundleId'],
						bundleVariantId: $spec['bundleVariantId'],
						bundleQuantity: $spec['bundleQuantity'],
						components: $componentsWithAllocs,
						inventoryState: OrderBundleSnapshot::STATE_RESERVED,
					));
					$kitted[] = [
						'bundleId' => $spec['bundleId'],
						'orderItemId' => $spec['orderItemId'],
						'bundleQuantity' => $spec['bundleQuantity'],
					];
				}

				$this->pendingTransitions[$orderId] = $reserved['transitions'];
				$this->pendingKittedBundles[$orderId] = $kitted;
			}

			// Delete consumed CartBundleSelection rows for this cart.
			foreach ($consumedSelections as $consumed) {
				$this->entityManager->remove($consumed);
			}
			foreach ($selectionsByVariant as $remainingList) {
				foreach ($remainingList as $remainingSel) {
					$this->entityManager->remove($remainingSel);
				}
			}
		}

		$orderedVariantIds = array_fill_keys($variantIds, true);
		/** @var list<UpsellOfferToken> $tokens */
		$tokens = $this->entityManager->getRepository(UpsellOfferToken::class)->findBy([
			'siteId' => $siteId,
			'cartId' => $cartId,
		]);
		$now = new \DateTimeImmutable();
		foreach ($tokens as $token) {
			if (
				null !== $token->getAcceptedAt() &&
				null === $token->getCreatedOrderId() &&
				!$token->isExpired($now) &&
				isset($orderedVariantIds[$token->getTargetVariantId()])
			) {
				$token->setCreatedOrderId($orderId);
			}
		}

		$this->entityManager->flush();
	}

	#[\Override]
	public function postCommitOrderPlaced(int $siteId, int $orderId, int $cartId): void
	{
		$transitions = $this->pendingTransitions[$orderId] ?? [];
		unset($this->pendingTransitions[$orderId]);

		foreach ($transitions as $t) {
			$this->eventDispatcher?->dispatch(new StockAvailabilityChangedEvent(
				siteId: $t['siteId'],
				variantId: $t['variantId'],
				previousAvailable: $t['previousAvailable'],
				newAvailable: $t['newAvailable'],
				reason: $t['reason'],
			));
		}

		$kitted = $this->pendingKittedBundles[$orderId] ?? [];
		unset($this->pendingKittedBundles[$orderId]);

		if ([] !== $kitted && null !== $this->pipelineDispatcher) {
			foreach ($kitted as $item) {
				$this->pipelineDispatcher->dispatch(
					siteId: $siteId,
					triggerKey: 'ecommerce.bundle.order_kitted',
					triggerPayload: [
						'site_id' => $siteId,
						'order_id' => $orderId,
						'order_item_id' => $item['orderItemId'],
						'bundle_id' => $item['bundleId'],
						'bundle_quantity' => $item['bundleQuantity'],
					],
				);
			}
		}
	}
}
