<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\Extension\EcommerceBundles\Entity\BundleComponent;
use iikiti\Extension\EcommerceBundles\Entity\BundleSlot;
use iikiti\Extension\EcommerceBundles\Entity\ProductBundle;
use iikiti\Extension\EcommerceCatalog\Entity\Product;
use iikiti\Extension\EcommerceCatalog\Entity\ProductVariant;

/**
 * CRUD helper for ProductBundle definitions, slots, and components.
 * Enforces a strict 1-level DAG: nested bundles (Product::KIND_BUNDLE)
 * are always rejected as component variants.
 */
final readonly class BundleService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private AuditRecorder $auditRecorder,
	) {
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	public function saveBundle(int $siteId, array $payload, ?ProductBundle $existing = null): ProductBundle
	{
		$productId = (int) ($payload['productId'] ?? $existing?->getProductId() ?? 0);
		$variantId = (int) ($payload['variantId'] ?? $existing?->getVariantId() ?? 0);
		$bundleType = (string) ($payload['bundleType'] ?? $existing?->getBundleType() ?? ProductBundle::TYPE_FIXED_KIT);
		$pricingMode = (string) ($payload['pricingMode'] ?? $existing?->getPricingMode() ?? ProductBundle::PRICING_FIXED_PRICE);

		if ($productId <= 0 || $variantId <= 0) {
			throw new \InvalidArgumentException('productId and variantId are required.');
		}

		$product = $this->entityManager->find(Product::class, $productId);
		if (!$product instanceof Product || (int) $product->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('Bundle product not found for this site.');
		}
		if (Product::KIND_BUNDLE !== $product->getProductKind()) {
			throw new \InvalidArgumentException(sprintf('Product #%d must have productKind "%s".', $productId, Product::KIND_BUNDLE));
		}

		$variant = $this->entityManager->find(ProductVariant::class, $variantId);
		if (!$variant instanceof ProductVariant || $variant->getSiteId() !== $siteId || $variant->getProductId() !== $productId) {
			throw new \InvalidArgumentException('Bundle variant not found or does not belong to the given product.');
		}

		/** @var list<array<string, mixed>> $slotsInput */
		$slotsInput = is_array($payload['slots'] ?? null) ? array_values($payload['slots']) : [];
		/** @var list<array<string, mixed>> $componentsInput */
		$componentsInput = is_array($payload['components'] ?? null) ? array_values($payload['components']) : [];

		$this->assertNoNestedBundles($siteId, $variantId, $componentsInput);

		$bundle = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$productId,
			$variantId,
			$bundleType,
			$pricingMode,
			$payload,
			$existing,
			$slotsInput,
			$componentsInput,
		): ProductBundle {
			if (null === $existing) {
				$duplicate = $this->entityManager->getRepository(ProductBundle::class)->findOneBy([
					'siteId' => $siteId,
					'variantId' => $variantId,
				]);
				if (null !== $duplicate) {
					throw new \DomainException(sprintf('A bundle already exists for variant #%d.', $variantId));
				}
				$bundle = new ProductBundle($siteId, $productId, $variantId, $bundleType, $pricingMode);
				$this->entityManager->persist($bundle);
			} else {
				$bundle = $existing;
				$bundle->setBundleType($bundleType);
				$bundle->setPricingMode($pricingMode);
			}

			if (array_key_exists('discountBps', $payload)) {
				$bundle->setDiscountBps((int) $payload['discountBps']);
			}
			if (array_key_exists('discountMinor', $payload)) {
				$bundle->setDiscountMinor((int) $payload['discountMinor']);
			}
			if (array_key_exists('minTotalItems', $payload)) {
				$bundle->setMinTotalItems(null !== $payload['minTotalItems'] ? (int) $payload['minTotalItems'] : null);
			}
			if (array_key_exists('maxTotalItems', $payload)) {
				$bundle->setMaxTotalItems(null !== $payload['maxTotalItems'] ? (int) $payload['maxTotalItems'] : null);
			}
			if (array_key_exists('enabled', $payload)) {
				$bundle->setEnabled((bool) $payload['enabled']);
			}

			$this->entityManager->flush();
			$bundleId = (int) $bundle->getId();

			if (array_key_exists('slots', $payload) || array_key_exists('components', $payload)) {
				/** @var list<BundleComponent> $oldComponents */
				$oldComponents = $this->entityManager->getRepository(BundleComponent::class)->findBy(['bundleId' => $bundleId]);
				foreach ($oldComponents as $oc) {
					$this->entityManager->remove($oc);
				}
				/** @var list<BundleSlot> $oldSlots */
				$oldSlots = $this->entityManager->getRepository(BundleSlot::class)->findBy(['bundleId' => $bundleId]);
				foreach ($oldSlots as $os) {
					$this->entityManager->remove($os);
				}
				$this->entityManager->flush();

				$slotIdMap = [];
				foreach ($slotsInput as $idx => $slotData) {
					$title = (string) ($slotData['title'] ?? sprintf('Choice %d', $idx + 1));
					$slot = new BundleSlot(
						siteId: $siteId,
						bundleId: $bundleId,
						title: $title,
						position: (int) ($slotData['position'] ?? $idx),
						minSelect: (int) ($slotData['minSelect'] ?? 1),
						maxSelect: (int) ($slotData['maxSelect'] ?? 1),
						required: (bool) ($slotData['required'] ?? true),
					);
					$this->entityManager->persist($slot);
					$this->entityManager->flush();
					$key = isset($slotData['tempKey']) ? (string) $slotData['tempKey'] : (string) $idx;
					$slotIdMap[$key] = (int) $slot->getId();
					if (isset($slotData['id'])) {
						$slotIdMap[(string) $slotData['id']] = (int) $slot->getId();
					}
				}

				foreach ($componentsInput as $idx => $compData) {
					$compVariantId = (int) ($compData['componentVariantId'] ?? 0);
					if ($compVariantId <= 0) {
						continue;
					}
					$resolvedSlotId = null;
					if (isset($compData['slotKey']) && isset($slotIdMap[(string) $compData['slotKey']])) {
						$resolvedSlotId = $slotIdMap[(string) $compData['slotKey']];
					} elseif (isset($compData['slotId']) && isset($slotIdMap[(string) $compData['slotId']])) {
						$resolvedSlotId = $slotIdMap[(string) $compData['slotId']];
					}

					$comp = new BundleComponent(
						siteId: $siteId,
						bundleId: $bundleId,
						componentVariantId: $compVariantId,
						quantity: max(1, (int) ($compData['quantity'] ?? 1)),
						slotId: $resolvedSlotId,
						defaultSelected: (bool) ($compData['defaultSelected'] ?? false),
						priceOverrideMinor: isset($compData['priceOverrideMinor']) ? (int) $compData['priceOverrideMinor'] : null,
						position: (int) ($compData['position'] ?? $idx),
					);
					$this->entityManager->persist($comp);
				}

				$this->entityManager->flush();
			}

			return $bundle;
		});

		$this->auditRecorder->record(
			summary: sprintf('Saved product bundle #%d (%s) for variant #%d', (int) $bundle->getId(), $bundle->getBundleType(), $bundle->getVariantId()),
			action: 'ecom_bundle_saved',
			objectType: 'ecommerce_bundles',
			objectId: $bundle->getId(),
			details: [
				'bundle_type' => $bundle->getBundleType(),
				'pricing_mode' => $bundle->getPricingMode(),
				'variant_id' => $bundle->getVariantId(),
				'enabled' => $bundle->isEnabled(),
			],
			siteId: $siteId,
		);

		return $bundle;
	}

	public function deleteBundle(int $siteId, ProductBundle $bundle): void
	{
		if ($bundle->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException('Bundle does not belong to this site.');
		}
		$bundleId = $bundle->getId();
		$this->entityManager->remove($bundle);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted product bundle #%d', (int) $bundleId),
			action: 'ecom_bundle_deleted',
			objectType: 'ecommerce_bundles',
			objectId: $bundleId,
			siteId: $siteId,
		);
	}

	/**
	 * @return array{bundle: ProductBundle, slots: list<BundleSlot>, components: list<BundleComponent>}
	 */
	public function loadHydrated(ProductBundle $bundle): array
	{
		$bundleId = (int) $bundle->getId();
		/** @var list<BundleSlot> $slots */
		$slots = $this->entityManager->getRepository(BundleSlot::class)->findBy(
			['bundleId' => $bundleId],
			['position' => 'ASC', 'id' => 'ASC'],
		);
		/** @var list<BundleComponent> $components */
		$components = $this->entityManager->getRepository(BundleComponent::class)->findBy(
			['bundleId' => $bundleId],
			['position' => 'ASC', 'id' => 'ASC'],
		);

		return [
			'bundle' => $bundle,
			'slots' => $slots,
			'components' => $components,
		];
	}

	/**
	 * @param list<array<string, mixed>> $componentsInput
	 */
	private function assertNoNestedBundles(int $siteId, int $parentVariantId, array $componentsInput): void
	{
		$variantIds = [];
		foreach ($componentsInput as $row) {
			$cid = (int) ($row['componentVariantId'] ?? 0);
			if ($cid <= 0) {
				continue;
			}
			if ($cid === $parentVariantId) {
				throw new \DomainException('A bundle cannot include its own variant as a component.');
			}
			$variantIds[] = $cid;
		}
		$variantIds = array_values(array_unique($variantIds));
		if ([] === $variantIds) {
			return;
		}

		/** @var list<ProductVariant> $variants */
		$variants = $this->entityManager->getRepository(ProductVariant::class)->findBy([
			'siteId' => $siteId,
			'id' => $variantIds,
		]);
		$productIds = [];
		foreach ($variants as $v) {
			$productIds[] = $v->getProductId();
		}
		$foundIds = array_map(static fn (ProductVariant $v): int => (int) $v->getId(), $variants);
		if (count($foundIds) !== count($variantIds)) {
			throw new \InvalidArgumentException('One or more component variants do not exist for this site.');
		}

		$productIds = array_values(array_unique($productIds));
		$products = $this->entityManager->getRepository(Product::class)->findBy(['id' => $productIds]);
		foreach ($products as $product) {
			if (Product::KIND_BUNDLE === $product->getProductKind()) {
				throw new \DomainException(sprintf('Nested bundles are not permitted: component product #%d is already a bundle.', (int) $product->getId()));
			}
		}
	}
}
