<?php

declare(strict_types=1);

namespace iikiti\Extension\SpamAkismet\OutboundRegistry;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final readonly class AkismetOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-spam-akismet';
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$table = $this->tableNames->resolve('akismet_site_configs');
		$where = '';
		$params = [];
		if (null !== $siteId && $siteId > 0) {
			$where = 'WHERE site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		try {
			$rows = $this->connection->fetchAllAssociative(
				sprintf('SELECT site_id, enabled, blog_url, last_verified_at FROM %s %s ORDER BY site_id ASC', $table, $where),
				$params,
			);
		} catch (\Throwable) {
			return [];
		}

		$channels = [];
		foreach ($rows as $row) {
			$sid = (int) $row['site_id'];
			$channels[] = new OutboundChannelDescriptor(
				siteId: $sid,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: 'iikiti-spam-akismet',
				externalKey: 'akismet-site-'.$sid,
				name: 'Akismet Anti-Spam API',
				scope: 'site',
				enabled: filter_var($row['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
				providerKey: 'akismet',
				targetSummary: 'https://rest.akismet.com/1.1/',
				adminUrl: '/admin/spam/akismet',
				lastStatus: null !== ($row['last_verified_at'] ?? null) ? 'verified' : 'unverified',
			);
		}

		return $channels;
	}
}
