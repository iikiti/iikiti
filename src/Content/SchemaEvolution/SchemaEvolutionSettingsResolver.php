<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Resolves `core.application.content_types` settings (`schema_backup_retention_days`
 * and `deprecation_grace_period_days`) with safe defaults when no Application row
 * or stored override exists.
 */
final class SchemaEvolutionSettingsResolver implements ResetInterface
{
	public const NAMESPACE = 'core.application.content_types';
	public const DEFAULT_BACKUP_RETENTION_DAYS = 30;
	public const DEFAULT_DEPRECATION_GRACE_PERIOD_DAYS = 7;

	/** @var array<string, mixed>|null */
	private ?array $memoized = null;

	public function __construct(
		private readonly ?SettingsManager $settingsManager = null,
		private readonly ?Connection $connection = null,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
	) {
	}

	#[\Override]
	public function reset(): void
	{
		$this->memoized = null;
	}

	public function getBackupRetentionDays(): int
	{
		$values = $this->readValues();
		$raw = $values['schema_backup_retention_days'] ?? null;

		return is_numeric($raw) ? max(1, min(3650, (int) $raw)) : self::DEFAULT_BACKUP_RETENTION_DAYS;
	}

	public function getDeprecationGracePeriodDays(): int
	{
		$values = $this->readValues();
		$raw = $values['deprecation_grace_period_days'] ?? null;

		return is_numeric($raw) ? max(0, min(365, (int) $raw)) : self::DEFAULT_DEPRECATION_GRACE_PERIOD_DAYS;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function readValues(): array
	{
		if (null !== $this->memoized) {
			return $this->memoized;
		}
		if (null === $this->settingsManager || null === $this->connection || null === $this->tableNames) {
			return $this->memoized = [];
		}

		try {
			$table = $this->tableNames->resolve('object_lookup');
			$appId = $this->connection->fetchOne(sprintf("SELECT id FROM %s WHERE type = 'application' ORDER BY id ASC LIMIT 1", $table));
			if (!is_numeric($appId) || (int) $appId <= 0) {
				return $this->memoized = [];
			}
			$envelope = $this->settingsManager->read(SettingsScope::Application, (int) $appId, self::NAMESPACE);

			return $this->memoized = is_array($envelope['values'] ?? null) ? $envelope['values'] : [];
		} catch (\Throwable) {
			return $this->memoized = [];
		}
	}
}
