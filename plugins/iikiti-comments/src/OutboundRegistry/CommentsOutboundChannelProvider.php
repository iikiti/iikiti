<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\OutboundRegistry;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelAssignmentDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\Comments\CommentsBundle;

final readonly class CommentsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return CommentsBundle::PLUGIN_SLUG;
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];

		$params = [];
		$where = '';
		if (null !== $siteId) {
			$where = ' WHERE site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		$notifTable = $this->tableNames->resolve('comment_notification_rules');
		$notifRules = $this->connection->fetchAllAssociative('SELECT * FROM '.$notifTable.$where, $params);
		foreach ($notifRules as $rule) {
			$ruleSiteId = (int) $rule['site_id'];
			$channels[] = new OutboundChannelDescriptor(
				siteId: $ruleSiteId,
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: CommentsBundle::PLUGIN_SLUG,
				externalKey: 'comment_notif_'.$rule['id'],
				name: (string) ($rule['name'] ?? 'Comment Notification'),
				scope: 'local',
				enabled: (bool) ($rule['enabled'] ?? false),
				providerKey: 'smtp',
				targetSummary: (string) ($rule['recipient_mode'] ?? 'custom_emails'),
				adminUrl: '#/plugins/iikiti-comments/outbound',
				assignments: $this->buildAssignments($ruleSiteId, $rule['object_types'] ?? '[]'),
			);
		}

		$integTable = $this->tableNames->resolve('comment_integration_rules');
		$integRules = $this->connection->fetchAllAssociative('SELECT * FROM '.$integTable.$where, $params);
		foreach ($integRules as $rule) {
			$ruleSiteId = (int) $rule['site_id'];
			$channels[] = new OutboundChannelDescriptor(
				siteId: $ruleSiteId,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: CommentsBundle::PLUGIN_SLUG,
				externalKey: 'comment_integ_'.$rule['id'],
				name: (string) ($rule['name'] ?? 'Comment Integration'),
				scope: 'local',
				enabled: (bool) ($rule['enabled'] ?? false),
				providerKey: (string) ($rule['provider_key'] ?? 'custom'),
				targetSummary: (string) ($rule['provider_key'] ?? ''),
				adminUrl: '#/plugins/iikiti-comments/outbound',
				assignments: $this->buildAssignments($ruleSiteId, $rule['object_types'] ?? '[]'),
			);
		}

		return $channels;
	}

	/**
	 * @return list<OutboundChannelAssignmentDescriptor>
	 */
	private function buildAssignments(int $siteId, mixed $rawObjectTypes): array
	{
		$objectTypes = is_string($rawObjectTypes) ? json_decode($rawObjectTypes, true) : $rawObjectTypes;
		$assignments = [];
		if (is_array($objectTypes)) {
			foreach ($objectTypes as $type) {
				if (is_string($type) && '' !== $type) {
					$assignments[] = new OutboundChannelAssignmentDescriptor(
						siteId: $siteId,
						assignedToType: 'object_type',
						assignedToId: $type,
						assignedToLabel: $type,
					);
				}
			}
		}

		return $assignments;
	}
}
