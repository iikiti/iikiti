<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/** Scheduled task for processing due scheduled content publishes/unpublishes. */
final class ScheduledContentTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'content_scheduled_publishing';
	public const MESSAGE_TYPE = 'content_scheduled_publishing';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Process scheduled content publishing & unpublishing';
	}

	#[\Override]
	public function getScope(): string
	{
		return 'global';
	}

	#[\Override]
	public function allowsOverlap(): bool
	{
		return false;
	}

	#[\Override]
	public function getOptionsSchema(): array
	{
		return [
			'limit' => [
				'type' => 'integer',
				'label' => 'Batch limit per run',
				'default' => 50,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		$limit = $options['limit'] ?? 50;
		if (!is_int($limit) || $limit < 1 || $limit > 500) {
			throw new \InvalidArgumentException('limit must be an integer between 1 and 500.');
		}

		return ['limit' => $limit];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return ['limit' => $options['limit'] ?? 50];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$limit = (int) ($options['limit'] ?? 50);

		return [
			new BatchMessage(
				'process',
				self::MESSAGE_TYPE,
				['limit' => $limit],
				'Process due scheduled content',
				'sched-content:'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d-H-i'),
			),
		];
	}
}
