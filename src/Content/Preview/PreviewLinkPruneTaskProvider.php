<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Preview;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/** Scheduled task for pruning expired and revoked preview links older than 90 days. */
final class PreviewLinkPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'content_preview_links_prune';
	public const MESSAGE_TYPE = 'content_preview_links_prune';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune expired and revoked preview links';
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
			'retentionDays' => [
				'type' => 'integer',
				'label' => 'Retention (days)',
				'default' => 90,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		$days = $options['retentionDays'] ?? 90;
		if (!is_int($days) || $days < 1 || $days > 3650) {
			throw new \InvalidArgumentException('retentionDays must be an integer between 1 and 3650.');
		}

		return ['retentionDays' => $days];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return ['retentionDays' => $options['retentionDays'] ?? 90];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$days = (int) ($options['retentionDays'] ?? 90);

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['retentionDays' => $days],
				sprintf('Prune preview links older than %d days', $days),
				'preview-prune:'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
			),
		];
	}
}
