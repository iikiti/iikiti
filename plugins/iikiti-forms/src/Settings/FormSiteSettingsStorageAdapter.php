<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Settings;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\Schema\SettingsStorageAdapterInterface;

final readonly class FormSiteSettingsStorageAdapter implements SettingsStorageAdapterInterface
{
	public const KEY = 'form_site_settings';

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function key(): string
	{
		return self::KEY;
	}

	#[\Override]
	public function lock(SettingsSchema $schema, SettingsScope $scope, int $targetId): void
	{
		// Serialized by settings_state_meta FOR UPDATE in SettingsManager.
	}

	#[\Override]
	public function read(SettingsSchema $schema, SettingsScope $scope, int $targetId): array
	{
		$table = $this->tableNames->resolve('form_site_settings');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT default_spam_config, default_from_email, default_from_name FROM %s WHERE site_id = :siteId LIMIT 1', $table),
			['siteId' => $targetId],
		);
		if (!is_array($row)) {
			return [];
		}
		$spam = is_string($row['default_spam_config'] ?? null) ? json_decode($row['default_spam_config'], true) : $row['default_spam_config'];
		$spam = is_array($spam) ? $spam : [];

		return [
			...$spam,
			'defaultFromEmail' => is_string($row['default_from_email'] ?? null) ? $row['default_from_email'] : '',
			'defaultFromName' => is_string($row['default_from_name'] ?? null) ? $row['default_from_name'] : '',
		];
	}

	#[\Override]
	public function write(
		SettingsSchema $schema,
		SettingsScope $scope,
		int $targetId,
		array $values,
		array $rotatedSecretKeys = [],
		array $clearedSecretKeys = [],
	): void {
		$fromEmail = is_string($values['defaultFromEmail'] ?? null) && '' !== trim($values['defaultFromEmail']) ? trim($values['defaultFromEmail']) : null;
		$fromName = is_string($values['defaultFromName'] ?? null) && '' !== trim($values['defaultFromName']) ? trim($values['defaultFromName']) : null;
		$spam = $values;
		unset($spam['defaultFromEmail'], $spam['defaultFromName']);

		$table = $this->tableNames->resolve('form_site_settings');
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, default_spam_config, default_from_email, default_from_name, updated_at) '.
				'VALUES (:siteId, :spam::jsonb, :fromEmail, :fromName, NOW()) '.
				'ON CONFLICT (site_id) DO UPDATE SET '.
				'default_spam_config = EXCLUDED.default_spam_config, '.
				'default_from_email = EXCLUDED.default_from_email, '.
				'default_from_name = EXCLUDED.default_from_name, '.
				'updated_at = NOW()',
				$table,
			),
			[
				'siteId' => $targetId,
				'spam' => json_encode($spam, JSON_THROW_ON_ERROR),
				'fromEmail' => $fromEmail,
				'fromName' => $fromName,
			],
		);
	}
}
