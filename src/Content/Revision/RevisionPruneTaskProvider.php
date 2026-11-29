<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/** Scheduled task for pruning old `autosave` content revisions. */
final class RevisionPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'content_revision_prune';
	public const MESSAGE_TYPE = 'content_revision_prune';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune old autosave content revisions';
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
				'label' => 'Autosave retention (days)',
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
		$dayKey = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d');

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['retentionDays' => $days, 'siteId' => null === $siteId ? null : (int) $siteId],
				sprintf('Prune autosave revisions older than %d days', $days),
				sprintf('rev-prune:%s:%s:%d', (string) ($siteId ?? 'all'), $dayKey, $days),
			),
		];
	}
}
