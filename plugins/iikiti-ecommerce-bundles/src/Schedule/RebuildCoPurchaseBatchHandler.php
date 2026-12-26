<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Schedule;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\Extension\EcommerceBundles\Service\CoPurchaseRollupBuilder;

final readonly class RebuildCoPurchaseBatchHandler implements BatchMessageHandlerInterface
{
	public function __construct(
		private CoPurchaseRollupBuilder $builder,
	) {
	}

	#[\Override]
	public function getType(): string
	{
		return RebuildCoPurchaseTaskProvider::MESSAGE_TYPE;
	}

	#[\Override]
	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$siteId = (int) ($message->payload['siteId'] ?? 0);
		if ($siteId <= 0) {
			return;
		}
		$lookbackDays = max(30, min(730, (int) ($message->payload['lookbackDays'] ?? CoPurchaseRollupBuilder::DEFAULT_LOOKBACK_DAYS)));
		$minCustomers = max(CoPurchaseRollupBuilder::MIN_CUSTOMERS_FLOOR, (int) ($message->payload['minCustomers'] ?? CoPurchaseRollupBuilder::MIN_CUSTOMERS_FLOOR));

		$this->builder->rebuildForSite($siteId, $lookbackDays, $minCustomers);
	}
}
