<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\BatchMessageContext;
use iikiti\CMS\Batch\BatchMessageHandlerInterface;
use iikiti\Extension\Telemetry\Report\AnonymousReportSender;

final readonly class AnonymousReportHandler implements BatchMessageHandlerInterface
{
	public const string TYPE = 'telemetry.anonymous_report';

	public function __construct(
		private AnonymousReportSender $sender,
	) {
	}

	public function getType(): string
	{
		return self::TYPE;
	}

	public function handle(BatchMessage $message, BatchMessageContext $context): void
	{
		$result = $this->sender->sendIfDue(ignoreCadence: false);
		$context->report('Anonymous telemetry report status: '.$result['status']);
	}
}
