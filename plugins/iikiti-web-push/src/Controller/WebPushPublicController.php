<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Controller;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Consent\ConsentCategory;
use iikiti\CMS\Consent\ConsentGateInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\WebPush\Consent\WebPushConsentDeclarationProvider;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Pipeline\WebPushPipelineTriggerProvider;
use iikiti\Extension\WebPush\Repository\WebPushTopicRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use iikiti\Extension\WebPush\Settings\WebPushSettingsSchemaProvider;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/_push')]
final class WebPushPublicController extends AbstractController
{
	public function __construct(
		private readonly PluginActivationChecker $activationChecker,
		private readonly ConsentGateInterface $consentGate,
		private readonly WebPushVapidKeyRepository $vapidKeyRepository,
		private readonly WebPushTopicRepository $topicRepository,
		private readonly WebPushSecretCipher $cipher,
		private readonly WebPushHttpDeliverer $deliverer,
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SettingsManager $settingsManager,
		private readonly AsyncPipelineDispatcher $pipelineDispatcher,
		#[Autowire(service: 'limiter.web_push_subscribe')]
		private readonly RateLimiterFactoryInterface $subscribeLimiter,
		#[Autowire(service: 'limiter.web_push_click')]
		private readonly RateLimiterFactoryInterface $clickLimiter,
	) {
	}

	#[Route('/sw.js', name: 'web_push_service_worker', methods: ['GET'])]
	public function serviceWorker(): Response
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return new Response('Not Found', Response::HTTP_NOT_FOUND);
		}

		$js = <<<'JS'
			'use strict';

			function urlBase64ToUint8Array(base64String) {
				var padding = '='.repeat((4 - (base64String.length % 4)) % 4);
				var base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
				var rawData = atob(base64);
				var outputArray = new Uint8Array(rawData.length);
				for (var i = 0; i < rawData.length; ++i) {
					outputArray[i] = rawData.charCodeAt(i);
				}
				return outputArray;
			}

			self.addEventListener('push', function (event) {
				if (!event.data) {
					return;
				}
				var payload = {};
				try {
					payload = event.data.json();
				} catch (e) {
					payload = { title: 'Notification', body: event.data.text() };
				}
				var title = typeof payload.title === 'string' && payload.title ? payload.title : 'Notification';
				var options = {
					body: typeof payload.body === 'string' ? payload.body : '',
					icon: typeof payload.icon === 'string' ? payload.icon : undefined,
					badge: typeof payload.badge === 'string' ? payload.badge : undefined,
					image: typeof payload.image === 'string' ? payload.image : undefined,
					data: payload.data && typeof payload.data === 'object' ? payload.data : {},
					actions: Array.isArray(payload.actions) ? payload.actions : [],
				};
				if (!options.data.actions && Array.isArray(options.actions)) {
					options.data.actions = options.actions;
				}
				event.waitUntil(self.registration.showNotification(title, options));
			});

			function safeTargetUrl(rawUrl) {
				try {
					var parsed = new URL(typeof rawUrl === 'string' && rawUrl ? rawUrl : '/', self.location.origin);
					if (parsed.protocol === 'https:') {
						return parsed.href;
					}
					if (parsed.protocol === 'http:' && parsed.origin === self.location.origin) {
						return parsed.href;
					}
				} catch (e) {
					// fall closed
				}
				return self.location.origin + '/';
			}

			self.addEventListener('notificationclick', function (event) {
				event.notification.close();
				var data = event.notification.data || {};
				var chosenUrl = data.url;
				if (event.action && Array.isArray(data.actions)) {
					for (var i = 0; i < data.actions.length; i++) {
						if (data.actions[i] && data.actions[i].action === event.action && data.actions[i].url) {
							chosenUrl = data.actions[i].url;
							break;
						}
					}
				}
				var targetUrl = safeTargetUrl(chosenUrl);
				var token = typeof data.click_token === 'string' ? data.click_token : '';

				var tasks = [];
				if (/^[A-Za-z0-9_-]{32,128}$/.test(token)) {
					tasks.push(
						fetch('/_push/click/' + encodeURIComponent(token), {
							method: 'POST',
							keepalive: true,
							credentials: 'same-origin',
						}).catch(function () {})
					);
				}
				tasks.push(self.clients.openWindow(targetUrl));
				event.waitUntil(Promise.all(tasks));
			});

			self.addEventListener('pushsubscriptionchange', function (event) {
				event.waitUntil(
					fetch('/_push/config', { credentials: 'same-origin' })
						.then(function (res) { return res.ok ? res.json() : null; })
						.then(function (cfg) {
							if (!cfg || !cfg.enabled || !cfg.vapidPublicKey) {
								return null;
							}
							return self.registration.pushManager.subscribe({
								userVisibleOnly: true,
								applicationServerKey: urlBase64ToUint8Array(cfg.vapidPublicKey),
							});
						})
						.then(function (sub) {
							if (!sub) {
								return null;
							}
							var json = sub.toJSON();
							return fetch('/_push/subscribe', {
								method: 'POST',
								credentials: 'same-origin',
								headers: { 'Content-Type': 'application/json' },
								body: JSON.stringify({
									endpoint: json.endpoint,
									keys: json.keys,
									preserveTopics: true,
								}),
							});
						})
						.catch(function () {})
				);
			});
			JS;

		return new Response($js, Response::HTTP_OK, [
			'Content-Type' => 'application/javascript; charset=utf-8',
			'Service-Worker-Allowed' => '/',
			'Cache-Control' => 'no-cache',
		]);
	}

	#[Route('/config', name: 'web_push_public_config', methods: ['GET'])]
	public function config(): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return $this->json(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$siteId = (int) $site->getId();
		$settings = $this->settingsManager->read(SettingsScope::Site, $siteId, WebPushSettingsSchemaProvider::NAMESPACE);
		$values = is_array($settings['values'] ?? null) ? $settings['values'] : [];
		$settingsEnabled = (bool) ($values['enabled'] ?? false);
		$activeKey = $settingsEnabled ? $this->vapidKeyRepository->findActiveForSite($siteId) : null;

		$topics = [];
		foreach ($this->topicRepository->findEnabledForSite($siteId) as $topic) {
			$topics[] = [
				'slug' => $topic->getSlug(),
				'name' => $topic->getName(),
				'description' => $topic->getDescription(),
				'consentCategory' => $topic->getConsentCategory(),
				'isDefault' => $topic->isDefault(),
			];
		}

		$promptMode = (string) ($values['promptMode'] ?? 'manual');
		if (!in_array($promptMode, ['manual', 'soft_banner', 'floating_bell'], true)) {
			$promptMode = 'manual';
		}

		return new JsonResponse([
			'enabled' => $settingsEnabled && null !== $activeKey,
			'vapidPublicKey' => $activeKey?->getPublicKey(),
			'swUrl' => '/_push/sw.js',
			'promptMode' => $promptMode,
			'promptDelaySeconds' => max(0, min(300, (int) ($values['promptDelaySeconds'] ?? 15))),
			'promptTitle' => (string) ($values['promptTitle'] ?? 'Stay updated'),
			'promptMessage' => (string) ($values['promptMessage'] ?? 'Get notified about new updates and alerts.'),
			'topics' => $topics,
		], Response::HTTP_OK, [
			'Cache-Control' => 'public, max-age=60',
		]);
	}

	#[Route('/subscribe', name: 'web_push_subscribe', methods: ['POST'])]
	public function subscribe(Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		if (!$this->isSameOrigin($request)) {
			return $this->privateJson(['error' => 'invalid_origin'], Response::HTTP_FORBIDDEN);
		}

		$limiter = $this->subscribeLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$siteId = (int) $site->getId();
		$activeKey = $this->vapidKeyRepository->findActiveForSite($siteId);
		if (null === $activeKey) {
			return $this->privateJson(['error' => 'not_configured'], Response::HTTP_SERVICE_UNAVAILABLE);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		$endpoint = trim((string) ($payload['endpoint'] ?? ''));
		$keys = is_array($payload['keys'] ?? null) ? $payload['keys'] : [];
		$p256dh = trim((string) ($keys['p256dh'] ?? $payload['p256dh'] ?? ''));
		$auth = trim((string) ($keys['auth'] ?? $payload['auth'] ?? ''));

		if (!$this->deliverer->isAllowedEndpoint($endpoint)) {
			return $this->privateJson(['error' => 'invalid_endpoint'], Response::HTTP_BAD_REQUEST);
		}
		if (!WebPushPayloadEncryptor::isValidP256PublicKey($p256dh)) {
			return $this->privateJson(['error' => 'invalid_p256dh'], Response::HTTP_BAD_REQUEST);
		}
		if (!WebPushPayloadEncryptor::isValidAuthSecret($auth)) {
			return $this->privateJson(['error' => 'invalid_auth'], Response::HTTP_BAD_REQUEST);
		}

		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$endpointHash = hash('sha256', $endpoint);
		$user = $this->getUser();
		$authUserId = ($user instanceof User && null !== $user->getId()) ? (int) $user->getId() : null;

		$existing = $this->connection->fetchAssociative(
			sprintf('SELECT id, user_id, p256dh, status FROM %s WHERE site_id = :siteId AND endpoint_hash = :hash', $subsTable),
			['siteId' => $siteId, 'hash' => $endpointHash],
		);

		$preserveTopics = (bool) ($payload['preserveTopics'] ?? false);
		$keysMatch = false !== $existing && hash_equals((string) $existing['p256dh'], $p256dh);
		$sameAuthUser = false !== $existing && null !== $authUserId && (int) ($existing['user_id'] ?? 0) === $authUserId;

		// Prevent unauthenticated overwrite of an active subscription belonging to another key/user.
		if (false !== $existing && 'active' === $existing['status'] && !$keysMatch && !$sameAuthUser) {
			return $this->privateJson(['error' => 'subscription_conflict'], Response::HTTP_FORBIDDEN);
		}

		$requestedSlugs = $this->extractStringList($payload['topics'] ?? []);
		if ($preserveTopics && false !== $existing && [] === $requestedSlugs) {
			$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
			$topicsTable = $this->tableNames->resolve('web_push_topics');
			$existingSlugs = $this->connection->fetchFirstColumn(
				sprintf(
					'SELECT t.slug FROM %s st INNER JOIN %s t ON t.id = st.topic_id WHERE st.subscription_id = :subId AND t.enabled = TRUE',
					$subTopicsTable,
					$topicsTable,
				),
				['subId' => (int) $existing['id']],
			);
			$requestedSlugs = array_map('strval', $existingSlugs);
		}

		$resolvedTopics = [] !== $requestedSlugs ?
			$this->topicRepository->findEnabledBySlugs($siteId, $requestedSlugs) :
			array_values(array_filter(
				$this->topicRepository->findEnabledForSite($siteId),
				static fn ($t): bool => $t->isDefault(),
			));

		$requiredCategories = [];
		foreach ($resolvedTopics as $topic) {
			$requiredCategories[] = $topic->getConsentCategory();
		}
		if ([] === $requiredCategories) {
			$requiredCategories[] = ConsentCategory::MARKETING;
		}
		$requiredCategories = array_values(array_unique($requiredCategories));

		// Fail closed if ANY requested topic's consent category is disallowed.
		foreach ($requiredCategories as $category) {
			$serviceKey = ConsentCategory::FUNCTIONAL === $category ?
				WebPushConsentDeclarationProvider::SERVICE_FUNCTIONAL :
				WebPushConsentDeclarationProvider::SERVICE_MARKETING;
			if (!$this->consentGate->isServiceAllowed($request, $site, $serviceKey, $category)) {
				return $this->privateJson([
					'error' => 'consent_required',
					'required_category' => $category,
				], Response::HTTP_FORBIDDEN);
			}
		}

		$authEncrypted = $this->cipher->encrypt($siteId, 'sub_auth', $auth);
		$rawLocale = trim((string) ($payload['locale'] ?? $request->getLocale()));
		$locale = '' !== $rawLocale ? substr($rawLocale, 0, 35) : null;
		$decision = $this->consentGate->resolveDecision($request, $site);
		$proofToken = $decision->hasConsented ? sprintf('%s:%s', $decision->legalFramework, $decision->gpcActive ? 'gpc' : 'ok') : null;
		$uaFamily = $this->detectUserAgentFamily($request->headers->get('User-Agent'));

		// Never carry over a prior user_id when keys change or when reactivating a revoked row.
		$effectiveUserId = $authUserId;
		if (null === $effectiveUserId && false !== $existing && $keysMatch && 'revoked' !== $existing['status']) {
			$effectiveUserId = null !== $existing['user_id'] ? (int) $existing['user_id'] : null;
		}

		$subId = $this->connection->transactional(function () use (
			$subsTable,
			$siteId,
			$effectiveUserId,
			$activeKey,
			$endpoint,
			$endpointHash,
			$p256dh,
			$authEncrypted,
			$locale,
			$requiredCategories,
			$proofToken,
			$uaFamily,
			$resolvedTopics,
		): int {
			$id = (int) $this->connection->fetchOne(
				sprintf(
					'INSERT INTO %s (
						site_id, user_id, vapid_key_id, endpoint, endpoint_hash, p256dh, auth_token_encrypted,
						content_encoding, locale, consent_categories, consent_proof_token, tags, user_agent_family,
						status, failure_count, created_at, updated_at
					) VALUES (
						:siteId, :userId, :vapidKeyId, :endpoint, :hash, :p256dh, :authEnc,
						\'aes128gcm\', :locale, CAST(:consentCats AS jsonb), :proof, CAST(\'[]\' AS jsonb), :ua,
						\'active\', 0, NOW(), NOW()
					)
					ON CONFLICT (site_id, endpoint_hash) DO UPDATE SET
						user_id = EXCLUDED.user_id,
						vapid_key_id = EXCLUDED.vapid_key_id,
						endpoint = EXCLUDED.endpoint,
						p256dh = EXCLUDED.p256dh,
						auth_token_encrypted = EXCLUDED.auth_token_encrypted,
						locale = COALESCE(EXCLUDED.locale, %s.locale),
						consent_categories = EXCLUDED.consent_categories,
						consent_proof_token = COALESCE(EXCLUDED.consent_proof_token, %s.consent_proof_token),
						user_agent_family = COALESCE(EXCLUDED.user_agent_family, %s.user_agent_family),
						status = \'active\',
						failure_count = 0,
						updated_at = NOW()
					RETURNING id',
					$subsTable,
					$subsTable,
					$subsTable,
					$subsTable,
				),
				[
					'siteId' => $siteId,
					'userId' => $effectiveUserId,
					'vapidKeyId' => $activeKey->getId(),
					'endpoint' => $endpoint,
					'hash' => $endpointHash,
					'p256dh' => $p256dh,
					'authEnc' => $authEncrypted,
					'locale' => $locale,
					'consentCats' => json_encode($requiredCategories, JSON_THROW_ON_ERROR),
					'proof' => $proofToken,
					'ua' => $uaFamily,
				],
			);

			$this->syncTopics($id, $resolvedTopics);

			return $id;
		});

		$topicSlugs = array_map(static fn ($t): string => $t->getSlug(), $resolvedTopics);
		$this->pipelineDispatcher->dispatch($siteId, WebPushPipelineTriggerProvider::TRIGGER_SUBSCRIBED, [
			'site_id' => $siteId,
			'subscription_id' => $subId,
			'user_id' => $effectiveUserId,
			'topic_slugs' => $topicSlugs,
			'locale' => $locale,
			'consent_categories' => $requiredCategories,
		]);

		return $this->privateJson([
			'status' => 'subscribed',
			'topics' => $topicSlugs,
			'consentCategories' => $requiredCategories,
		], Response::HTTP_OK);
	}

	#[Route('/preferences', name: 'web_push_preferences', methods: ['PUT'])]
	public function updatePreferences(Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->isSameOrigin($request)) {
			return $this->privateJson(['error' => 'invalid_origin'], Response::HTTP_FORBIDDEN);
		}

		$limiter = $this->subscribeLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		$endpoint = trim((string) ($payload['endpoint'] ?? ''));
		$p256dh = trim((string) ($payload['p256dh'] ?? ''));
		if ('' === $endpoint || '' === $p256dh) {
			return $this->privateJson(['error' => 'proof_required'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, p256dh FROM %s WHERE site_id = :siteId AND endpoint_hash = :hash', $subsTable),
			['siteId' => $siteId, 'hash' => hash('sha256', $endpoint)],
		);
		if (false === $row || !hash_equals((string) $row['p256dh'], $p256dh)) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$requestedSlugs = $this->extractStringList($payload['topics'] ?? []);
		$resolvedTopics = $this->topicRepository->findEnabledBySlugs($siteId, $requestedSlugs);
		$requiredCategories = [];
		foreach ($resolvedTopics as $topic) {
			$requiredCategories[] = $topic->getConsentCategory();
		}
		$requiredCategories = array_values(array_unique($requiredCategories));

		foreach ($requiredCategories as $category) {
			$serviceKey = ConsentCategory::FUNCTIONAL === $category ?
				WebPushConsentDeclarationProvider::SERVICE_FUNCTIONAL :
				WebPushConsentDeclarationProvider::SERVICE_MARKETING;
			if (!$this->consentGate->isServiceAllowed($request, $site, $serviceKey, $category)) {
				return $this->privateJson([
					'error' => 'consent_required',
					'required_category' => $category,
				], Response::HTTP_FORBIDDEN);
			}
		}

		$subId = (int) $row['id'];
		$this->connection->transactional(function () use ($subId, $resolvedTopics, $subsTable, $requiredCategories): void {
			$this->syncTopics($subId, $resolvedTopics);
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET consent_categories = CAST(:cats AS jsonb), updated_at = NOW() WHERE id = :id', $subsTable),
				['cats' => json_encode($requiredCategories, JSON_THROW_ON_ERROR), 'id' => $subId],
			);
		});

		return $this->privateJson([
			'status' => 'updated',
			'topics' => array_map(static fn ($t): string => $t->getSlug(), $resolvedTopics),
			'consentCategories' => $requiredCategories,
		]);
	}

	#[Route('/consent-sync', name: 'web_push_consent_sync', methods: ['POST'])]
	public function syncConsent(Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->isSameOrigin($request)) {
			return $this->privateJson(['error' => 'invalid_origin'], Response::HTTP_FORBIDDEN);
		}

		$limiter = $this->subscribeLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		$endpoint = trim((string) ($payload['endpoint'] ?? ''));
		$p256dh = trim((string) ($payload['p256dh'] ?? ''));
		if ('' === $endpoint || '' === $p256dh) {
			return $this->privateJson(['error' => 'proof_required'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
		$topicsTable = $this->tableNames->resolve('web_push_topics');

		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, p256dh, user_id, locale FROM %s WHERE site_id = :siteId AND endpoint_hash = :hash', $subsTable),
			['siteId' => $siteId, 'hash' => hash('sha256', $endpoint)],
		);
		if (false === $row || !hash_equals((string) $row['p256dh'], $p256dh)) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		// Only PRUNE topics whose consent category is no longer allowed; never add unselected topics.
		$subId = (int) $row['id'];
		$allowedCategories = [];
		foreach ([ConsentCategory::MARKETING, ConsentCategory::FUNCTIONAL] as $cat) {
			$serviceKey = ConsentCategory::FUNCTIONAL === $cat ?
				WebPushConsentDeclarationProvider::SERVICE_FUNCTIONAL :
				WebPushConsentDeclarationProvider::SERVICE_MARKETING;
			if ($this->consentGate->isServiceAllowed($request, $site, $serviceKey, $cat)) {
				$allowedCategories[] = $cat;
			}
		}

		$currentTopics = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT t.id, t.slug, t.consent_category
				 FROM %s st INNER JOIN %s t ON t.id = st.topic_id
				 WHERE st.subscription_id = :subId',
				$subTopicsTable,
				$topicsTable,
			),
			['subId' => $subId],
		);

		$keptTopicIds = [];
		$keptSlugs = [];
		$keptCategories = [];
		foreach ($currentTopics as $topic) {
			$cat = (string) $topic['consent_category'];
			if (in_array($cat, $allowedCategories, true)) {
				$keptTopicIds[] = (int) $topic['id'];
				$keptSlugs[] = (string) $topic['slug'];
				$keptCategories[] = $cat;
			}
		}
		$keptCategories = array_values(array_unique($keptCategories));

		$this->connection->transactional(function () use ($subId, $subsTable, $subTopicsTable, $keptTopicIds, $keptCategories): void {
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE subscription_id = :subId', $subTopicsTable),
				['subId' => $subId],
			);
			foreach ($keptTopicIds as $topicId) {
				$this->connection->executeStatement(
					sprintf('INSERT INTO %s (subscription_id, topic_id, created_at) VALUES (:subId, :topicId, NOW()) ON CONFLICT DO NOTHING', $subTopicsTable),
					['subId' => $subId, 'topicId' => $topicId],
				);
			}
			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s SET consent_categories = CAST(:cats AS jsonb), status = :status, updated_at = NOW() WHERE id = :id',
					$subsTable,
				),
				[
					'cats' => json_encode($keptCategories, JSON_THROW_ON_ERROR),
					'status' => [] === $keptCategories ? 'unsubscribed' : 'active',
					'id' => $subId,
				],
			);
		});

		if ([] === $keptCategories) {
			$this->pipelineDispatcher->dispatch($siteId, WebPushPipelineTriggerProvider::TRIGGER_UNSUBSCRIBED, [
				'site_id' => $siteId,
				'subscription_id' => $subId,
				'user_id' => null !== $row['user_id'] ? (int) $row['user_id'] : null,
				'topic_slugs' => [],
				'locale' => $row['locale'],
				'consent_categories' => [],
			]);
		}

		return $this->privateJson([
			'status' => [] === $keptCategories ? 'unsubscribed' : 'synced',
			'topics' => $keptSlugs,
			'consentCategories' => $keptCategories,
		]);
	}

	#[Route('/unsubscribe', name: 'web_push_unsubscribe', methods: ['POST'])]
	public function unsubscribe(Request $request): JsonResponse
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}
		if (!$this->isSameOrigin($request)) {
			return $this->privateJson(['error' => 'invalid_origin'], Response::HTTP_FORBIDDEN);
		}

		$limiter = $this->subscribeLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return $this->privateJson(['error' => 'rate_limited'], Response::HTTP_TOO_MANY_REQUESTS);
		}

		$payload = $this->decodeJson($request);
		if (null === $payload) {
			return $this->privateJson(['error' => 'invalid_json'], Response::HTTP_BAD_REQUEST);
		}

		$endpoint = trim((string) ($payload['endpoint'] ?? ''));
		$p256dh = trim((string) ($payload['p256dh'] ?? ''));
		if ('' === $endpoint || '' === $p256dh) {
			return $this->privateJson(['error' => 'proof_required'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = (int) $site->getId();
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');

		$row = $this->connection->fetchAssociative(
			sprintf('SELECT id, p256dh, user_id, locale, consent_categories FROM %s WHERE site_id = :siteId AND endpoint_hash = :hash', $subsTable),
			['siteId' => $siteId, 'hash' => hash('sha256', $endpoint)],
		);
		if (false === $row || !hash_equals((string) $row['p256dh'], $p256dh)) {
			return $this->privateJson(['error' => 'not_found'], Response::HTTP_NOT_FOUND);
		}

		$subId = (int) $row['id'];
		$this->connection->transactional(function () use ($subId, $subsTable, $subTopicsTable): void {
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET status = \'unsubscribed\', updated_at = NOW() WHERE id = :id', $subsTable),
				['id' => $subId],
			);
			$this->connection->executeStatement(
				sprintf('DELETE FROM %s WHERE subscription_id = :id', $subTopicsTable),
				['id' => $subId],
			);
		});

		$decodedCats = json_decode((string) ($row['consent_categories'] ?? '[]'), true);
		$this->pipelineDispatcher->dispatch($siteId, WebPushPipelineTriggerProvider::TRIGGER_UNSUBSCRIBED, [
			'site_id' => $siteId,
			'subscription_id' => $subId,
			'user_id' => null !== $row['user_id'] ? (int) $row['user_id'] : null,
			'topic_slugs' => [],
			'locale' => $row['locale'],
			'consent_categories' => is_array($decodedCats) ? $decodedCats : [],
		]);

		return $this->privateJson(['status' => 'unsubscribed']);
	}

	#[Route('/click/{token}', name: 'web_push_click', methods: ['POST'])]
	public function recordClick(string $token, Request $request): Response
	{
		$site = $this->resolveActiveSite();
		if (null === $site) {
			return new Response('', Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
		}

		$limiter = $this->clickLimiter->create($request->getClientIp() ?? 'unknown');
		if (!$limiter->consume(1)->isAccepted()) {
			return new Response('', Response::HTTP_TOO_MANY_REQUESTS, ['Cache-Control' => 'private, no-store']);
		}

		if (1 !== preg_match('/^[A-Za-z0-9_-]{32,128}$/D', $token)) {
			return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'private, no-store']);
		}

		$siteId = (int) $site->getId();
		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');
		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');

		$campaignId = $this->connection->fetchOne(
			sprintf(
				'UPDATE %s
				 SET clicked_at = NOW()
				 WHERE site_id = :siteId AND click_token_hash = :hash AND clicked_at IS NULL
				 RETURNING campaign_id',
				$deliveriesTable,
			),
			['siteId' => $siteId, 'hash' => hash('sha256', $token)],
		);

		if (false !== $campaignId && null !== $campaignId) {
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET click_count = click_count + 1, updated_at = NOW() WHERE id = :id', $campaignsTable),
				['id' => (int) $campaignId],
			);
		}

		return new Response('', Response::HTTP_NO_CONTENT, ['Cache-Control' => 'private, no-store']);
	}

	private function resolveActiveSite(): ?Site
	{
		if (!SiteRegistry::hasCurrent()) {
			return null;
		}
		$site = SiteRegistry::getCurrent();
		if (null === $site->getId() || !$this->activationChecker->isActive(WebPushConsentDeclarationProvider::PLUGIN_SLUG, (string) $site->getId())) {
			return null;
		}

		return $site;
	}

	private function isSameOrigin(Request $request): bool
	{
		$fetchSite = strtolower($request->headers->get('Sec-Fetch-Site', ''));
		if ('cross-site' === $fetchSite) {
			return false;
		}

		$origin = $request->headers->get('Origin');
		if (null === $origin || '' === $origin) {
			$referer = $request->headers->get('Referer');
			if (null === $referer || '' === $referer) {
				// Fail closed when neither Origin nor Referer is present.
				return 'same-origin' === $fetchSite;
			}
			$origin = UriHelper::extractOrigin($referer, ['https', 'http']);
		}
		if (null === $origin) {
			return false;
		}

		$expected = $request->getSchemeAndHttpHost();

		return hash_equals(strtolower($expected), strtolower($origin));
	}

	/** @return array<string, mixed>|null */
	private function decodeJson(Request $request): ?array
	{
		$contentType = strtolower($request->headers->get('Content-Type', ''));
		if (!str_contains($contentType, 'application/json')) {
			return null;
		}

		try {
			$data = json_decode($request->getContent(), true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}

		return is_array($data) ? $data : null;
	}

	/** @return list<string> */
	private function extractStringList(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$result = [];
		foreach ($value as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$result[] = trim($item);
			}
		}

		return array_values(array_unique($result));
	}

	/** @param list<\iikiti\Extension\WebPush\Entity\WebPushTopic> $topics */
	private function syncTopics(int $subscriptionId, array $topics): void
	{
		$subTopicsTable = $this->tableNames->resolve('web_push_subscription_topics');
		$this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE subscription_id = :subId', $subTopicsTable),
			['subId' => $subscriptionId],
		);
		foreach ($topics as $topic) {
			if (null === $topic->getId()) {
				continue;
			}
			$this->connection->executeStatement(
				sprintf(
					'INSERT INTO %s (subscription_id, topic_id, created_at)
					 VALUES (:subId, :topicId, NOW())
					 ON CONFLICT (subscription_id, topic_id) DO NOTHING',
					$subTopicsTable,
				),
				['subId' => $subscriptionId, 'topicId' => $topic->getId()],
			);
		}
	}

	private function detectUserAgentFamily(?string $userAgent): ?string
	{
		if (null === $userAgent || '' === $userAgent) {
			return null;
		}
		$ua = strtolower($userAgent);
		if (str_contains($ua, 'edg/')) {
			return 'edge';
		}
		if (str_contains($ua, 'firefox/')) {
			return 'firefox';
		}
		if (str_contains($ua, 'chrome/') || str_contains($ua, 'crios/')) {
			return 'chrome';
		}
		if (str_contains($ua, 'safari/')) {
			return 'safari';
		}

		return 'other';
	}

	/** @param array<string, mixed> $data */
	private function privateJson(array $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
	}
}
