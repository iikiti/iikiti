<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Security;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceCore\Contract\OrderModificationGuardInterface;
use iikiti\Extension\EcommerceLicensing\Entity\License;

/**
 * Blocks customer order self-cancellation if any software license issued for the order
 * has ever been activated on a device.
 */
final readonly class LicenseOrderModificationGuard implements OrderModificationGuardInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function canModify(int $siteId, int $orderId, string $modificationType): ?string
	{
		if ('self_cancel' !== $modificationType) {
			return null;
		}

		/** @var list<License> $licenses */
		$licenses = $this->entityManager->getRepository(License::class)->findBy([
			'siteId' => $siteId,
			'orderId' => $orderId,
		]);
		if ([] === $licenses) {
			return null;
		}

		$licenseIds = array_values(array_filter(array_map(static fn (License $l): ?int => $l->getId(), $licenses), static fn (?int $id): bool => null !== $id));
		if ([] === $licenseIds) {
			return null;
		}

		$actTable = $this->tableNames->resolve('ecommerce_license_activations');
		$activationCount = (int) $this->entityManager->getConnection()->fetchOne(
			sprintf('SELECT COUNT(*) FROM %s WHERE site_id = :siteId AND license_id IN (:ids)', $actTable),
			['siteId' => $siteId, 'ids' => $licenseIds],
			['ids' => ArrayParameterType::INTEGER],
		);

		return $activationCount > 0 ? 'license_already_activated' : null;
	}
}
