<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBundles\Schedule;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/**
 * Scheduled task provider for rebuilding privacy-safe `ecommerce_copurchase_pairs` rollups.
 */
final class RebuildCoPurchaseTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'ecommerce_copurchase_rebuild';
	public const MESSAGE_TYPE = 'ecommerce_copurchase_rebuild';

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Rebuild frequently-bought-together co-purchase pairs';
	}

	#[\Override]
	public function getScope(): string
	{
		return 'site';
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
			'lookbackDays' => [
				'type' => 'integer',
				'label' => 'Order lookback window (days)',
				'default' => 180,
			],
			'minCustomers' => [
				'type' => 'integer',
				'label' => 'Minimum distinct customers per pair (>= 3)',
				'default' => 3,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		$days = (int) ($options['lookbackDays'] ?? 180);
		$minCustomers = (int) ($options['minCustomers'] ?? 3);
		if ($days < 30 || $days > 730) {
			throw new \InvalidArgumentException('lookbackDays must be between 30 and 730.');
		}
		if ($minCustomers < 3) {
			throw new \InvalidArgumentException('minCustomers must be at least 3.');
		}

		return ['lookbackDays' => $days, 'minCustomers' => $minCustomers];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return [
			'siteId' => is_numeric($siteId) && (int) $siteId > 0 ? (int) $siteId : null,
			'lookbackDays' => max(30, min(730, (int) ($options['lookbackDays'] ?? 180))),
			'minCustomers' => max(3, (int) ($options['minCustomers'] ?? 3)),
		];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$resolvedSiteId = is_numeric($siteId) ? (int) $siteId : 0;
		if ($resolvedSiteId <= 0) {
			return [];
		}
		$lookbackDays = max(30, min(730, (int) ($options['lookbackDays'] ?? 180)));
		$minCustomers = max(3, (int) ($options['minCustomers'] ?? 3));

		return [
			new BatchMessage(
				'rebuild',
				self::MESSAGE_TYPE,
				[
					'siteId' => $resolvedSiteId,
					'lookbackDays' => $lookbackDays,
					'minCustomers' => $minCustomers,
				],
				'Rebuild frequently-bought-together co-purchase pairs',
				sprintf('copurchase_rebuild_%d_%s', $resolvedSiteId, gmdate('Y-m-d')),
			),
		];
	}
}
