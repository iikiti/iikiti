<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Message;

final readonly class RunLinkScanMessage
{
	public function __construct(
		public int $siteId,
		public string $triggerType = 'scheduled',
		public string $scope = 'all',
	) {
	}
}
