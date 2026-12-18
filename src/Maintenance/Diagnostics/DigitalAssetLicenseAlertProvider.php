<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\AbstractDigitalAsset;

/**
 * Surfaces Digital Assets whose license/expiry date has passed or is approaching.
 */
final readonly class DigitalAssetLicenseAlertProvider implements OpsHealthAlertProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function getProviderKey(): string
	{
		return 'core.asset_licenses';
	}

	#[\Override]
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable
	{
		$horizon = $now->modify(sprintf('+%d days', $windowDays));
		/** @var list<AbstractDigitalAsset> $rows */
		$rows = $this->entityManager->createQueryBuilder()->
			select('a')->
			from(AbstractDigitalAsset::class, 'a')->
			where('a.expiresAt IS NOT NULL')->
			andWhere('a.expiresAt <= :horizon')->
			andWhere('a.expiredHandledAt IS NULL')->
			setParameter('horizon', $horizon)->
			orderBy('a.expiresAt', \SortDirection::Ascending)->
			setMaxResults(100)->
			getQuery()->
			getResult();

		$alerts = [];
		foreach ($rows as $asset) {
			$expiresAt = $asset->getExpiresAt();
			if (null === $expiresAt) {
				continue;
			}

			$isExpired = $expiresAt <= $now;
			$unhandled = null === $asset->getExpiredHandledAt();
			$daysRemaining = (int) floor(($expiresAt->getTimestamp() - $now->getTimestamp()) / 86400);
			$severity = ($isExpired && $unhandled) ?
				OpsHealthAlert::SEVERITY_CRITICAL :
				($isExpired || $daysRemaining <= 7 ? OpsHealthAlert::SEVERITY_WARNING : OpsHealthAlert::SEVERITY_INFO);

			$rawTitle = trim($asset->getTitle());
			$label = '' !== $rawTitle ? $rawTitle : ('Asset #'.$asset->getId());
			$licenseType = $asset->getLicenseType() ?? 'licensed';

			$alerts[] = new OpsHealthAlert(
				id: 'asset_license:'.(string) $asset->getId(),
				category: 'asset_license',
				severity: $severity,
				title: $isExpired ? sprintf('Expired asset license: %s', $label) : sprintf('Asset license expiring soon: %s', $label),
				summary: $isExpired ?
					sprintf('Asset "%s" (%s) expired on %s (action: %s).', $label, $licenseType, $expiresAt->format('Y-m-d'), $asset->getExpiryAction() ?? 'alert') :
					sprintf('Asset "%s" (%s) expires in %d day(s) (%s).', $label, $licenseType, max(0, $daysRemaining), $expiresAt->format('Y-m-d')),
				resourceType: 'digital_asset',
				resourceId: $asset->getId(),
				siteId: $asset->getSiteId(),
				expiresAt: $expiresAt,
				actionPath: '/assets',
				metadata: [
					'licenseType' => $asset->getLicenseType(),
					'licenseHolder' => $asset->getLicenseHolder(),
					'expiryAction' => $asset->getExpiryAction(),
					'handled' => !$unhandled,
				],
			);
		}

		return $alerts;
	}
}
