<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\EventSubscriber;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Entity\WebPushCampaign;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use iikiti\Extension\WebPush\Pipeline\SendWebPushNotificationActionHandler;
use iikiti\Extension\WebPush\Repository\WebPushTopicRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class WebPushEditorialPublishSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private PluginActivationChecker $activationChecker,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private WebPushTopicRepository $topicRepository,
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private AuditRecorder $auditRecorder,
		private MessageBusInterface $messageBus,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::PUBLISHED => 'onContentPublished',
		];
	}

	public function onContentPublished(ContentPublishingEvent $event): void
	{
		$siteId = $event->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(WebPushConsentDeclarationProvider::PLUGIN_SLUG, (string) $siteId)) {
			return;
		}

		if (null === $this->vapidKeyRepository->findActiveForSite($siteId)) {
			return;
		}

		$objectType = strtolower($event->objectType);
		$topics = $this->topicRepository->findEnabledForSite($siteId);
		$matchedTopicIds = [];
		$requiresMarketing = false;

		foreach ($topics as $topic) {
			$autoTypes = array_map('strtolower', $topic->getAutoPublishContentTypes());
			if (in_array($objectType, $autoTypes, true) || in_array('*', $autoTypes, true)) {
				if (null !== $topic->getId()) {
					$matchedTopicIds[] = $topic->getId();
				}
				if (ConsentCategory::MARKETING === $topic->getConsentCategory()) {
					$requiresMarketing = true;
				}
			}
		}

		if ([] === $matchedTopicIds) {
			return;
		}

		$rawTitle = trim($event->title ?? '');
		$title = '' !== $rawTitle ? mb_substr($rawTitle, 0, 120) : 'New update';
		$body = sprintf('New %s published.', $objectType);
		$slug = trim($event->slug ?? '');
		$clickUrl = SendWebPushNotificationActionHandler::sanitizeCampaignUrl('' !== $slug ? '/'.ltrim($slug, '/') : '/') ?? '/';
		$consentCategory = $requiresMarketing ? ConsentCategory::MARKETING : ConsentCategory::FUNCTIONAL;

		// Use DBAL ON CONFLICT DO NOTHING so concurrent/re-publishes never close Doctrine's EntityManager.
		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');
		$insertedId = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (
					site_id, title, body, click_url, actions_json, ttl_seconds, urgency,
					consent_category, target_topic_ids, segment_rules, source_type, source_object_id,
					status, total_targeted, sent_count, failed_count, expired_count, click_count,
					created_at, updated_at
				) VALUES (
					:siteId, :title, :body, :clickUrl, CAST(\'[]\' AS jsonb), 86400, \'normal\',
					:consentCategory, CAST(:topicIds AS jsonb), CAST(\'{}\' AS jsonb), :sourceType, :sourceObjectId,
					:status, 0, 0, 0, 0, 0,
					NOW(), NOW()
				)
				ON CONFLICT (site_id, source_object_id) WHERE source_type = \'editorial_auto\' AND source_object_id IS NOT NULL
				DO NOTHING
				RETURNING id',
				$campaignsTable,
			),
			[
				'siteId' => $siteId,
				'title' => $title,
				'body' => $body,
				'clickUrl' => $clickUrl,
				'consentCategory' => $consentCategory,
				'topicIds' => json_encode(array_values(array_unique($matchedTopicIds)), JSON_THROW_ON_ERROR),
				'sourceType' => WebPushCampaign::SOURCE_EDITORIAL_AUTO,
				'sourceObjectId' => $event->objectId,
				'status' => WebPushCampaign::STATUS_QUEUED,
			],
		);

		if (false === $insertedId || null === $insertedId) {
			return;
		}

		$campaignId = (int) $insertedId;
		$this->auditRecorder->record(
			summary: sprintf('Queued editorial auto-push campaign #%d for %s #%d', $campaignId, $objectType, $event->objectId),
			action: 'web_push_campaign_created',
			objectType: 'web_push_campaign',
			objectId: $campaignId,
			details: [
				'source_type' => WebPushCampaign::SOURCE_EDITORIAL_AUTO,
				'source_object_id' => $event->objectId,
				'object_type' => $objectType,
			],
			siteId: $siteId,
			actorType: 'system',
		);

		$this->messageBus->dispatch(new DispatchWebPushCampaignMessage($campaignId, $siteId));
	}
}
