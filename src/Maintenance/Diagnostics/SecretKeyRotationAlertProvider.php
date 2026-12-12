<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\SecretSiteKey;
use iikiti\CMS\Secrets\SecretsKeyring;

/**
 * Surfaces SecretSiteKey rows wrapped with a non-active keyring key ID (requiring rotation)
 * or older than 365 days (advisory). Never exposes key material.
 */
final readonly class SecretKeyRotationAlertProvider implements OpsHealthAlertProviderInterface
{
	private const int KEY_AGE_ADVISORY_DAYS = 365;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private SecretsKeyring $keyring,
	) {
	}

	#[\Override]
	public function getProviderKey(): string
	{
		return 'core.secret_keys';
	}

	#[\Override]
	public function collect(int $windowDays, \DateTimeImmutable $now): iterable
	{
		$activeKeyId = null;
		try {
			$activeKeyId = $this->keyring->getActiveKeyId();
		} catch (\Throwable) {
			// Keyring may be unconfigured in minimal dev/test environments.
		}

		$keys = $this->entityManager->getRepository(SecretSiteKey::class)->findAll();
		$ageCutoff = $now->modify(sprintf('-%d days', self::KEY_AGE_ADVISORY_DAYS));
		$alerts = [];

		foreach ($keys as $key) {
			$scopeKey = $key->getScopeKey();
			$siteId = $key->getSite()?->getId() ?? 0;

			if (null !== $activeKeyId && $key->getWrappingKeyId() !== $activeKeyId) {
				$alerts[] = new OpsHealthAlert(
					id: 'secret_key_rotation:'.$scopeKey,
					category: 'secret',
					severity: OpsHealthAlert::SEVERITY_WARNING,
					title: sprintf('Secret master key "%s" uses stale wrapping key', $scopeKey),
					summary: sprintf('Wrapped with key "%s" instead of active key "%s". Run key rotation to re-wrap.', $key->getWrappingKeyId(), $activeKeyId),
					resourceType: 'secret_site_key',
					resourceId: $scopeKey,
					siteId: $siteId,
					actionPath: '/settings',
					metadata: [
						'scopeKey' => $scopeKey,
						'wrappingKeyId' => $key->getWrappingKeyId(),
						'activeKeyId' => $activeKeyId,
					],
				);
				continue;
			}

			$updatedAt = $key->getUpdatedAt();
			if ($updatedAt < $ageCutoff) {
				$alerts[] = new OpsHealthAlert(
					id: 'secret_key_age:'.$scopeKey,
					category: 'secret',
					severity: OpsHealthAlert::SEVERITY_INFO,
					title: sprintf('Secret master key "%s" is over %d days old', $scopeKey, self::KEY_AGE_ADVISORY_DAYS),
					summary: sprintf('Last rotated on %s. Consider scheduling a routine keyring rotation.', $updatedAt->format('Y-m-d')),
					resourceType: 'secret_site_key',
					resourceId: $scopeKey,
					siteId: $siteId,
					actionPath: '/settings',
					metadata: ['scopeKey' => $scopeKey],
				);
			}
		}

		return $alerts;
	}
}
