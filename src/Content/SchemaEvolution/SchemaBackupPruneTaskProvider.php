<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use iikiti\CMS\Batch\BatchMessage;
use iikiti\CMS\Batch\ScheduledTaskProviderInterface;

/**
 * Scheduled task for pruning old `content_type_schema_migration_values` backup rows.
 */
final readonly class SchemaBackupPruneTaskProvider implements ScheduledTaskProviderInterface
{
	public const KEY = 'content_type_schema_backup_prune';
	public const MESSAGE_TYPE = 'content_type_schema_backup_prune';
	public const DEFAULT_RETENTION_DAYS = 30;

	public function __construct(
		private ?SchemaEvolutionSettingsResolver $settingsResolver = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function getName(): string
	{
		return 'Prune expired content-type schema migration backups';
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
				'label' => 'Schema backup retention (days)',
				'default' => self::DEFAULT_RETENTION_DAYS,
			],
		];
	}

	#[\Override]
	public function validateOptions(array $options): array
	{
		$days = $options['retentionDays'] ?? self::DEFAULT_RETENTION_DAYS;
		if (!is_int($days) || $days < 1 || $days > 3650) {
			throw new \InvalidArgumentException('retentionDays must be an integer between 1 and 3650.');
		}

		return ['retentionDays' => $days];
	}

	#[\Override]
	public function getBatchConfiguration(array $options, int|string|null $siteId): array
	{
		return ['retentionDays' => $options['retentionDays'] ?? self::DEFAULT_RETENTION_DAYS];
	}

	#[\Override]
	public function createMessages(array $options, int|string|null $siteId): iterable
	{
		$defaultDays = $this->settingsResolver?->getBackupRetentionDays() ?? self::DEFAULT_RETENTION_DAYS;
		$days = (int) ($options['retentionDays'] ?? $defaultDays);
		$dayKey = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d');

		return [
			new BatchMessage(
				'prune',
				self::MESSAGE_TYPE,
				['retentionDays' => $days],
				sprintf('Prune schema migration backups older than %d days', $days),
				sprintf('ct-schema-backup-prune:%s:%d', $dayKey, $days),
			),
		];
	}
}
