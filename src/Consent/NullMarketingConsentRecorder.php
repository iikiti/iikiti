<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

final class NullMarketingConsentRecorder implements MarketingConsentRecorderInterface
{
	public function recordSubscription(
		int $siteId,
		string $emailHash,
		string $listSlug,
		string $consentVersion,
		string $consentTextHash,
		?string $ipHash = null,
		?string $uaHash = null,
	): void {
	}

	public function recordUnsubscription(
		int $siteId,
		string $emailHash,
		string $listSlug,
	): void {
	}
}
