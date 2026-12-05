<?php

declare(strict_types=1);

namespace iikiti\CMS\ConnectedAccounts;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Upserts and removes "Where Used" entries in `connected_account_usages`
 * so administrators can audit every site head tag, plugin, and form using an account.
 */
final readonly class ConnectedAccountUsageTracker
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function recordUsage(
		int $accountId,
		?int $siteLinkId,
		int $siteId,
		string $consumerPlugin,
		string $consumerType,
		string $consumerId,
		string $consumerLabel,
		string $purpose,
	): void {
		$table = $this->tableNames->resolve('connected_account_usages');
		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (account_id, site_link_id, site_id, consumer_plugin, consumer_type, consumer_id, consumer_label, purpose, updated_at)
				 VALUES (:accountId, :siteLinkId, :siteId, :consumerPlugin, :consumerType, :consumerId, :consumerLabel, :purpose, NOW())
				 ON CONFLICT (account_id, consumer_plugin, consumer_type, consumer_id)
				 DO UPDATE SET site_link_id = EXCLUDED.site_link_id, site_id = EXCLUDED.site_id, consumer_label = EXCLUDED.consumer_label, purpose = EXCLUDED.purpose, updated_at = NOW()',
				$table,
			),
			[
				'accountId' => $accountId,
				'siteLinkId' => $siteLinkId,
				'siteId' => $siteId,
				'consumerPlugin' => mb_substr(trim($consumerPlugin), 0, 80),
				'consumerType' => mb_substr(trim($consumerType), 0, 64),
				'consumerId' => mb_substr(trim($consumerId), 0, 128),
				'consumerLabel' => mb_substr(trim($consumerLabel), 0, 200),
				'purpose' => mb_substr(trim($purpose), 0, 255),
			],
		);
	}

	public function removeUsage(string $consumerPlugin, string $consumerType, string $consumerId): void
	{
		$table = $this->tableNames->resolve('connected_account_usages');
		$this->connection->executeStatement(
			sprintf(
				'DELETE FROM %s WHERE consumer_plugin = :consumerPlugin AND consumer_type = :consumerType AND consumer_id = :consumerId',
				$table,
			),
			[
				'consumerPlugin' => $consumerPlugin,
				'consumerType' => $consumerType,
				'consumerId' => $consumerId,
			],
		);
	}
}
