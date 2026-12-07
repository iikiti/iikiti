<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;

final class DigitalDownloadService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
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
}
