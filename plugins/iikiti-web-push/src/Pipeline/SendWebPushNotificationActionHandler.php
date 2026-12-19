<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Pipeline;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Model\PipelineNodeContext;
use iikiti\CMS\Pipeline\Model\PipelineNodeResult;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Entity\WebPushCampaign;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use iikiti\Extension\WebPush\Repository\WebPushTopicRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class SendWebPushNotificationActionHandler implements PipelineActionHandlerInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private PluginActivationChecker $activationChecker,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private WebPushTopicRepository $topicRepository,
		private AuditRecorder $auditRecorder,
		private MessageBusInterface $messageBus,
	) {
	}

	public function execute(PipelineNodeContext $context): PipelineNodeResult
	{
		$siteId = $context->siteId;
		if ($siteId <= 0 || !$this->activationChecker->isActive(WebPushConsentDeclarationProvider::PLUGIN_SLUG, (string) $siteId)) {
			return PipelineNodeResult::continue([
				'campaign_id' => 0,
				'status' => 'skipped_inactive',
				'dispatched' => false,
			]);
		}

		$activeKey = $this->vapidKeyRepository->findActiveForSite($siteId);
		if (null === $activeKey) {
			return PipelineNodeResult::throwError('web_push_no_vapid_key', 'No active VAPID key is configured for this site.');
		}

		$title = trim((string) ($context->inputs['title'] ?? $context->config['title'] ?? ''));
		$body = trim((string) ($context->inputs['body'] ?? $context->config['body'] ?? ''));
		if ('' === $title || '' === $body) {
			return PipelineNodeResult::throwError('web_push_invalid_payload', 'Web Push title and body are required.');
		}

		$rawClickUrl = (string) ($context->inputs['click_url'] ?? $context->config['click_url'] ?? '/');
		$clickUrl = self::sanitizeCampaignUrl($rawClickUrl) ?? '/';

		$iconUrl = self::sanitizeNullableUrl($context->inputs['icon_url'] ?? $context->config['icon_url'] ?? null);
		$imageUrl = self::sanitizeNullableUrl($context->inputs['image_url'] ?? $context->config['image_url'] ?? null);
		$urgency = (string) ($context->inputs['urgency'] ?? $context->config['urgency'] ?? 'normal');

		// Resolve topic_slugs scoped to this site and fail closed on unknown slugs.
		$rawSlugs = $context->inputs['topic_slugs'] ?? $context->config['topic_slugs'] ?? [];
		$slugs = [];
		if (is_array($rawSlugs)) {
			foreach ($rawSlugs as $slug) {
				$s = trim((string) $slug);
				if ('' !== $s) {
					$slugs[] = $s;
				}
			}
		}
		$slugs = array_values(array_unique($slugs));

		$targetTopicIds = [];
		$resolvedTopics = [];
		if ([] !== $slugs) {
			$resolvedTopics = $this->topicRepository->findEnabledBySlugs($siteId, $slugs);
			$foundSlugs = array_map(static fn ($t): string => $t->getSlug(), $resolvedTopics);
			$missing = array_values(array_diff($slugs, $foundSlugs));
			if ([] !== $missing) {
				return PipelineNodeResult::throwError(
					'web_push_unknown_topics',
					sprintf('Unknown or disabled Web Push topic(s): %s.', implode(', ', $missing)),
				);
			}
			foreach ($resolvedTopics as $topic) {
				if (null !== $topic->getId()) {
					$targetTopicIds[] = $topic->getId();
				}
			}
		}

		$consentCategory = (string) ($context->config['consent_category'] ?? ConsentCategory::MARKETING);
		if (!in_array($consentCategory, [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL], true)) {
			$consentCategory = ConsentCategory::MARKETING;
		}

		// Prevent downgrading any marketing topic to functional consent.
		if (ConsentCategory::FUNCTIONAL === $consentCategory) {
			foreach ($resolvedTopics as $topic) {
				if (ConsentCategory::MARKETING === $topic->getConsentCategory()) {
					return PipelineNodeResult::throwError(
						'web_push_consent_downgrade',
						sprintf('Topic "%s" requires marketing consent and cannot be sent as functional.', $topic->getSlug()),
					);
				}
			}
		}

		$segmentRules = [];
		$rawUserId = $context->inputs['user_id'] ?? $context->config['user_id'] ?? null;
		if (null !== $rawUserId && '' !== $rawUserId) {
			$userId = is_int($rawUserId) ? $rawUserId : (is_numeric($rawUserId) ? (int) $rawUserId : 0);
			if ($userId <= 0) {
				return PipelineNodeResult::throwError('web_push_invalid_user_id', 'Target user_id must be a positive integer.');
			}
			$segmentRules['user_ids'] = [$userId];
		}

		$rawTags = $context->inputs['tags'] ?? $context->config['tags'] ?? [];
		if (is_array($rawTags)) {
			$tags = array_values(array_unique(array_filter(array_map('strval', $rawTags), static fn (string $t): bool => '' !== trim($t))));
			if ([] !== $tags) {
				$segmentRules['tags'] = $tags;
			}
		}

		$campaign = new WebPushCampaign(
			siteId: $siteId,
			title: mb_substr($title, 0, 120),
			body: mb_substr($body, 0, 300),
			clickUrl: $clickUrl,
		);
		$campaign->setIconUrl($iconUrl);
		$campaign->setImageUrl($imageUrl);
		$campaign->setUrgency($urgency);
		$campaign->setConsentCategory($consentCategory);
		$campaign->setTargetTopicIds($targetTopicIds);
		$campaign->setSegmentRules($segmentRules);
		$campaign->setSourceType(WebPushCampaign::SOURCE_PIPELINE);
		$campaign->setStatus(WebPushCampaign::STATUS_QUEUED);

		$this->entityManager->persist($campaign);
		$this->entityManager->flush();

		$campaignId = (int) $campaign->getId();

		$this->auditRecorder->record(
			summary: sprintf('Queued Web Push campaign #%d from pipeline node %s', $campaignId, $context->nodeId),
			action: 'web_push_campaign_created',
			objectType: 'web_push_campaign',
			objectId: $campaignId,
			details: [
				'source_type' => WebPushCampaign::SOURCE_PIPELINE,
				'node_id' => $context->nodeId,
				'pipeline_run_id' => $context->metadata['pipeline_run_id'] ?? $context->metadata['run_id'] ?? null,
				'consent_category' => $consentCategory,
				'topic_slugs' => $slugs,
			],
			siteId: $siteId,
			actorType: 'system',
		);

		$this->messageBus->dispatch(new DispatchWebPushCampaignMessage($campaignId, $siteId));

		return PipelineNodeResult::continue([
			'campaign_id' => $campaignId,
			'status' => WebPushCampaign::STATUS_QUEUED,
			'dispatched' => true,
		]);
	}

	public static function sanitizeCampaignUrl(string $rawUrl): ?string
	{
		$trimmed = trim($rawUrl);
		if ('' === $trimmed) {
			return null;
		}
		if (UriHelper::isSafeInternalPath($trimmed)) {
			return $trimmed;
		}

		$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['https'], allowCredentials: false, allowFragment: true);

		return $parsed?->toAsciiString();
	}

	private static function sanitizeNullableUrl(mixed $value): ?string
	{
		if (!is_string($value) || '' === trim($value)) {
			return null;
		}

		return self::sanitizeCampaignUrl($value);
	}
}
