<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicenseActivation;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Handles advisory-locked license activation, verification (with throttled heartbeats),
 * and seat deactivation. Always fails closed with uniform errors for invalid/inactive keys.
 */
final class LicenseActivationService
{
	public const string ERROR_INVALID_OR_INACTIVE = 'invalid_or_inactive_license';
	public const string ERROR_SEAT_LIMIT_REACHED = 'seat_limit_reached';
	public const string ERROR_ACTIVATION_NOT_FOUND = 'activation_not_found';

	private const int HEARTBEAT_THROTTLE_SECONDS = 300; // 5 minutes

	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly LicenseKeyService $keyService,
		private readonly OfflineLeaseSigner $leaseSigner,
		private readonly AuditRecorder $auditRecorder,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @return array{activation: array<string, mixed>, license: array<string, mixed>, offlineLease: ?string}
	 */
	public function activate(
		int $siteId,
		#[\SensitiveParameter]
		string $rawKey,
		string $fingerprint,
		string $deviceLabel = '',
		?string $clientIp = null,
		?string $userAgent = null,
	): array {
		$fingerprint = trim($fingerprint);
		if ('' === $fingerprint) {
			throw new \InvalidArgumentException('A machine fingerprint is required.');
		}

		$found = $this->findLicenseByRawKey($siteId, $rawKey);
		if (null === $found || null === $found->getId()) {
			throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
		}

		$licenseId = $found->getId();
		$candidateFpHashes = $this->keyService->candidateFingerprintHashes($siteId, $fingerprint);
		$activeFpHash = $this->keyService->hashFingerprint($siteId, $fingerprint);
		$ipHash = $this->keyService->hashClientIp($siteId, $clientIp);

		$result = $this->entityManager->wrapInTransaction(function () use (
			$siteId,
			$licenseId,
			$candidateFpHashes,
			$activeFpHash,
			$deviceLabel,
			$ipHash,
			$userAgent,
		): array {
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_lic:%d:%d', $siteId, $licenseId)],
			);

			$license = $this->entityManager->find(License::class, $licenseId, LockMode::PESSIMISTIC_WRITE);
			$now = new \DateTimeImmutable();
			if (!$license instanceof License || $license->getSiteId() !== $siteId || !$license->isUsableAt($now)) {
				throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
			}

			$policy = $this->entityManager->find(LicensePolicy::class, $license->getPolicyId());
			if (!$policy instanceof LicensePolicy) {
				throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
			}

			$existing = $this->findActiveActivationByHashes($siteId, $licenseId, $candidateFpHashes);
			$isNew = false;

			if ($existing instanceof LicenseActivation) {
				$existing->recordHeartbeat($now);
				if ('' !== trim($deviceLabel)) {
					$existing->setDeviceLabel($deviceLabel);
				}
				$activation = $existing;
			} else {
				$maxSeats = $license->getMaxSeats();
				if (null !== $maxSeats && $license->getActiveSeatsCount() >= $maxSeats) {
					throw new \DomainException(self::ERROR_SEAT_LIMIT_REACHED);
				}

				$activation = new LicenseActivation(
					siteId: $siteId,
					licenseId: $licenseId,
					machineFingerprintHash: $activeFpHash,
					deviceLabel: $deviceLabel,
					ipHash: $ipHash,
					userAgent: $userAgent,
				);
				$this->entityManager->persist($activation);
				$license->incrementActiveSeatsCount();
				$isNew = true;
			}

			$this->entityManager->flush();

			return [
				'license' => $license,
				'policy' => $policy,
				'activation' => $activation,
				'isNew' => $isNew,
			];
		});

		/** @var License $license */
		$license = $result['license'];
		/** @var LicensePolicy $policy */
		$policy = $result['policy'];
		/** @var LicenseActivation $activation */
		$activation = $result['activation'];
		$isNew = $result['isNew'];

		$offlineLease = $policy->getOfflineLeaseTtlSeconds() > 0 ?
			$this->leaseSigner->signLease($license, $policy, $activation->getMachineFingerprintHash()) :
			null;

		if ($isNew) {
			$safePayload = $this->safeEventPayload($license, $activation);
			$this->auditRecorder->record(
				summary: sprintf('Activated seat on license #%d', $licenseId),
				action: 'ecom_lic_activated',
				objectType: 'ecommerce_license',
				objectId: $licenseId,
				afterState: $safePayload,
				siteId: $siteId,
				actorType: 'client',
			);
			$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
				siteId: $siteId,
				eventType: 'ecommerce.license.activated',
				data: $safePayload,
			));
			$this->pipelineDispatcher?->dispatch($siteId, 'ecommerce.license.activated', $safePayload);
		}

		return [
			'activation' => $activation->toPublicArray(),
			'license' => $license->toClientArray($policy->getKeyPrefix()),
			'offlineLease' => $offlineLease,
		];
	}

	/**
	 * Verifies a license key (and optional device fingerprint), throttling heartbeat updates to >5 minutes.
	 *
	 * @return array{valid: bool, license: array<string, mixed>, activation: ?array<string, mixed>, offlineLease: ?string}
	 */
	public function verify(
		int $siteId,
		#[\SensitiveParameter]
		string $rawKey,
		?string $fingerprint = null,
	): array {
		$license = $this->findLicenseByRawKey($siteId, $rawKey);
		$now = new \DateTimeImmutable();
		if (null === $license || null === $license->getId() || !$license->isUsableAt($now)) {
			throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
		}

		$policy = $this->entityManager->find(LicensePolicy::class, $license->getPolicyId());
		if (!$policy instanceof LicensePolicy) {
			throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
		}

		$activation = null;
		$fpHash = null;
		if (null !== $fingerprint && '' !== trim($fingerprint)) {
			$candidateFpHashes = $this->keyService->candidateFingerprintHashes($siteId, $fingerprint);
			$activation = $this->findActiveActivationByHashes($siteId, $license->getId(), $candidateFpHashes);
			if (!$activation instanceof LicenseActivation) {
				throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
			}

			$fpHash = $activation->getMachineFingerprintHash();
			$elapsed = $now->getTimestamp() - $activation->getLastHeartbeatAt()->getTimestamp();
			if ($elapsed >= self::HEARTBEAT_THROTTLE_SECONDS) {
				$activation->recordHeartbeat($now);
				$this->entityManager->flush();
			}
		}

		$offlineLease = $policy->getOfflineLeaseTtlSeconds() > 0 ?
			$this->leaseSigner->signLease($license, $policy, $fpHash) :
			null;

		return [
			'valid' => true,
			'license' => $license->toClientArray($policy->getKeyPrefix()),
			'activation' => $activation?->toPublicArray(),
			'offlineLease' => $offlineLease,
		];
	}

	/**
	 * Deactivates a seat by license key + machine fingerprint (client-initiated).
	 *
	 * @return array<string, mixed>
	 */
	public function deactivate(
		int $siteId,
		#[\SensitiveParameter]
		string $rawKey,
		string $fingerprint,
	): array {
		$license = $this->findLicenseByRawKey($siteId, $rawKey);
		if (null === $license || null === $license->getId() || !$license->isUsableAt(new \DateTimeImmutable())) {
			throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
		}

		$candidateFpHashes = $this->keyService->candidateFingerprintHashes($siteId, $fingerprint);
		$activation = $this->findActiveActivationByHashes($siteId, $license->getId(), $candidateFpHashes);
		if (!$activation instanceof LicenseActivation || null === $activation->getId()) {
			throw new \DomainException(self::ERROR_INVALID_OR_INACTIVE);
		}

		return $this->deactivateByActivationId($siteId, $license->getId(), $activation->getId(), LicenseActivation::ACTOR_CLIENT);
	}

	/**
	 * Deactivates a specific activation record inside an advisory-locked transaction.
	 *
	 * @return array<string, mixed>
	 */
	public function deactivateByActivationId(
		int $siteId,
		int $licenseId,
		int $activationId,
		string $actorType = LicenseActivation::ACTOR_ADMIN,
	): array {
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId, $activationId, $actorType): array {
			$this->entityManager->getConnection()->executeStatement(
				'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
				['lockKey' => sprintf('ecom_lic:%d:%d', $siteId, $licenseId)],
			);

			$license = $this->entityManager->find(License::class, $licenseId, LockMode::PESSIMISTIC_WRITE);
			if (!$license instanceof License || $license->getSiteId() !== $siteId) {
				throw new \InvalidArgumentException(sprintf('License #%d not found.', $licenseId));
			}

			$activation = $this->entityManager->getRepository(LicenseActivation::class)->findOneBy([
				'id' => $activationId,
				'licenseId' => $licenseId,
				'siteId' => $siteId,
			]);
			if (!$activation instanceof LicenseActivation) {
				throw new \DomainException(self::ERROR_ACTIVATION_NOT_FOUND);
			}

			$wasActive = $activation->isActive();
			if ($wasActive) {
				$activation->deactivate($actorType);
				$license->decrementActiveSeatsCount();
				$this->entityManager->flush();
			}

			return ['license' => $license, 'activation' => $activation, 'wasActive' => $wasActive];
		});

		/** @var License $license */
		$license = $result['license'];
		/** @var LicenseActivation $activation */
		$activation = $result['activation'];

		if ($result['wasActive']) {
			$safePayload = $this->safeEventPayload($license, $activation);
			$auditActor = in_array($actorType, ['client', 'system'], true) ? 'system' : 'user';
			$this->auditRecorder->record(
				summary: sprintf('Deactivated seat #%d on license #%d (%s)', $activationId, $licenseId, $actorType),
				action: 'ecom_lic_deactivated',
				objectType: 'ecommerce_license',
				objectId: $licenseId,
				afterState: $safePayload,
				siteId: $siteId,
				actorType: $auditActor,
			);
			$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
				siteId: $siteId,
				eventType: 'ecommerce.license.deactivated',
				data: $safePayload,
			));
			$this->pipelineDispatcher?->dispatch($siteId, 'ecommerce.license.deactivated', $safePayload);
		}

		return $activation->toPublicArray();
	}

	private function findLicenseByRawKey(int $siteId, #[\SensitiveParameter] string $rawKey): ?License
	{
		$candidates = $this->keyService->candidateLicenseKeyHashes($siteId, $rawKey);
		if ([] === $candidates) {
			return null;
		}

		/** @var list<License> $matches */
		$matches = $this->entityManager->getRepository(License::class)->findBy([
			'siteId' => $siteId,
			'keyHash' => $candidates,
		]);

		return $matches[0] ?? null;
	}

	/**
	 * @param list<string> $candidateHashes
	 */
	private function findActiveActivationByHashes(int $siteId, int $licenseId, array $candidateHashes): ?LicenseActivation
	{
		if ([] === $candidateHashes) {
			return null;
		}

		/** @var list<LicenseActivation> $matches */
		$matches = $this->entityManager->getRepository(LicenseActivation::class)->findBy([
			'siteId' => $siteId,
			'licenseId' => $licenseId,
			'machineFingerprintHash' => $candidateHashes,
			'deactivatedAt' => null,
		]);

		return $matches[0] ?? null;
	}

	/** @return array<string, mixed> */
	private function safeEventPayload(License $license, LicenseActivation $activation): array
	{
		return [
			'site_id' => $license->getSiteId(),
			'license_id' => $license->getId(),
			'activation_id' => $activation->getId(),
			'policy_id' => $license->getPolicyId(),
			'key_last4' => $license->getKeyLast4(),
			'state' => $license->getState(),
			'active_seats_count' => $license->getActiveSeatsCount(),
			'max_seats' => $license->getMaxSeats(),
			'device_label' => $activation->getDeviceLabel(),
		];
	}
}
