<?php

declare(strict_types=1);

namespace iikiti\Extension\ConsentManagement\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/**
 * Scheduled task for pruning expired consent receipts and sync tokens
 * per configured legal retention window.
 */
final class ConsentRetentionTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'consent_retention_prune';
	public const MESSAGE_TYPE = 'consent_retention_prune';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune expired consent receipts and sync tokens';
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
				'label' => 'Receipt retention window (days)',
				'default' => 1095,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		$days = $options['retentionDays'] ?? 1095;
		if (!is_int($days) && !ctype_digit((string) $days)) {
			throw new \InvalidArgumentException('retentionDays must be a positive integer.');
		}
		$parsed = (int) $days;
		if ($parsed < 30 || $parsed > 3650) {
			throw new \InvalidArgumentException('retentionDays must be between 30 and 3650.');
		}

		return ['retentionDays' => $parsed];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return [
			'siteId' => is_numeric($siteId) ? (int) $siteId : null,
			'retentionDays' => isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : 1095,
		];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$days = isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : 1095;
		$resolvedSiteId = is_numeric($siteId) ? (int) $siteId : null;

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['siteId' => $resolvedSiteId, 'retentionDays' => $days],
				'Prune expired consent receipts and sync tokens',
				'consent-retention-prune:'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
			),
		];
	}
}
