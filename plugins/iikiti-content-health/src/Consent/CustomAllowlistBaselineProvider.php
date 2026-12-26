<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Consent;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Consent\ConsentBaselineProviderInterface;
use iikiti\CMS\Consent\ConsentBaselineSnapshot;
use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentAllowlist;

/**
 * Contributes site-admin-approved exceptions (non-expired) from
 * `content_health_consent_allowlist` to the consent drift baseline.
 */
final readonly class CustomAllowlistBaselineProvider implements ConsentBaselineProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
	) {
	}

	#[\Override]
	public function provideForSite(int $siteId): ConsentBaselineSnapshot
	{
		if ($siteId <= 0) {
			return ConsentBaselineSnapshot::empty();
		}

		$now = new \DateTimeImmutable();
		/** @var list<ContentHealthConsentAllowlist> $entries */
		$entries = $this->entityManager->getRepository(ContentHealthConsentAllowlist::class)->findBy([
			'siteId' => $siteId,
		]);

		$cookies = [];
		$storageKeys = [];
		$origins = [];

		foreach ($entries as $entry) {
			if ($entry->isExpired($now)) {
				continue;
			}
			match ($entry->getEntryType()) {
				ContentHealthConsentAllowlist::TYPE_COOKIE => $cookies[] = $entry->getPattern(),
				ContentHealthConsentAllowlist::TYPE_STORAGE_KEY => $storageKeys[] = [
					'storage' => 'any',
					'pattern' => $entry->getPattern(),
				],
				ContentHealthConsentAllowlist::TYPE_ORIGIN => $origins[] = $entry->getPattern(),
				default => null,
			};
		}

		return new ConsentBaselineSnapshot(
			cookiePatterns: $cookies,
			storageKeyPatterns: $storageKeys,
			allowedOrigins: $origins,
		);
	}
}
