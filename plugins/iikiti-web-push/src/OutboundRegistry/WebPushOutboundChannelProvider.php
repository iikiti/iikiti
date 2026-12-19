<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\OutboundRegistry;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelAssignmentDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;

final readonly class WebPushOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	public function getPluginSlug(): string
	{
		return WebPushConsentDeclarationProvider::PLUGIN_SLUG;
	}

	public function getRegisteredChannels(?int $siteId = null): array
	{
		$criteria = ['status' => WebPushVapidKey::STATUS_ACTIVE];
		if (null !== $siteId) {
			$criteria['siteId'] = $siteId;
		}

		$keys = $this->vapidKeyRepository->findBy($criteria);
		if ([] === $keys) {
			return [];
		}

		$siteIds = array_values(array_unique(array_map(static fn (WebPushVapidKey $k): int => $k->getSiteId(), $keys)));

		// Batch-load enabled topics and active subscription counts across all sites (zero N+1s).
		$topicsTable = $this->tableNames->resolve('web_push_topics');
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');

		$topicRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, slug, name, consent_category, auto_publish_content_types, enabled
				 FROM %s
				 WHERE site_id IN (:siteIds) AND enabled = TRUE
				 ORDER BY name ASC',
				$topicsTable,
			),
			['siteIds' => $siteIds],
			['siteIds' => ArrayParameterType::INTEGER],
		);
		$topicsBySite = [];
		foreach ($topicRows as $row) {
			$topicsBySite[(int) $row['site_id']][] = $row;
		}

		$countRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT site_id, COUNT(*) AS cnt
				 FROM %s
				 WHERE site_id IN (:siteIds) AND status = \'active\'
				 GROUP BY site_id',
				$subsTable,
			),
			['siteIds' => $siteIds],
			['siteIds' => ArrayParameterType::INTEGER],
		);
		$countsBySite = [];
		foreach ($countRows as $row) {
			$countsBySite[(int) $row['site_id']] = (int) $row['cnt'];
		}

		$channels = [];
		foreach ($keys as $key) {
			$keySiteId = $key->getSiteId();
			$topics = $topicsBySite[$keySiteId] ?? [];
			$activeSubs = $countsBySite[$keySiteId] ?? 0;

			$assignments = [];
			foreach ($topics as $topic) {
				$topicSlug = (string) $topic['slug'];
				$topicName = (string) $topic['name'];
				$consentCat = (string) $topic['consent_category'];
				$enabled = (bool) $topic['enabled'];
				$assignments[] = new OutboundChannelAssignmentDescriptor(
					siteId: $keySiteId,
					assignedToType: 'web_push_topic',
					assignedToId: (string) $topic['id'],
					assignedToLabel: sprintf('%s (%s)', $topicName, $consentCat),
					assignedToUrl: '/web-push?tab=topics',
					enabled: $enabled,
				);
				$decodedAuto = json_decode((string) ($topic['auto_publish_content_types'] ?? '[]'), true);
				$autoTypes = is_array($decodedAuto) ? $decodedAuto : [];
				foreach ($autoTypes as $contentType) {
					$typeStr = (string) $contentType;
					$assignments[] = new OutboundChannelAssignmentDescriptor(
						siteId: $keySiteId,
						assignedToType: 'editorial_auto_push',
						assignedToId: $topicSlug.':'.$typeStr,
						assignedToLabel: sprintf('Auto-push %s → %s', $typeStr, $topicName),
						assignedToUrl: '/web-push?tab=topics',
						enabled: $enabled,
					);
				}
			}

			$channels[] = new OutboundChannelDescriptor(
				siteId: $keySiteId,
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: WebPushConsentDeclarationProvider::PLUGIN_SLUG,
				externalKey: 'vapid:site:'.$keySiteId,
				name: 'Web Push (VAPID)',
				scope: 'local',
				enabled: true,
				providerKey: 'vapid_web_push',
				targetSummary: sprintf('%d active subscriptions, %d topics', $activeSubs, count($topics)),
				adminUrl: '/web-push',
				assignments: $assignments,
			);
		}

		return $channels;
	}
}
