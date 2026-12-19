<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceCore\Contract\CustomerLicensePortalProviderInterface;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseActivation;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Provides masked software license summaries to iikiti-customer-portal.
 * Never returns decrypted license keys or cryptographic material.
 */
#[AsAlias(id: CustomerLicensePortalProviderInterface::class)]
final readonly class CustomerLicensePortalProvider implements CustomerLicensePortalProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function listCustomerLicenses(int $siteId, int $userId): array
	{
		if ($siteId <= 0 || $userId <= 0) {
			return [];
		}

		/** @var list<License> $licenses */
		$licenses = $this->entityManager->getRepository(License::class)->findBy(
			['siteId' => $siteId, 'userId' => $userId],
			['issuedAt' => 'DESC'],
			100,
		);
		if ([] === $licenses) {
			return [];
		}

		$policyIds = array_values(array_unique(array_map(static fn (License $l): int => $l->getPolicyId(), $licenses)));
		$policiesById = [];
		/** @var list<LicensePolicy> $policies */
		$policies = $this->entityManager->getRepository(LicensePolicy::class)->findBy(['id' => $policyIds]);
		foreach ($policies as $policy) {
			if (null !== $policy->getId()) {
				$policiesById[$policy->getId()] = $policy;
			}
		}

		$licenseIds = array_values(array_filter(array_map(static fn (License $l): ?int => $l->getId(), $licenses), static fn (?int $id): bool => null !== $id));
		$activationsByLicense = [];
		if ([] !== $licenseIds) {
			/** @var list<LicenseActivation> $activations */
			$activations = $this->entityManager->getRepository(LicenseActivation::class)->findBy(
				['siteId' => $siteId, 'licenseId' => $licenseIds, 'deactivatedAt' => null],
				['activatedAt' => 'DESC'],
			);
			foreach ($activations as $activation) {
				$activationsByLicense[$activation->getLicenseId()][] = $activation->toPublicArray();
			}
		}

		$out = [];
		foreach ($licenses as $license) {
			$policy = $policiesById[$license->getPolicyId()] ?? null;
			$prefix = $policy?->getKeyPrefix() ?? 'LIC';
			$row = $license->toMaskedArray($prefix);
			$row['allowCustomerDeactivation'] = $policy?->isAllowCustomerDeactivation() ?? true;
			$row['activations'] = $activationsByLicense[$license->getId() ?? 0] ?? [];
			$out[] = $row;
		}

		return $out;
	}
}
