<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\MessageHandler;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\Extension\WebPush\Crypto\VapidJwtSigner;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\Message\DeliverWebPushBatchMessage;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use iikiti\Extension\WebPush\Settings\WebPushSettingsSchemaProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AsMessageHandler]
final readonly class DeliverWebPushBatchHandler
{
	public const int MAX_ATTEMPTS = 3;
	public const int MAX_CONSECUTIVE_FAILURES = 5;

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private VapidKeyManager $vapidKeyManager,
		private VapidJwtSigner $jwtSigner,
		private WebPushPayloadEncryptor $encryptor,
		private WebPushSecretCipher $cipher,
		private WebPushHttpDeliverer $deliverer,
		private MessageBusInterface $messageBus,
		private LoggerInterface $logger,
		private SettingsManager $settingsManager,
		#[Autowire('%kernel.environment%')]
		private string $environment = 'prod',
	) {
	}

	public function __invoke(DeliverWebPushBatchMessage $message): void
	{
		if ([] === $message->deliveryIds) {
			return;
		}

		$deliveriesTable = $this->tableNames->resolve('web_push_deliveries');
		$campaignsTable = $this->tableNames->resolve('web_push_campaigns');
		$subsTable = $this->tableNames->resolve('web_push_subscriptions');

		// Atomically claim pending/retrying rows so retries never double-send or double-count.
		$claimed = $this->connection->fetchAllAssociative(
			sprintf(
				'UPDATE %s
				 SET status = \'sending\', attempt_count = attempt_count + 1
				 WHERE id IN (:ids)
				   AND campaign_id = :campaignId
				   AND site_id = :siteId
				   AND status IN (\'pending\', \'retrying\')
				 RETURNING id, subscription_id, attempt_count',
				$deliveriesTable,
			),
			[
				'ids' => $message->deliveryIds,
				'campaignId' => $message->campaignId,
				'siteId' => $message->siteId,
			],
			['ids' => ArrayParameterType::INTEGER],
		);

		if ([] === $claimed) {
			DispatchWebPushCampaignHandler::tryCompleteCampaign($this->connection, $this->tableNames, $message->campaignId);

			return;
		}

		$claimedIds = array_map(static fn (array $r): int => (int) $r['id'], $claimed);

		$campaign = $this->connection->fetchAssociative(
			sprintf(
				'SELECT id, site_id, title, body, icon_url, badge_url, image_url, click_url, actions_json,
				        ttl_seconds, urgency, collapse_key, consent_category
				 FROM %s
				 WHERE id = :id AND site_id = :siteId',
				$campaignsTable,
			),
			['id' => $message->campaignId, 'siteId' => $message->siteId],
		);
		if (false === $campaign) {
			$this->markDeliveriesBulk($deliveriesTable, $claimedIds, 'failed', null, 'Campaign no longer exists.');

			return;
		}

		// Read site default icon/badge URLs from unified Settings platform.
		$siteSettings = $this->settingsManager->read(SettingsScope::Site, $message->siteId, WebPushSettingsSchemaProvider::NAMESPACE);
		$settingValues = is_array($siteSettings['values'] ?? null) ? $siteSettings['values'] : [];
		$defaultIcon = is_string($settingValues['defaultIconUrl'] ?? null) && '' !== trim($settingValues['defaultIconUrl']) ? trim($settingValues['defaultIconUrl']) : null;
		$defaultBadge = is_string($settingValues['defaultBadgeUrl'] ?? null) && '' !== trim($settingValues['defaultBadgeUrl']) ? trim($settingValues['defaultBadgeUrl']) : null;

		$iconUrl = is_string($campaign['icon_url']) && '' !== $campaign['icon_url'] ? $campaign['icon_url'] : $defaultIcon;
		$badgeUrl = is_string($campaign['badge_url']) && '' !== $campaign['badge_url'] ? $campaign['badge_url'] : $defaultBadge;

		// Batch-load usable VAPID keys (active + retiring) and decrypt their private PEMs once.
		$usableKeys = $this->vapidKeyRepository->findUsableForSite($message->siteId);
		$activeKeyId = null;
		/** @var array<int, array{entity: WebPushVapidKey, privatePem: string}> $keysById */
		$keysById = [];
		$requests = [];
		/** @var array<int, array{subId: int, attempt: int}> $deliveryMeta */
		$deliveryMeta = [];
		/** @var array<int, string> $clickTokenHashes */
		$clickTokenHashes = [];
		$sentInc = 0;
		$failedInc = 0;
		$expiredInc = 0;

		try {
			foreach ($usableKeys as $k) {
				$keyId = $k->getId();
				if (null === $keyId) {
					continue;
				}
				$keysById[$keyId] = [
					'entity' => $k,
					'privatePem' => $this->vapidKeyManager->decryptPrivateKey($k),
				];
				if (WebPushVapidKey::STATUS_ACTIVE === $k->getStatus()) {
					$activeKeyId = $keyId;
				}
			}

			// Batch-load target subscriptions.
			$subIds = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['subscription_id'], $claimed)));
			$subRows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, vapid_key_id, endpoint, p256dh, auth_token_encrypted, consent_categories, status
					 FROM %s
					 WHERE id IN (:ids) AND site_id = :siteId',
					$subsTable,
				),
				['ids' => $subIds, 'siteId' => $message->siteId],
				['ids' => ArrayParameterType::INTEGER],
			);
			$subsById = [];
			foreach ($subRows as $subRow) {
				$subsById[(int) $subRow['id']] = $subRow;
			}

			$consentCategory = (string) $campaign['consent_category'];
			$allowHttp = 'prod' !== $this->environment;
			$ttlSeconds = (int) $campaign['ttl_seconds'];
			$urgency = (string) $campaign['urgency'];
			$collapseKey = is_string($campaign['collapse_key']) && '' !== $campaign['collapse_key'] ? $campaign['collapse_key'] : null;
			$decodedActions = json_decode((string) ($campaign['actions_json'] ?? '[]'), true);
			$actions = is_array($decodedActions) ? $decodedActions : [];

			$goneBeforeSend = [];
			$skippedConsent = [];

			foreach ($claimed as $row) {
				$deliveryId = (int) $row['id'];
				$subId = (int) $row['subscription_id'];
				$attempt = (int) $row['attempt_count'];
				$deliveryMeta[$deliveryId] = ['subId' => $subId, 'attempt' => $attempt];

				$sub = $subsById[$subId] ?? null;
				if (null === $sub || 'active' !== $sub['status']) {
					$goneBeforeSend[] = $deliveryId;
					++$expiredInc;
					continue;
				}

				$decodedConsent = json_decode((string) ($sub['consent_categories'] ?? '[]'), true);
				$subConsent = is_array($decodedConsent) ? $decodedConsent : [];
				if (!in_array($consentCategory, $subConsent, true)) {
					$skippedConsent[] = $deliveryId;
					continue;
				}

				$boundKeyId = null !== $sub['vapid_key_id'] ? (int) $sub['vapid_key_id'] : null;
				$resolvedKeyId = (null !== $boundKeyId && isset($keysById[$boundKeyId])) ? $boundKeyId : $activeKeyId;
				if (null === $resolvedKeyId || !isset($keysById[$resolvedKeyId])) {
					$this->markDelivery($deliveriesTable, $deliveryId, 'failed', null, 'No usable VAPID key for subscription.');
					++$failedInc;
					continue;
				}

				$authSecretBase64Url = '';
				try {
					$clickToken = WebPushPayloadEncryptor::base64UrlEncode(random_bytes(24));
					$clickTokenHashes[$deliveryId] = hash('sha256', $clickToken);

					$payloadJson = json_encode([
						'title' => (string) $campaign['title'],
						'body' => (string) $campaign['body'],
						'icon' => $iconUrl,
						'badge' => $badgeUrl,
						'image' => $campaign['image_url'],
						'data' => [
							'url' => (string) $campaign['click_url'],
							'click_token' => $clickToken,
						],
						'actions' => $actions,
					], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

					$authSecretBase64Url = $this->cipher->decrypt($message->siteId, 'sub_auth', (string) $sub['auth_token_encrypted']);
					$encryptedBody = $this->encryptor->encrypt($payloadJson, (string) $sub['p256dh'], $authSecretBase64Url);
					$authHeader = $this->jwtSigner->signAuthorizationHeader(
						endpoint: (string) $sub['endpoint'],
						subject: $keysById[$resolvedKeyId]['entity']->getSubject(),
						publicKeyBase64Url: $keysById[$resolvedKeyId]['entity']->getPublicKey(),
						privateKeyPem: $keysById[$resolvedKeyId]['privatePem'],
						ttlSeconds: min($ttlSeconds, VapidJwtSigner::MAX_TTL_SECONDS),
						allowHttp: $allowHttp,
					);

					$requests[$deliveryId] = [
						'endpoint' => (string) $sub['endpoint'],
						'authorization' => $authHeader,
						'body' => $encryptedBody,
						'ttl' => $ttlSeconds,
						'urgency' => $urgency,
						'topic' => $collapseKey,
					];
				} catch (\Throwable $e) {
					$this->logger->warning('Web Push payload encryption failed.', [
						'campaign_id' => $message->campaignId,
						'delivery_id' => $deliveryId,
						'error' => $e->getMessage(),
					]);
					unset($clickTokenHashes[$deliveryId]);
					$this->markDelivery($deliveriesTable, $deliveryId, 'failed', null, mb_substr($e->getMessage(), 0, 250));
					++$failedInc;
				} finally {
					if ('' !== $authSecretBase64Url) {
						sodium_memzero($authSecretBase64Url);
					}
				}
			}

			if ([] !== $goneBeforeSend) {
				$this->markDeliveriesBulk($deliveriesTable, $goneBeforeSend, 'gone', null, 'Subscription no longer active.');
			}
			if ([] !== $skippedConsent) {
				$this->markDeliveriesBulk($deliveriesTable, $skippedConsent, 'skipped_consent', null, 'Missing required consent category.');
			}
			if ([] !== $clickTokenHashes) {
				$this->batchUpdateClickTokenHashes($deliveriesTable, $clickTokenHashes);
			}
		} finally {
			// Zero private PEM buffers directly (no copy-on-write alias).
			foreach (array_keys($keysById) as $keyId) {
				sodium_memzero($keysById[$keyId]['privatePem']);
			}
			$keysById = [];
		}

		$retryGroups = [];
		if ([] !== $requests) {
			$results = $this->deliverer->sendBatch($requests);
			$sentDeliveryIds = [];
			$sentSubIds = [];
			$goneDeliveryIds = [];
			$goneSubIds = [];
			$ssrfSubIds = [];

			foreach (array_keys($requests) as $deliveryId) {
				$meta = $deliveryMeta[$deliveryId];
				$subId = $meta['subId'];

				if (!isset($results[$deliveryId])) {
					$this->markDelivery($deliveriesTable, $deliveryId, 'failed', null, 'No delivery response received.');
					++$failedInc;
					continue;
				}

				$result = $results[$deliveryId];

				if ('sent' === $result->outcome) {
					$sentDeliveryIds[] = $deliveryId;
					$sentSubIds[] = $subId;
					++$sentInc;
					continue;
				}

				if ('gone' === $result->outcome) {
					$goneDeliveryIds[] = $deliveryId;
					$goneSubIds[] = $subId;
					++$expiredInc;
					continue;
				}

				if ($result->ssrfBlocked) {
					$this->markDelivery($deliveriesTable, $deliveryId, 'failed', $result->httpStatus, $result->errorExcerpt);
					$ssrfSubIds[] = $subId;
					++$expiredInc;
					continue;
				}

				if ('retrying' === $result->outcome && $meta['attempt'] < self::MAX_ATTEMPTS) {
					$this->markDelivery($deliveriesTable, $deliveryId, 'retrying', $result->httpStatus, $result->errorExcerpt);
					$delay = $result->retryAfterSeconds ?? 30;
					$retryGroups[$delay][] = $deliveryId;
					continue;
				}

				if ('retrying' === $result->outcome) {
					$this->markDelivery($deliveriesTable, $deliveryId, 'rate_limited', $result->httpStatus, $result->errorExcerpt);
					++$failedInc;
					continue;
				}

				$this->markDelivery($deliveriesTable, $deliveryId, 'failed', $result->httpStatus, $result->errorExcerpt);
				++$failedInc;

				// Do not bulk-expire subscriptions on 401/403 VAPID key mismatches.
				if (!in_array($result->httpStatus, [401, 403], true)) {
					$this->connection->executeStatement(
						sprintf(
							'UPDATE %s
							 SET failure_count = failure_count + 1,
							     last_failure_at = NOW(),
							     status = CASE WHEN failure_count + 1 >= :maxFail THEN \'expired\' ELSE status END,
							     updated_at = NOW()
							 WHERE id = :id',
							$subsTable,
						),
						['id' => $subId, 'maxFail' => self::MAX_CONSECUTIVE_FAILURES],
					);
				}
			}

			if ([] !== $sentDeliveryIds) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = \'sent\', sent_at = NOW(), error_excerpt = NULL WHERE id IN (:ids)', $deliveriesTable),
					['ids' => $sentDeliveryIds],
					['ids' => ArrayParameterType::INTEGER],
				);
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET failure_count = 0, last_success_at = NOW(), updated_at = NOW() WHERE id IN (:ids)', $subsTable),
					['ids' => $sentSubIds],
					['ids' => ArrayParameterType::INTEGER],
				);
			}

			if ([] !== $goneDeliveryIds) {
				$this->markDeliveriesBulk($deliveriesTable, $goneDeliveryIds, 'gone', 410, 'Subscription expired.');
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = \'expired\', last_failure_at = NOW(), updated_at = NOW() WHERE id IN (:ids)', $subsTable),
					['ids' => $goneSubIds],
					['ids' => ArrayParameterType::INTEGER],
				);
			}

			if ([] !== $ssrfSubIds) {
				$this->connection->executeStatement(
					sprintf('UPDATE %s SET status = \'expired\', last_failure_at = NOW(), updated_at = NOW() WHERE id IN (:ids)', $subsTable),
					['ids' => $ssrfSubIds],
					['ids' => ArrayParameterType::INTEGER],
				);
			}
		}

		// Re-dispatch only rate-limited rows with clamped Retry-After delay.
		foreach ($retryGroups as $delaySeconds => $ids) {
			$this->messageBus->dispatch(
				new DeliverWebPushBatchMessage($message->campaignId, $message->siteId, $ids),
				[new DelayStamp($delaySeconds * 1000)],
			);
		}

		if ($sentInc > 0 || $failedInc > 0 || $expiredInc > 0) {
			$this->connection->executeStatement(
				sprintf(
					'UPDATE %s
					 SET sent_count = sent_count + :sent,
					     failed_count = failed_count + :failed,
					     expired_count = expired_count + :expired,
					     updated_at = NOW()
					 WHERE id = :id',
					$campaignsTable,
				),
				[
					'id' => $message->campaignId,
					'sent' => $sentInc,
					'failed' => $failedInc,
					'expired' => $expiredInc,
				],
			);
		}

		DispatchWebPushCampaignHandler::tryCompleteCampaign($this->connection, $this->tableNames, $message->campaignId);
	}

	/**
	 * @param array<int, string> $hashesByDeliveryId
	 */
	private function batchUpdateClickTokenHashes(string $deliveriesTable, array $hashesByDeliveryId): void
	{
		$placeholders = [];
		$params = [];
		$idx = 0;
		foreach ($hashesByDeliveryId as $id => $hash) {
			$idKey = 'id_'.$idx;
			$hashKey = 'h_'.$idx;
			$placeholders[] = sprintf('(CAST(:%s AS bigint), CAST(:%s AS char(64)))', $idKey, $hashKey);
			$params[$idKey] = $id;
			$params[$hashKey] = $hash;
			++$idx;
		}

		$this->connection->executeStatement(
			sprintf(
				'UPDATE %s AS d
				 SET click_token_hash = v.token_hash
				 FROM (VALUES %s) AS v(id, token_hash)
				 WHERE d.id = v.id',
				$deliveriesTable,
				implode(', ', $placeholders),
			),
			$params,
		);
	}

	private function markDelivery(string $deliveriesTable, int $deliveryId, string $status, ?int $httpStatus, ?string $errorExcerpt): void
	{
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET status = :status, http_status = :http, error_excerpt = :err WHERE id = :id', $deliveriesTable),
			[
				'id' => $deliveryId,
				'status' => $status,
				'http' => $httpStatus,
				'err' => null !== $errorExcerpt ? mb_substr($errorExcerpt, 0, 255) : null,
			],
		);
	}

	/**
	 * @param list<int> $deliveryIds
	 */
	private function markDeliveriesBulk(string $deliveriesTable, array $deliveryIds, string $status, ?int $httpStatus, ?string $errorExcerpt): void
	{
		$this->connection->executeStatement(
			sprintf('UPDATE %s SET status = :status, http_status = :http, error_excerpt = :err WHERE id IN (:ids)', $deliveriesTable),
			[
				'ids' => $deliveryIds,
				'status' => $status,
				'http' => $httpStatus,
				'err' => null !== $errorExcerpt ? mb_substr($errorExcerpt, 0, 255) : null,
			],
			['ids' => ArrayParameterType::INTEGER],
		);
	}
}
