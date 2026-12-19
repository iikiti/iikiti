<?php

declare(strict_types=1);

namespace iikiti\Extension\WebPush\Crypto;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\OutboundRegistry\OutboundChannelRegistrar;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\WebPush\Entity\WebPushVapidKey;
use iikiti\Extension\WebPush\OutboundRegistry\WebPushOutboundChannelProvider;
use iikiti\Extension\WebPush\Repository\WebPushVapidKeyRepository;

/**
 * Generates, validates, stores, and rotates per-site VAPID ECDSA P-256 keypairs.
 */
final readonly class VapidKeyManager
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private WebPushVapidKeyRepository $vapidKeyRepository,
		private WebPushSecretCipher $cipher,
		private AuditRecorder $auditRecorder,
		private OutboundChannelRegistrar $outboundChannelRegistrar,
		private WebPushOutboundChannelProvider $outboundChannelProvider,
	) {
	}

	public static function isValidSubject(string $subject): bool
	{
		$trimmed = trim($subject);
		if (str_starts_with(strtolower($trimmed), 'mailto:')) {
			$email = substr($trimmed, 7);

			return false !== filter_var($email, FILTER_VALIDATE_EMAIL);
		}

		return null !== UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['https'], allowCredentials: false, allowFragment: false);
	}

	public function generate(int $siteId, string $subject, bool $rotate = false, string $actorType = 'user'): WebPushVapidKey
	{
		$subject = trim($subject);
		if (!self::isValidSubject($subject)) {
			throw new \InvalidArgumentException('VAPID subject must be a valid mailto: address or https:// URL.');
		}

		$existing = $this->vapidKeyRepository->findActiveForSite($siteId);
		if (null !== $existing && !$rotate) {
			return $existing;
		}

		$keypair = self::createKeypair();
		try {
			$encryptedPrivate = $this->cipher->encrypt($siteId, 'vapid_private', $keypair['privatePem']);
		} finally {
			sodium_memzero($keypair['privatePem']);
		}

		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$entity = new WebPushVapidKey(
			siteId: $siteId,
			subject: $subject,
			publicKey: $keypair['publicKeyBase64Url'],
			privateKeyEncrypted: $encryptedPrivate,
		);

		// Flush retiring update BEFORE inserting new active row to satisfy partial unique index uq_web_push_vapid_active_site.
		$this->entityManager->wrapInTransaction(function () use ($existing, $entity, $now): void {
			if (null !== $existing) {
				$existing->setStatus(WebPushVapidKey::STATUS_RETIRING);
				$existing->setRotatedAt($now);
				$this->entityManager->flush();
			}
			$this->entityManager->persist($entity);
			$this->entityManager->flush();
		});

		$this->auditRecorder->record(
			summary: null !== $existing ? 'Rotated site Web Push VAPID keypair' : 'Generated site Web Push VAPID keypair',
			action: null !== $existing ? 'web_push_vapid_rotated' : 'web_push_vapid_generated',
			objectType: 'web_push_vapid_key',
			objectId: $entity->getId(),
			details: [
				'public_key_prefix' => substr($entity->getPublicKey(), 0, 12),
				'subject' => $subject,
				'rotated' => null !== $existing,
			],
			siteId: $siteId,
			actorType: $actorType,
		);

		foreach ($this->outboundChannelProvider->getRegisteredChannels($siteId) as $channel) {
			$this->outboundChannelRegistrar->register($channel);
		}

		return $entity;
	}

	public function decryptPrivateKey(WebPushVapidKey $key): string
	{
		return $this->cipher->decrypt($key->getSiteId(), 'vapid_private', $key->getPrivateKeyEncrypted());
	}

	/**
	 * @return array{publicKeyBase64Url: string, privatePem: string}
	 */
	public static function createKeypair(): array
	{
		$key = openssl_pkey_new([
			'curve_name' => 'prime256v1',
			'private_key_type' => OPENSSL_KEYTYPE_EC,
		]);
		if (false === $key) {
			throw new \RuntimeException('Failed to generate P-256 VAPID keypair.');
		}

		$privatePem = '';
		if (!openssl_pkey_export($key, $privatePem)) {
			throw new \RuntimeException('Failed to export P-256 VAPID private key.');
		}

		$details = openssl_pkey_get_details($key);
		if (!is_array($details) || !isset($details['ec']['x'], $details['ec']['y'])) {
			throw new \RuntimeException('Failed to extract P-256 VAPID public key coordinates.');
		}

		$publicRaw = "\x04".
			str_pad((string) $details['ec']['x'], 32, "\x00", STR_PAD_LEFT).
			str_pad((string) $details['ec']['y'], 32, "\x00", STR_PAD_LEFT);

		return [
			'publicKeyBase64Url' => WebPushPayloadEncryptor::base64UrlEncode($publicRaw),
			'privatePem' => $privatePem,
		];
	}
}
