<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

/**
 * Core bridge allowing plugins (e.g. iikiti-communications) to record durable
 * marketing-email consent proofs without hard-depending on consent-management.
 */
interface MarketingConsentRecorderInterface
{
	public function recordSubscription(
		int $siteId,
		string $emailHash,
		string $listSlug,
		string $consentVersion,
		string $consentTextHash,
		?string $ipHash = null,
		?string $uaHash = null,
	): void;

	public function recordUnsubscription(
		int $siteId,
		string $emailHash,
		string $listSlug,
	): void;
}
