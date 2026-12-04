<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/**
 * Scheduled task for pruning unresolved 404 monitor logs older than each
 * site's configured `retention_days` (or an explicit override).
 */
final class RedirectNotFoundPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'redirects_not_found_prune';
	public const MESSAGE_TYPE = 'redirects_not_found_prune';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune expired 404 monitor logs';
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
				'label' => 'Optional retention override (days)',
				'default' => 30,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		if (!array_key_exists('retentionDays', $options) || null === $options['retentionDays']) {
			return [];
		}
		$days = $options['retentionDays'];
		if (!is_int($days) || $days < 1 || $days > 365) {
			throw new \InvalidArgumentException('retentionDays must be an integer between 1 and 365.');
		}

		return ['retentionDays' => $days];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return [
			'siteId' => is_numeric($siteId) ? (int) $siteId : null,
			'retentionDays' => isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : null,
		];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$days = isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : null;
		$resolvedSiteId = is_numeric($siteId) ? (int) $siteId : null;

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['siteId' => $resolvedSiteId, 'retentionDays' => $days],
				'Prune expired 404 monitor logs',
				'redirects-404-prune:'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
			),
		];
	}
}
