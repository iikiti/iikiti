<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Entity\Object\UploadedDigitalAsset;
use iikiti\CMS\Storage\AssetStorageInterface;

final class DigitalDownloadService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly ?AssetStorageInterface $assetStorage = null,
	) {
	}

	public function consumeDownloadSlot(int $siteId, int $entitlementId, int $userId): bool
	{
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$now = new \DateTimeImmutable()->format('Y-m-d H:i:s');
		$affected = $conn->executeStatement(
			sprintf('UPDATE %s.ecommerce_digital_entitlements SET download_count = download_count + 1 WHERE id = :id AND site_id = :siteId AND user_id = :userId AND download_count < max_downloads AND (expires_at IS NULL OR expires_at >= :now)', $qSchema),
			[
				'id' => $entitlementId,
				'siteId' => $siteId,
				'userId' => $userId,
				'now' => $now,
			],
		);

		return 1 === $affected;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	public function listEntitlements(int $siteId, int $userId): array
	{
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$rows = $conn->fetchAllAssociative(
			sprintf(
				'SELECT e.id, e.order_id, o.order_number, e.asset_id, e.download_count, e.max_downloads, e.expires_at
				 FROM %1$s.ecommerce_digital_entitlements e
				 INNER JOIN %1$s.ecommerce_orders o ON o.id = e.order_id
				 WHERE e.site_id = :siteId AND e.user_id = :userId
				 ORDER BY e.id DESC',
				$qSchema,
			),
			['siteId' => $siteId, 'userId' => $userId],
		);

		if ([] === $rows) {
			return [];
		}

		$assetIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['asset_id'], $rows)));
		$assetsById = [];
		foreach ($this->entityManager->getRepository(UploadedDigitalAsset::class)->findBy(['id' => $assetIds]) as $asset) {
			if (null !== $asset->getId()) {
				$assetsById[$asset->getId()] = $asset;
			}
		}

		$result = [];
		foreach ($rows as $row) {
			$assetId = (int) $row['asset_id'];
			$asset = $assetsById[$assetId] ?? null;
			$downloadCount = (int) $row['download_count'];
			$maxDownloads = (int) $row['max_downloads'];
			$result[] = [
				'id' => (int) $row['id'],
				'orderId' => (int) $row['order_id'],
				'orderNumber' => (string) $row['order_number'],
				'assetId' => $assetId,
				'title' => $asset?->getTitle() ?? ('Download #'.$assetId),
				'mimeType' => $asset?->getMimeType(),
				'downloadCount' => $downloadCount,
				'maxDownloads' => $maxDownloads,
				'remainingDownloads' => max(0, $maxDownloads - $downloadCount),
				'expiresAt' => $row['expires_at'],
			];
		}

		return $result;
	}

	/**
	 * Atomically consumes a download slot and resolves the underlying UploadedDigitalAsset stream metadata.
	 *
	 * @return array{storageKey: string, filename: string, mimeType: string, size: ?int}|null
	 */
	public function consumeAndResolveAsset(int $siteId, int $entitlementId, int $userId): ?array
	{
		if (null === $this->assetStorage) {
			return null;
		}

		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));
		$assetId = $conn->fetchOne(
			sprintf('SELECT asset_id FROM %s.ecommerce_digital_entitlements WHERE id = :id AND site_id = :siteId AND user_id = :userId', $qSchema),
			['id' => $entitlementId, 'siteId' => $siteId, 'userId' => $userId],
		);
		if (false === $assetId) {
			return null;
		}

		$asset = $this->entityManager->getRepository(UploadedDigitalAsset::class)->find((int) $assetId);
		if (!$asset instanceof UploadedDigitalAsset) {
			return null;
		}

		$storageKey = $asset->getStorageKey();
		if (null === $storageKey || '' === $storageKey || !$this->assetStorage->exists($storageKey)) {
			return null;
		}

		if (!$this->consumeDownloadSlot($siteId, $entitlementId, $userId)) {
			return null;
		}

		$rawName = $asset->getOriginalName();
		if (null === $rawName || '' === $rawName) {
			$rawName = '' !== $asset->getTitle() ? $asset->getTitle() : ('download-'.$entitlementId);
		}
		$replaced = preg_replace('/[^A-Za-z0-9._-]/', '_', $rawName);
		$safeFilename = is_string($replaced) ? ltrim($replaced, '.') : '';
		if ('' === $safeFilename) {
			$safeFilename = 'download-'.$entitlementId;
		}
		$mime = strtolower(trim($asset->getMimeType()));
		$unsafeMimes = ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'application/javascript', 'text/javascript'];
		$safeMime = '' !== $mime && !in_array($mime, $unsafeMimes, true) ? $mime : 'application/octet-stream';

		return [
			'storageKey' => $storageKey,
			'filename' => $safeFilename,
			'mimeType' => $safeMime,
			'size' => $this->assetStorage->size($storageKey),
		];
	}
}
