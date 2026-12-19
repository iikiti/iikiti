<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Controller\Api;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Crypto\VapidJwtSigner;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Entity\WebPushCampaign;
use iikiti\Extension\WebPush\Entity\WebPushSubscription;
use iikiti\Extension\WebPush\Entity\WebPushTopic;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\Message\DispatchWebPushCampaignMessage;
use iikiti\Extension\WebPush\OutboundRegistry\WebPushOutboundChannelProvider;
use iikiti\Extension\WebPush\Pipeline\SendWebPushNotificationActionHandler;
use iikiti\Extension\WebPush\Repository\WebPushCampaignRepository;
use iikiti\Extension\WebPush\Repository\WebPushSubscriptionRepository;
use iikiti\Extension\WebPush\Repository\WebPushTopicRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/web-push')]
final class WebPushAdminController extends AbstractController
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteRepository $siteRepository,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly PluginActivationChecker $activationChecker,
		private readonly WebPushVapidKeyRepository $vapidKeyRepository,
		private readonly WebPushTopicRepository $topicRepository,
		private readonly WebPushSubscriptionRepository $subscriptionRepository,
		private readonly WebPushCampaignRepository $campaignRepository,
		private readonly VapidKeyManager $vapidKeyManager,
		private readonly VapidJwtSigner $jwtSigner,
		private readonly WebPushPayloadEncryptor $encryptor,
		private readonly WebPushSecretCipher $cipher,
		private readonly WebPushHttpDeliverer $deliverer,
		private readonly OutboundChannelRegistrar $outboundChannelRegistrar,
		private readonly WebPushOutboundChannelProvider $outboundChannelProvider,
		private readonly AuditRecorder $auditRecorder,
		private readonly MessageBusInterface $messageBus,
	) {
	}

	#[Route('/status', name: 'api_admin_web_push_status', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function status(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();

		$activeKey = $this->vapidKeyRepository->findActiveForSite($siteId);
		$activeSubs = $this->subscriptionRepository->countActiveForSite($siteId);
		$topicCount = count($this->topicRepository->findEnabledForSite($siteId));

		return $this->json([
			'siteId' => $siteId,
			'vapidConfigured' => null !== $activeKey,
			'vapidPublicKey' => $activeKey?->getPublicKey(),
			'vapidSubject' => $activeKey?->getSubject(),
			'activeSubscriptions' => $activeSubs,
			'enabledTopics' => $topicCount,
		]);
	}

	#[Route('/vapid/generate', name: 'api_admin_web_push_vapid_generate', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function generateVapid(Request $request): JsonResponse
	{
		return $this->handleVapidKey($request, false);
	}

	#[Route('/vapid/rotate', name: 'api_admin_web_push_vapid_rotate', methods: ['POST'])]
	#[IsGranted('ROLE_ADMIN')]
	public function rotateVapid(Request $request): JsonResponse
	{
		return $this->handleVapidKey($request, true);
	}

	#[Route('/topics', name: 'api_admin_web_push_topics_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listTopics(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$topics = $this->topicRepository->findBy(['siteId' => $siteId], ['name' => 'ASC']);

		return $this->json(array_map(static fn (WebPushTopic $t): array => self::serializeTopic($t), $topics));
	}

	#[Route('/topics', name: 'api_admin_web_push_topics_create', methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function createTopic(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();

		$data = $this->decodeJson($request);
		$slug = strtolower(trim((string) ($data['slug'] ?? '')));
		$name = trim((string) ($data['name'] ?? ''));

		if (1 !== preg_match('/^[a-z0-9][a-z0-9_-]{1,63}$/D', $slug) || '' === $name) {
			return $this->json(['error' => 'Valid slug and name are required.'], Response::HTTP_BAD_REQUEST);
		}

		if (null !== $this->topicRepository->findOneBy(['siteId' => $siteId, 'slug' => $slug])) {
			return $this->json(['error' => sprintf('Topic slug "%s" already exists on this site.', $slug)], Response::HTTP_CONFLICT);
		}

		$category = (string) ($data['consentCategory'] ?? ConsentCategory::MARKETING);
		if (!in_array($category, [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL], true)) {
			$category = ConsentCategory::MARKETING;
		}

		$topic = new WebPushTopic($siteId, $slug, mb_substr($name, 0, 120), $category);
		$topic->setDescription(isset($data['description']) ? (string) $data['description'] : null);
		$topic->setIsDefault((bool) ($data['isDefault'] ?? false));
		$topic->setEnabled((bool) ($data['enabled'] ?? true));
		if (is_array($data['autoPublishContentTypes'] ?? null)) {
			$topic->setAutoPublishContentTypes(array_values(array_map('strval', $data['autoPublishContentTypes'])));
		}

		try {
			$this->entityManager->persist($topic);
			$this->entityManager->flush();
		} catch (UniqueConstraintViolationException) {
			return $this->json(['error' => sprintf('Topic slug "%s" already exists on this site.', $slug)], Response::HTTP_CONFLICT);
		}

		$this->auditRecorder->record(
			summary: sprintf('Created Web Push topic "%s"', $topic->getSlug()),
			action: 'web_push_topic_saved',
			objectType: 'web_push_topic',
			objectId: $topic->getId(),
			siteId: $siteId,
		);
		foreach ($this->outboundChannelProvider->getRegisteredChannels($siteId) as $channel) {
			$this->outboundChannelRegistrar->register($channel);
		}

		return $this->json(self::serializeTopic($topic), Response::HTTP_CREATED);
	}

	#[Route('/topics/{id}', name: 'api_admin_web_push_topics_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function updateTopic(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$topic = $this->topicRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $topic) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$data = $this->decodeJson($request);
		if (isset($data['name']) && '' !== trim((string) $data['name'])) {
			$topic->setName(mb_substr(trim((string) $data['name']), 0, 120));
		}
		if (array_key_exists('description', $data)) {
			$topic->setDescription(null !== $data['description'] ? (string) $data['description'] : null);
		}
		if (isset($data['consentCategory']) && in_array($data['consentCategory'], [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL], true)) {
			$topic->setConsentCategory($data['consentCategory']);
		}
		if (array_key_exists('isDefault', $data)) {
			$topic->setIsDefault((bool) $data['isDefault']);
		}
		if (array_key_exists('enabled', $data)) {
			$topic->setEnabled((bool) $data['enabled']);
		}
		if (is_array($data['autoPublishContentTypes'] ?? null)) {
			$topic->setAutoPublishContentTypes(array_values(array_map('strval', $data['autoPublishContentTypes'])));
		}
		$topic->touch();
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated Web Push topic "%s"', $topic->getSlug()),
			action: 'web_push_topic_saved',
			objectType: 'web_push_topic',
			objectId: $id,
			siteId: $siteId,
		);
		foreach ($this->outboundChannelProvider->getRegisteredChannels($siteId) as $channel) {
			$this->outboundChannelRegistrar->register($channel);
		}

		return $this->json(self::serializeTopic($topic));
	}

	#[Route('/topics/{id}', name: 'api_admin_web_push_topics_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function deleteTopic(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$topic = $this->topicRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $topic) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$slug = $topic->getSlug();
		$this->entityManager->remove($topic);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Deleted Web Push topic "%s"', $slug),
			action: 'web_push_topic_deleted',
			objectType: 'web_push_topic',
			objectId: $id,
			siteId: $siteId,
		);
		foreach ($this->outboundChannelProvider->getRegisteredChannels($siteId) as $channel) {
			$this->outboundChannelRegistrar->register($channel);
		}

		return $this->json(['deleted' => true]);
	}

	#[Route('/subscriptions', name: 'api_admin_web_push_subscriptions_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listSubscriptions(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$afterId = $request->query->getInt('afterId', 0);
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');

		$params = ['siteId' => $siteId];
		$cursorClause = '';
		if ($afterId > 0) {
			$cursorClause = ' AND id < :afterId';
			$params['afterId'] = $afterId;
		}

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, user_id, endpoint, locale, consent_categories, user_agent_family, status, failure_count, last_success_at, created_at
				 FROM %s
				 WHERE site_id = :siteId%s
				 ORDER BY id DESC
				 LIMIT 100',
				$subsTable,
				$cursorClause,
			),
			$params,
		);

		$masked = array_map(static function (array $row): array {
			$ep = $row['endpoint'];
			$origin = UriHelper::extractOrigin($ep, ['https', 'http']) ?? 'https://invalid';
			$tail = strlen($ep) > 8 ? substr($ep, -8) : $ep;
			$decodedCats = json_decode((string) $row['consent_categories'], true);

			return [
				'id' => (int) $row['id'],
				'userId' => null !== $row['user_id'] ? (int) $row['user_id'] : null,
				'endpointMasked' => $origin.'/…'.$tail,
				'locale' => $row['locale'],
				'consentCategories' => is_array($decodedCats) ? $decodedCats : [],
				'userAgentFamily' => $row['user_agent_family'],
				'status' => $row['status'],
				'failureCount' => (int) $row['failure_count'],
				'lastSuccessAt' => $row['last_success_at'],
				'createdAt' => $row['created_at'],
			];
		}, $rows);

		return $this->json($masked);
	}

	#[Route('/subscriptions/{id}', name: 'api_admin_web_push_subscriptions_delete', requirements: ['id' => '\d+'], methods: ['DELETE'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function revokeSubscription(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');

		$affected = $this->connection->transactional(function () use ($subsTable, $subTopicsTable, $id, $siteId): int {
			$rows = (int) $this->connection->executeStatement(
				sprintf('UPDATE %s SET status = \'revoked\', updated_at = NOW() WHERE id = :id AND site_id = :siteId', $subsTable),
				['id' => $id, 'siteId' => $siteId],
			);
			if ($rows > 0) {
				$this->connection->executeStatement(
					sprintf('DELETE FROM %s WHERE subscription_id = :id', $subTopicsTable),
					['id' => $id],
				);
			}

			return $rows;
		});

		if (0 === $affected) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$this->auditRecorder->record(
			summary: sprintf('Revoked Web Push subscription #%d', $id),
			action: 'web_push_subscription_revoked',
			objectType: 'web_push_subscription',
			objectId: $id,
			siteId: $siteId,
		);

		return $this->json(['revoked' => true]);
	}

	#[Route('/subscriptions/{id}/test', name: 'api_admin_web_push_subscriptions_test', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function testSubscription(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();

		$sub = $this->subscriptionRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $sub) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}
		if (WebPushSubscription::STATUS_ACTIVE !== $sub->getStatus()) {
			return $this->json(['error' => 'Subscription is not active.'], Response::HTTP_CONFLICT);
		}

		$key = null !== $sub->getVapidKeyId() ?
			$this->vapidKeyRepository->find($sub->getVapidKeyId()) :
			$this->vapidKeyRepository->findActiveForSite($siteId);
		if (!$key instanceof WebPushVapidKey) {
			return $this->json(['error' => 'No usable VAPID key configured for this site.'], Response::HTTP_CONFLICT);
		}

		$data = $this->decodeJson($request);
		$rawTitle = mb_substr(trim((string) ($data['title'] ?? 'Test notification')), 0, 120);
		$title = '' !== $rawTitle ? $rawTitle : 'Test notification';
		$rawBody = mb_substr(trim((string) ($data['body'] ?? 'Web Push is configured correctly.')), 0, 300);
		$body = '' !== $rawBody ? $rawBody : 'Web Push is configured correctly.';

		$privatePem = '';
		$authSecret = '';
		try {
			$privatePem = $this->vapidKeyManager->decryptPrivateKey($key);
			$authSecret = $this->cipher->decrypt($siteId, 'sub_auth', $sub->getAuthTokenEncrypted());
			$payload = json_encode(['title' => $title, 'body' => $body, 'data' => ['url' => '/']], JSON_THROW_ON_ERROR);
			$encrypted = $this->encryptor->encrypt($payload, $sub->getP256dh(), $authSecret);
			$authHeader = $this->jwtSigner->signAuthorizationHeader(
				$sub->getEndpoint(),
				$key->getSubject(),
				$key->getPublicKey(),
				$privatePem,
			);
		} finally {
			if ('' !== $privatePem) {
				sodium_memzero($privatePem);
			}
			if ('' !== $authSecret) {
				sodium_memzero($authSecret);
			}
		}

		$results = $this->deliverer->sendBatch([
			$id => [
				'endpoint' => $sub->getEndpoint(),
				'authorization' => $authHeader,
				'body' => $encrypted,
				'ttl' => 300,
				'urgency' => 'normal',
			],
		]);
		$result = $results[$id];

		$this->auditRecorder->record(
			summary: sprintf('Sent test Web Push to subscription #%d (%s)', $id, $result->outcome),
			action: 'web_push_test_sent',
			objectType: 'web_push_subscription',
			objectId: $id,
			details: ['outcome' => $result->outcome, 'http_status' => $result->httpStatus],
			siteId: $siteId,
		);

		return $this->json([
			'outcome' => $result->outcome,
			'httpStatus' => $result->httpStatus,
			'error' => $result->errorExcerpt,
		]);
	}

	#[Route('/campaigns', name: 'api_admin_web_push_campaigns_list', methods: ['GET'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function listCampaigns(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$campaigns = $this->campaignRepository->findForSite($siteId, 50);

		return $this->json(array_map(static fn (WebPushCampaign $c): array => $c->toArray(), $campaigns));
	}

	#[Route('/campaigns', name: 'api_admin_web_push_campaigns_create', methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function createCampaign(Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$data = $this->decodeJson($request);

		$title = trim((string) ($data['title'] ?? ''));
		$body = trim((string) ($data['body'] ?? ''));
		$clickUrl = SendWebPushNotificationActionHandler::sanitizeCampaignUrl((string) ($data['clickUrl'] ?? '/'));

		if ('' === $title || '' === $body || null === $clickUrl) {
			return $this->json(['error' => 'Title, body, and a valid clickUrl are required.'], Response::HTTP_BAD_REQUEST);
		}

		$category = (string) ($data['consentCategory'] ?? ConsentCategory::MARKETING);
		if (!in_array($category, [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL], true)) {
			$category = ConsentCategory::MARKETING;
		}

		$targetTopicIds = [];
		if (is_array($data['targetTopicIds'] ?? null)) {
			$requestedIds = array_values(array_unique(array_filter(array_map('intval', $data['targetTopicIds']), static fn (int $i): bool => $i > 0)));
			$validationError = $this->validateCampaignTopics($siteId, $requestedIds, $category);
			if (null !== $validationError) {
				return $validationError;
			}
			$targetTopicIds = $requestedIds;
		}

		$campaign = new WebPushCampaign($siteId, mb_substr($title, 0, 120), mb_substr($body, 0, 300), $clickUrl);
		$campaign->setIconUrl(isset($data['iconUrl']) && '' !== $data['iconUrl'] ? SendWebPushNotificationActionHandler::sanitizeCampaignUrl((string) $data['iconUrl']) : null);
		$campaign->setBadgeUrl(isset($data['badgeUrl']) && '' !== $data['badgeUrl'] ? SendWebPushNotificationActionHandler::sanitizeCampaignUrl((string) $data['badgeUrl']) : null);
		$campaign->setImageUrl(isset($data['imageUrl']) && '' !== $data['imageUrl'] ? SendWebPushNotificationActionHandler::sanitizeCampaignUrl((string) $data['imageUrl']) : null);
		$campaign->setUrgency((string) ($data['urgency'] ?? 'normal'));
		$campaign->setConsentCategory($category);
		$campaign->setTargetTopicIds($targetTopicIds);
		if (is_array($data['segmentRules'] ?? null)) {
			$campaign->setSegmentRules($data['segmentRules']);
		}

		$user = $this->getUser();
		if ($user instanceof User && null !== $user->getId()) {
			$campaign->setCreatedBy((int) $user->getId());
		}

		if (isset($data['scheduledAt']) && is_string($data['scheduledAt']) && '' !== $data['scheduledAt']) {
			try {
				$campaign->setScheduledAt(new \DateTimeImmutable($data['scheduledAt']));
				$campaign->setStatus(WebPushCampaign::STATUS_SCHEDULED);
			} catch (\Exception) {
				return $this->json(['error' => 'Invalid scheduledAt timestamp.'], Response::HTTP_BAD_REQUEST);
			}
		}

		$this->entityManager->persist($campaign);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Created Web Push campaign #%d ("%s")', (int) $campaign->getId(), $campaign->getTitle()),
			action: 'web_push_campaign_created',
			objectType: 'web_push_campaign',
			objectId: $campaign->getId(),
			siteId: $siteId,
		);

		return $this->json($campaign->toArray(), Response::HTTP_CREATED);
	}

	#[Route('/campaigns/{id}', name: 'api_admin_web_push_campaigns_update', requirements: ['id' => '\d+'], methods: ['PUT'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function updateCampaign(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$campaign = $this->campaignRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (null === $campaign) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}
		if (!in_array($campaign->getStatus(), [WebPushCampaign::STATUS_DRAFT, WebPushCampaign::STATUS_SCHEDULED], true)) {
			return $this->json(['error' => 'Only draft or scheduled campaigns can be edited.'], Response::HTTP_CONFLICT);
		}

		$data = $this->decodeJson($request);
		if (isset($data['title']) && '' !== trim((string) $data['title'])) {
			$campaign->setTitle(mb_substr(trim((string) $data['title']), 0, 120));
		}
		if (isset($data['body']) && '' !== trim((string) $data['body'])) {
			$campaign->setBody(mb_substr(trim((string) $data['body']), 0, 300));
		}
		if (isset($data['clickUrl'])) {
			$sanitized = SendWebPushNotificationActionHandler::sanitizeCampaignUrl((string) $data['clickUrl']);
			if (null === $sanitized) {
				return $this->json(['error' => 'Invalid clickUrl.'], Response::HTTP_BAD_REQUEST);
			}
			$campaign->setClickUrl($sanitized);
		}

		$category = isset($data['consentCategory']) && in_array($data['consentCategory'], [ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL], true) ?
			$data['consentCategory'] :
			$campaign->getConsentCategory();
		$targetTopicIds = is_array($data['targetTopicIds'] ?? null) ?
			array_values(array_unique(array_filter(array_map('intval', $data['targetTopicIds']), static fn (int $i): bool => $i > 0))) :
			$campaign->getTargetTopicIds();

		$validationError = $this->validateCampaignTopics($siteId, $targetTopicIds, $category);
		if (null !== $validationError) {
			return $validationError;
		}
		$campaign->setConsentCategory($category);
		$campaign->setTargetTopicIds($targetTopicIds);

		if (isset($data['urgency'])) {
			$campaign->setUrgency((string) $data['urgency']);
		}
		if (is_array($data['segmentRules'] ?? null)) {
			$campaign->setSegmentRules($data['segmentRules']);
		}
		$campaign->touch();
		$this->entityManager->flush();

		return $this->json($campaign->toArray());
	}

	#[Route('/campaigns/{id}/send', name: 'api_admin_web_push_campaigns_send', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function sendCampaign(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();

		if (null === $this->vapidKeyRepository->findActiveForSite($siteId)) {
			return $this->json(['error' => 'No active VAPID key is configured for this site.'], Response::HTTP_CONFLICT);
		}

		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');
		$updated = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET status = \'queued\', updated_at = NOW() WHERE id = :id AND site_id = :siteId AND status IN (\'draft\', \'scheduled\')',
				$campaignsTable,
			),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $updated) {
			return $this->json(['error' => 'Campaign not found or cannot be sent in its current status.'], Response::HTTP_CONFLICT);
		}

		$this->auditRecorder->record(
			summary: sprintf('Queued Web Push campaign #%d for delivery', $id),
			action: 'web_push_campaign_sent',
			objectType: 'web_push_campaign',
			objectId: $id,
			siteId: $siteId,
		);

		$this->messageBus->dispatch(new DispatchWebPushCampaignMessage($id, $siteId));

		$campaign = $this->campaignRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);

		return $this->json($campaign?->toArray() ?? ['id' => $id, 'status' => 'queued']);
	}

	#[Route('/campaigns/{id}/cancel', name: 'api_admin_web_push_campaigns_cancel', requirements: ['id' => '\d+'], methods: ['POST'])]
	#[IsGranted('ROLE_SITE_MANAGER')]
	public function cancelCampaign(int $id, Request $request): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();

		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');
		$updated = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET status = \'cancelled\', updated_at = NOW() WHERE id = :id AND site_id = :siteId AND status IN (\'draft\', \'scheduled\', \'queued\')',
				$campaignsTable,
			),
			['id' => $id, 'siteId' => $siteId],
		);
		if (0 === $updated) {
			return $this->json(['error' => 'Campaign not found or can no longer be cancelled.'], Response::HTTP_CONFLICT);
		}

		$this->auditRecorder->record(
			summary: sprintf('Cancelled Web Push campaign #%d', $id),
			action: 'web_push_campaign_cancelled',
			objectType: 'web_push_campaign',
			objectId: $id,
			siteId: $siteId,
		);

		$campaign = $this->campaignRepository->findOneBy(['id' => $id, 'siteId' => $siteId]);

		return $this->json($campaign?->toArray() ?? ['id' => $id, 'status' => 'cancelled']);
	}

	private function handleVapidKey(Request $request, bool $rotate): JsonResponse
	{
		$resolved = $this->resolveAuthorizedSite($request);
		if ($resolved instanceof JsonResponse) {
			return $resolved;
		}
		$siteId = (int) $resolved->getId();
		$data = $this->decodeJson($request);
		$subject = trim((string) ($data['subject'] ?? ''));

		if (!VapidKeyManager::isValidSubject($subject)) {
			return $this->json(['error' => 'Subject must be a valid mailto: address or https:// URL.'], Response::HTTP_BAD_REQUEST);
		}

		$key = $this->vapidKeyManager->generate($siteId, $subject, $rotate);

		return $this->json([
			'id' => $key->getId(),
			'siteId' => $key->getSiteId(),
			'publicKey' => $key->getPublicKey(),
			'subject' => $key->getSubject(),
			'status' => $key->getStatus(),
		]);
	}

	/**
	 * Resolves and authorizes the target Site, failing closed on missing context,
	 * inactive plugin, or unauthorized cross-site access.
	 */
	private function resolveAuthorizedSite(Request $request): Site|JsonResponse
	{
		$requestedId = $request->query->getInt('siteId', 0);
		$site = null;
		if ($requestedId > 0) {
			$site = $this->siteRepository->find($requestedId);
		} elseif (SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (!$site instanceof Site || null === $site->getId()) {
			return $this->json(['error' => 'A valid site context is required.'], Response::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site)) {
			return $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN);
		}

		if (!$this->activationChecker->isActive(WebPushConsentDeclarationProvider::PLUGIN_SLUG, (string) $site->getId())) {
			return $this->json(['error' => 'iikiti-web-push plugin is not active for this site.'], Response::HTTP_NOT_FOUND);
		}

		return $site;
	}

	/** @param list<int> $topicIds */
	private function validateCampaignTopics(int $siteId, array $topicIds, string $consentCategory): ?JsonResponse
	{
		if ([] === $topicIds) {
			return null;
		}

		$topicsTable = $this->tableNames->resolve('web_push_topics');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, slug, consent_category, enabled FROM %s WHERE site_id = :siteId AND id IN (:ids)', $topicsTable),
			['siteId' => $siteId, 'ids' => $topicIds],
			['ids' => ArrayParameterType::INTEGER],
		);
		$foundIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
		$missing = array_values(array_diff($topicIds, $foundIds));
		if ([] !== $missing) {
			return $this->json(['error' => sprintf('Unknown or foreign topic ID(s): %s.', implode(', ', $missing))], Response::HTTP_BAD_REQUEST);
		}

		if (ConsentCategory::FUNCTIONAL === $consentCategory) {
			foreach ($rows as $row) {
				if (ConsentCategory::MARKETING === $row['consent_category']) {
					return $this->json([
						'error' => sprintf('Topic "%s" requires marketing consent and cannot be targeted by a functional campaign.', (string) $row['slug']),
					], Response::HTTP_UNPROCESSABLE_ENTITY);
				}
			}
		}

		return null;
	}

	/** @return array<string, mixed> */
	private static function serializeTopic(WebPushTopic $t): array
	{
		return [
			'id' => $t->getId(),
			'slug' => $t->getSlug(),
			'name' => $t->getName(),
			'description' => $t->getDescription(),
			'consentCategory' => $t->getConsentCategory(),
			'isDefault' => $t->isDefault(),
			'autoPublishContentTypes' => $t->getAutoPublishContentTypes(),
			'enabled' => $t->isEnabled(),
		];
	}

	/** @return array<string, mixed> */
	private function decodeJson(Request $request): array
	{
		try {
			$decoded = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return [];
		}

		return is_array($decoded) ? $decoded : [];
	}
}
