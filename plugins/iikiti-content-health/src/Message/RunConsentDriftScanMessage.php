<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Message;

use iikiti\Extension\ContentHealth\Entity\ContentHealthConsentDriftScan;

final readonly class RunConsentDriftScanMessage
{
	public function __construct(
		public int $siteId,
		public string $triggerType = ContentHealthConsentDriftScan::TRIGGER_MANUAL,
		public bool $forceHeadless = false,
	) {
	}
}
