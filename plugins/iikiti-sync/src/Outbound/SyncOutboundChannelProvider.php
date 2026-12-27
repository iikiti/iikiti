<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync\Outbound;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final class SyncOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-sync';
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		try {
			$rows = $this->connection->fetchAllAssociative(
				'SELECT id, label, base_url, enabled FROM '.$this->tableNames->resolve('sync_remotes').' ORDER BY label ASC',
			);
		} catch (\Throwable) {
			return [];
		}

		$channels = [];
		foreach ($rows as $row) {
			$channels[] = [
				'key' => 'sync_remote:'.$row['label'],
				'type' => 'integration',
				'name' => 'Sync Remote: '.$row['label'],
				'destination' => (string) $row['base_url'],
				'enabled' => (bool) $row['enabled'],
			];
		}

		return $channels;
	}
}
