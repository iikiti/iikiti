<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Message;

final readonly class DeliverWebPushBatchMessage
{
	/**
	 * @param list<int> $deliveryIds
	 */
	public function __construct(
		public int $campaignId,
		public int $siteId,
		public array $deliveryIds,
	) {
	}
}
