<?php

declare(strict_types=1);

namespace iikiti\CMS\Tests\Integration\Ecommerce;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCheckout\Service\DigitalDownloadService;
use iikiti\Extension\EcommerceInventory\Entity\InventoryItem;
use iikiti\Extension\EcommerceInventory\Entity\StockReservation;
use iikiti\Extension\EcommerceInventory\Entity\Warehouse;
use iikiti\Extension\EcommerceInventory\Service\InventoryReservationService;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class EcommerceDbConcurrencyTest extends KernelTestCase
{
	public function testInventoryReservationReserveOversellAndIdempotentRelease(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var InventoryReservationService $service */
		$service = self::getContainer()->get(InventoryReservationService::class);

		$conn = $em->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new \iikiti\CMS\Doctrine\ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$conn->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %s.ecommerce_warehouses (id BIGSERIAL PRIMARY KEY, site_id BIGINT NOT NULL, code VARCHAR(64) NOT NULL, name VARCHAR(191) NOT NULL, priority INTEGER NOT NULL DEFAULT 0, enabled BOOLEAN NOT NULL DEFAULT TRUE, contact_email VARCHAR(191) DEFAULT NULL, contact_phone VARCHAR(64) DEFAULT NULL, CONSTRAINT uniq_ecom_warehouse_site_code UNIQUE (site_id, code))', $qSchema));
		$conn->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %1$s.ecommerce_inventory_items (id BIGSERIAL PRIMARY KEY, site_id BIGINT NOT NULL, warehouse_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_warehouses(id) ON DELETE CASCADE, variant_id BIGINT NOT NULL, on_hand INTEGER NOT NULL DEFAULT 0, reserved INTEGER NOT NULL DEFAULT 0, low_stock_threshold INTEGER NOT NULL DEFAULT 5, CONSTRAINT uniq_ecom_inv_warehouse_variant UNIQUE (warehouse_id, variant_id))', $qSchema));
		$conn->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %1$s.ecommerce_inventory_ledger (id BIGSERIAL PRIMARY KEY, site_id BIGINT NOT NULL, warehouse_id BIGINT NOT NULL REFERENCES %1$s.ecommerce_warehouses(id) ON DELETE CASCADE, variant_id BIGINT NOT NULL, delta INTEGER NOT NULL, reason VARCHAR(64) NOT NULL, reference_type VARCHAR(64) DEFAULT NULL, reference_id BIGINT DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL)', $qSchema));
		$conn->executeStatement(sprintf("CREATE TABLE IF NOT EXISTS %1\$s.ecommerce_stock_reservations (id BIGSERIAL PRIMARY KEY, site_id BIGINT NOT NULL, warehouse_id BIGINT NOT NULL REFERENCES %1\$s.ecommerce_warehouses(id) ON DELETE CASCADE, variant_id BIGINT NOT NULL, quantity INTEGER NOT NULL, owner_type VARCHAR(32) NOT NULL, owner_id BIGINT NOT NULL, status VARCHAR(32) NOT NULL DEFAULT 'active', expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL)", $qSchema));

		$siteId = 999881;
		$variantId = 999882;
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_stock_reservations WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_inventory_ledger WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_inventory_items WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_warehouses WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);

		$warehouse = new Warehouse($siteId, 'wh-test-'.bin2hex(random_bytes(4)), 'Test Warehouse');
		$em->persist($warehouse);
		$em->flush();

		$warehouseId = (int) $warehouse->getId();
		$item = new InventoryItem($siteId, $warehouseId, $variantId, 5);
		$em->persist($item);
		$em->flush();

		try {
			$reservations = $service->reserve($siteId, $variantId, 3, 'cart', 101, 300);
			self::assertCount(1, $reservations);
			self::assertSame(3, $reservations[0]->getQuantity());

			// Idempotent release: calling release() twice must only release once.
			$service->release($reservations[0], 'test_release');
			$service->release($reservations[0], 'test_release');

			$em->clear();
			/** @var InventoryItem|null $reloaded */
			$reloaded = $em->getRepository(InventoryItem::class)->findOneBy(['warehouseId' => $warehouseId, 'variantId' => $variantId]);
			self::assertNotNull($reloaded);
			self::assertSame(0, $reloaded->getReserved());
			self::assertSame(5, $reloaded->getAvailable());

			/** @var StockReservation|null $reloadedRes */
			$reloadedRes = $em->find(StockReservation::class, $reservations[0]->getId());
			self::assertNotNull($reloadedRes);
			self::assertSame(StockReservation::STATUS_RELEASED, $reloadedRes->getStatus());

			// Oversell (requesting 6 when only 5 available) must fail closed.
			$oversellFailed = false;
			try {
				$service->reserve($siteId, $variantId, 6, 'cart', 102, 300);
			} catch (\DomainException) {
				$oversellFailed = true;
			}
			self::assertTrue($oversellFailed);
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_stock_reservations WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_inventory_ledger WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_inventory_items WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_warehouses WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		}
	}

	public function testDigitalDownloadUserOwnershipAndLimit(): void
	{
		self::bootKernel();
		/** @var EntityManagerInterface $em */
		$em = self::getContainer()->get(EntityManagerInterface::class);
		/** @var DigitalDownloadService $service */
		$service = self::getContainer()->get(DigitalDownloadService::class);

		$conn = $em->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new \iikiti\CMS\Doctrine\ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$conn->executeStatement(sprintf('CREATE TABLE IF NOT EXISTS %s.ecommerce_digital_entitlements (id BIGSERIAL PRIMARY KEY, site_id BIGINT NOT NULL, order_id BIGINT NOT NULL, user_id BIGINT DEFAULT NULL, asset_id BIGINT NOT NULL, download_count INTEGER NOT NULL DEFAULT 0, max_downloads INTEGER NOT NULL DEFAULT 5, expires_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL)', $qSchema));

		$siteId = 999883;
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_digital_entitlements WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_orders WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
		$ownerUserId = (int) $conn->fetchOne(
			sprintf("INSERT INTO %s.object_lookup (created_date, creator_id, site_id, type) VALUES (NOW(), 0, 0, 'user') RETURNING id", $qSchema),
		);
		$otherUserId = $ownerUserId + 999999;
		$orderId = (int) $conn->fetchOne(
			sprintf("INSERT INTO %s.ecommerce_orders (site_id, user_id, order_number, state, currency_code, total_minor, customer_email, created_at) VALUES (:siteId, :userId, :num, 'paid', 'USD', 1000, 'dl@example.test', NOW()) RETURNING id", $qSchema),
			['siteId' => $siteId, 'userId' => $ownerUserId, 'num' => 'ORD-DL-'.bin2hex(random_bytes(4))],
		);
		$entitlementId = (int) $conn->fetchOne(
			sprintf('INSERT INTO %s.ecommerce_digital_entitlements (site_id, order_id, user_id, asset_id, download_count, max_downloads) VALUES (:siteId, :orderId, :userId, 701, 0, 1) RETURNING id', $qSchema),
			['siteId' => $siteId, 'orderId' => $orderId, 'userId' => $ownerUserId],
		);

		try {
			// Another user cannot consume owner's entitlement (IDOR blocked).
			self::assertFalse($service->consumeDownloadSlot($siteId, $entitlementId, $otherUserId));
			// Owner succeeds once (max_downloads = 1).
			self::assertTrue($service->consumeDownloadSlot($siteId, $entitlementId, $ownerUserId));
			// Second attempt by owner fails closed.
			self::assertFalse($service->consumeDownloadSlot($siteId, $entitlementId, $ownerUserId));
		} finally {
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_digital_entitlements WHERE site_id = :siteId', $qSchema), ['siteId' => $siteId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.ecommerce_orders WHERE id = :orderId', $qSchema), ['orderId' => $orderId]);
			$conn->executeStatement(sprintf('DELETE FROM %s.object_lookup WHERE id = :userId', $qSchema), ['userId' => $ownerUserId]);
		}
	}
}
