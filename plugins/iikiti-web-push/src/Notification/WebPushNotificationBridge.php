<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Notification;

use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\NotificationDeliveryResult;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\WebPushNotificationBridgeInterface;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\WebPush\Crypto\VapidJwtSigner;
use iikiti\Extension\WebPush\Crypto\VapidKeyManager;
use iikiti\Extension\WebPush\Crypto\WebPushPayloadEncryptor;
use iikiti\Extension\WebPush\Crypto\WebPushSecretCipher;
use iikiti\Extension\WebPush\Entity\WebPushSubscription;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\Repository\WebPushSubscriptionRepository;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;
use iikiti\Extension\WebPush\Service\WebPushHttpDeliverer;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

/**
 * Bridge enabling core's `WebPushNotificationChannel` to deliver encrypted
 * RFC 8291/8292 user-targeted push notifications via `plugins/iikiti-web-push`.
 */
#[AsAlias(id: WebPushNotificationBridgeInterface::class)]
final readonly class WebPushNotificationBridge implements WebPushNotificationBridgeInterface
{
	public function __construct(
		private WebPushSubscriptionRepository $subscriptions,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private VapidKeyManager $vapidKeyManager,
		private VapidJwtSigner $jwtSigner,
		private WebPushPayloadEncryptor $encryptor,
		private WebPushSecretCipher $cipher,
		private WebPushHttpDeliverer $deliverer,
		private ?PluginActivationChecker $activationChecker = null,
		private ?SiteRepository $sites = null,
	) {
	}

	public function isAvailableForSite(int $siteId): bool
	{
		if ($siteId < 1) {
			return false;
		}
		if (null !== $this->activationChecker) {
			if (null !== $this->sites) {
				$site = $this->sites->find($siteId);
				if (!$site instanceof Site || !$this->activationChecker->isActiveForSite('iikiti-web-push', $site)) {
					return false;
				}
			} elseif (!$this->activationChecker->isActive('iikiti-web-push')) {
				return false;
			}
		}

		return $this->vapidKeyRepository->findActiveForSite($siteId) instanceof WebPushVapidKey;
	}

	public function sendToUser(User $recipient, NotificationMessage $message, ?Notification $storedNotification = null): NotificationDeliveryResult
	{
		$userId = (int) ($recipient->getId() ?? 0);
		$siteId = $message->siteId;
		if ($userId < 1 || $siteId < 1) {
			return new NotificationDeliveryResult(false, 'web_push', 'invalid_recipient');
		}
		if (!$this->isAvailableForSite($siteId)) {
			return new NotificationDeliveryResult(false, 'web_push', 'web_push_unavailable');
		}

		$key = $this->vapidKeyRepository->findActiveForSite($siteId);
		if (!$key instanceof WebPushVapidKey) {
			return new NotificationDeliveryResult(false, 'web_push', 'web_push_unavailable');
		}

		/** @var list<WebPushSubscription> $subs */
		$subs = $this->subscriptions->findBy([
			'userId' => $userId,
			'siteId' => $siteId,
			'status' => 'active',
		]);
		if ([] === $subs) {
			return new NotificationDeliveryResult(false, 'web_push', 'no_active_subscriptions');
		}

		$payload = json_encode([
			'title' => $message->title,
			'body' => $message->body,
			'data' => [
				'url' => $message->actionUrl ?? '/',
				'category' => $message->category,
				'notificationId' => $storedNotification?->getId(),
			],
		], JSON_THROW_ON_ERROR);

		$privatePem = '';
		$requests = [];
		try {
			$privatePem = $this->vapidKeyManager->decryptPrivateKey($key);
			foreach ($subs as $sub) {
				$subId = $sub->getId();
				if (null === $subId) {
					continue;
				}
				$authSecret = '';
				try {
					$authSecret = $this->cipher->decrypt($siteId, 'sub_auth', $sub->getAuthTokenEncrypted());
					$encrypted = $this->encryptor->encrypt($payload, $sub->getP256dh(), $authSecret);
					$authHeader = $this->jwtSigner->signAuthorizationHeader(
						$sub->getEndpoint(),
						$key->getSubject(),
						$key->getPublicKey(),
						$privatePem,
					);
					$requests[$subId] = [
						'endpoint' => $sub->getEndpoint(),
						'authorization' => $authHeader,
						'body' => $encrypted,
						'ttl' => 300,
						'urgency' => 'normal',
					];
				} catch (\RuntimeException) {
					// Skip a single corrupt subscription without breaking others.
				} finally {
					if ('' !== $authSecret) {
						sodium_memzero($authSecret);
					}
				}
			}
		} finally {
			if ('' !== $privatePem) {
				sodium_memzero($privatePem);
			}
		}

		if ([] === $requests) {
			return new NotificationDeliveryResult(false, 'web_push', 'encryption_failed', $storedNotification?->getId());
		}

		$results = $this->deliverer->sendBatch($requests);
		$sentAny = false;
		foreach ($results as $result) {
			if ('sent' === $result->outcome) {
				$sentAny = true;
			}
		}

		return new NotificationDeliveryResult(
			sent: $sentAny,
			channel: 'web_push',
			reason: $sentAny ? null : 'delivery_failed',
			notificationId: $storedNotification?->getId(),
		);
	}
}
