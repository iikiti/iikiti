<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Batch;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/**
 * Scheduled task for pruning expired webhook deliveries (cascading attempts)
 * and clearing expired previous signing secrets.
 */
final class WebhookDeliveryPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'webhooks_delivery_prune';
	public const MESSAGE_TYPE = 'webhooks_delivery_prune';
	public const DEFAULT_RETENTION_DAYS = 30;

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune expired webhook deliveries';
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
				'label' => 'Retention period (days)',
				'default' => self::DEFAULT_RETENTION_DAYS,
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
			'retentionDays' => isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : self::DEFAULT_RETENTION_DAYS,
		];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$days = isset($options['retentionDays']) && is_int($options['retentionDays']) ? $options['retentionDays'] : self::DEFAULT_RETENTION_DAYS;
		$resolvedSiteId = is_numeric($siteId) ? (int) $siteId : null;

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['siteId' => $resolvedSiteId, 'retentionDays' => $days],
				'Prune expired webhook deliveries',
				'webhooks-delivery-prune:'.(new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d'),
			),
		];
	}
}
