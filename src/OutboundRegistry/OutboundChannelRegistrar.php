<?php

declare(strict_types=1);

namespace iikiti\CMS\OutboundRegistry;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class OutboundChannelRegistrar
{
	/**
	 * @param iterable<OutboundChannelProviderInterface> $providers
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		#[AutowireIterator('iikiti.outbound_channel.provider')]
		private iterable $providers = [],
	) {
	}

	public function register(OutboundChannelDescriptor $channel): int
	{
		$regTable = $this->tableNames->resolve('outbound_channel_registrations');
		$id = (int) $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, channel_type, plugin_slug, external_key, name, scope, enabled, provider_key, target_summary, admin_url, last_status, updated_at)
				 VALUES (:siteId, :type, :plugin, :key, :name, :scope, :enabled, :provider, :summary, :url, :status, NOW())
				 ON CONFLICT (site_id, plugin_slug, channel_type, external_key) DO UPDATE
				 SET name = EXCLUDED.name, scope = EXCLUDED.scope, enabled = EXCLUDED.enabled, provider_key = EXCLUDED.provider_key,
				     target_summary = EXCLUDED.target_summary, admin_url = EXCLUDED.admin_url, last_status = EXCLUDED.last_status, updated_at = NOW()
				 RETURNING id',
				$regTable,
			),
			[
				'siteId' => $channel->siteId,
				'type' => $channel->channelType,
				'plugin' => mb_substr($channel->pluginSlug, 0, 80),
				'key' => mb_substr($channel->externalKey, 0, 128),
				'name' => mb_substr($channel->name, 0, 160),
				'scope' => $channel->scope,
				'enabled' => $channel->enabled ? 'true' : 'false',
				'provider' => mb_substr($channel->providerKey, 0, 64),
				'summary' => mb_substr($channel->targetSummary, 0, 255),
				'url' => $channel->adminUrl,
				'status' => $channel->lastStatus,
			],
		);

		$this->syncAssignments($id, $channel->assignments);

		return $id;
	}

	/**
	 * @param list<OutboundChannelAssignmentDescriptor> $assignments
	 */
	public function syncAssignments(int $registrationId, array $assignments): void
	{
		$assignTable = $this->tableNames->resolve('outbound_channel_assignments');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE registration_id = :regId', $assignTable),
			['regId' => $registrationId],
		);
		foreach ($assignments as $a) {
			$this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (registration_id, site_id, assigned_to_type, assigned_to_id, assigned_to_label, assigned_to_url, enabled, has_overrides, updated_at)
					 VALUES (:regId, :siteId, :type, :id, :label, :url, :enabled, :overrides, NOW())
					 ON CONFLICT (registration_id, assigned_to_type, assigned_to_id) DO UPDATE
					 SET assigned_to_label = EXCLUDED.assigned_to_label, assigned_to_url = EXCLUDED.assigned_to_url,
					     enabled = EXCLUDED.enabled, has_overrides = EXCLUDED.has_overrides, updated_at = NOW()',
					$assignTable,
				),
				[
					'regId' => $registrationId,
					'siteId' => $a->siteId,
					'type' => $a->assignedToType,
					'id' => $a->assignedToId,
					'label' => mb_substr($a->assignedToLabel, 0, 200),
					'url' => $a->assignedToUrl,
					'enabled' => $a->enabled ? 'true' : 'false',
					'overrides' => $a->hasOverrides ? 'true' : 'false',
				],
			);
		}
	}

	public function unregister(int $siteId, string $pluginSlug, string $channelType, string $externalKey): void
	{
		$regTable = $this->tableNames->resolve('outbound_channel_registrations');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE site_id = :siteId AND plugin_slug = :plugin AND channel_type = :type AND external_key = :key', $regTable),
			['siteId' => $siteId, 'plugin' => $pluginSlug, 'type' => $channelType, 'key' => $externalKey],
		);
	}

	public function syncAllProviders(?int $siteId = null): int
	{
		$regTable = $this->tableNames->resolve('outbound_channel_registrations');
		$count = 0;
		foreach ($this->providers as $provider) {
			$seenKeys = [];
			foreach ($provider->getRegisteredChannels($siteId) as $channel) {
				$this->register($channel);
				$seenKeys[$channel->siteId.'|'.$channel->channelType.'|'.$channel->externalKey] = true;
				++$count;
			}

			// Prune stale registrations for this provider that no longer exist.
			$where = 'plugin_slug = :plugin';
			$params = ['plugin' => $provider->getPluginSlug()];
			if (null !== $siteId) {
				$where .= ' AND site_id = :siteId';
				$params['siteId'] = $siteId;
			}
			$existing = $this->connection->fetchAllAssociative(
				sprintf('SELECT id, site_id, channel_type, external_key FROM %s WHERE %s', $regTable, $where),
				$params,
			);
			foreach ($existing as $row) {
				$key = ((int) $row['site_id']).'|'.((string) $row['channel_type']).'|'.((string) $row['external_key']);
				if (!isset($seenKeys[$key])) {
					$this->connection->executeStatement(sprintf('DELETE FROM %s WHERE id = :id', $regTable), ['id' => (int) $row['id']]);
				}
			}
		}

		return $count;
	}
}
