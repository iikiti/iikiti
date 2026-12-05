<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

final class AnonymousReportTaskProvider implements ScheduledTaskProviderInterface
{
	public function getKey(): string
	{
		return 'telemetry.anonymous_report';
	}

	public function getName(): string
	{
		return 'Send anonymous telemetry report';
	}

	public function getScope(): string
	{
		return 'global';
	}

	public function allowsOverlap(): bool
	{
		return false;
	}

	public function getOptionsSchema(): array
	{
		return [];
	}

	public function validateOptions(array $options): array
	{
		return [];
	}

	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return ['maxAttempts' => 1];
	}

	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		yield new BatchMessage(
			key: 'send',
			type: AnonymousReportHandler::TYPE,
			payload: [],
			summary: 'Send opt-in anonymous telemetry report',
			idempotencyKey: 'telemetry_anonymous_report_'.gmdate('Y-m-d'),
		);
	}
}
