<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use iikiti\Extension\EcommerceLicensing\Entity\LicensePolicy;
use iikiti\Extension\EcommerceLicensing\Mail\EcommerceLicensingEmailSenderProvider;
use iikiti\Extension\EcommerceLicensing\Message\SendLicenseEmailMessage;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Workflow\WorkflowInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class LicenseLifecycleService
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		#[Target('ecommerce_license')]
		private readonly WorkflowInterface $licenseWorkflow,
		private readonly AuditRecorder $auditRecorder,
		private readonly EventDispatcherInterface $eventDispatcher,
		private readonly MessageBusInterface $messageBus,
		private readonly ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function enterGrace(int $siteId, int $licenseId, \DateTimeImmutable $graceUntil, string $actorType = 'system'): License
	{
		$license = $this->withLicenseLock($siteId, $licenseId, function (License $license) use ($graceUntil): License {
			if (!$this->licenseWorkflow->can($license, 'enter_grace')) {
				throw new \DomainException(sprintf('Cannot enter grace period from state "%s".', $license->getState()));
			}

			$this->licenseWorkflow->apply($license, 'enter_grace');
			$license->setGraceUntil($graceUntil);
			$this->entityManager->flush();

			return $license;
		});

		$this->auditRecorder->record(
			summary: sprintf('Moved license #%d to grace period', $licenseId),
			action: 'ecom_lic_suspended',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			afterState: ['state' => $license->getState(), 'graceUntil' => $graceUntil->format(\DateTimeInterface::ATOM)],
			siteId: $siteId,
			actorType: $actorType,
		);

		return $license;
	}

	public function suspend(int $siteId, int $licenseId, string $reason = '', string $actorType = 'user'): License
	{
		/** @var array{license: License, prev: string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId): array {
			$license = $this->lockLicense($siteId, $licenseId);
			if (!$this->licenseWorkflow->can($license, 'suspend')) {
				throw new \DomainException(sprintf('Cannot suspend license from state "%s".', $license->getState()));
			}

			$prev = $license->getState();
			$this->licenseWorkflow->apply($license, 'suspend');
			$this->entityManager->flush();

			return ['license' => $license, 'prev' => $prev];
		});
		$license = $result['license'];
		$prev = $result['prev'];

		$payload = $this->safePayload($license);
		if ('' !== trim($reason)) {
			$payload['reason'] = substr(trim($reason), 0, 255);
		}

		$this->auditRecorder->record(
			summary: sprintf('Suspended license #%d', $licenseId),
			action: 'ecom_lic_suspended',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			beforeState: ['state' => $prev],
			afterState: ['state' => $license->getState()],
			details: '' !== trim($reason) ? ['reason' => $reason] : [],
			siteId: $siteId,
			actorType: $actorType,
		);

		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			siteId: $siteId,
			eventType: 'ecommerce.license.suspended',
			data: $payload,
			idempotencyKey: sprintf('ecom_lic_susp:%d:%d', $licenseId, time()),
		));
		$this->pipelineDispatcher?->dispatch($siteId, 'ecommerce.license.suspended', $payload);

		return $license;
	}

	public function reactivate(int $siteId, int $licenseId, ?\DateTimeImmutable $newExpiresAt = null, string $actorType = 'user'): License
	{
		/** @var array{license: License, prev: ?string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId, $newExpiresAt): array {
			$license = $this->lockLicense($siteId, $licenseId);
			if (License::STATE_ACTIVE === $license->getState()) {
				if (null !== $newExpiresAt) {
					$license->setExpiresAt($newExpiresAt);
					$license->setGraceUntil(null);
					$this->entityManager->flush();
				}

				return ['license' => $license, 'prev' => null];
			}
			if (!$this->licenseWorkflow->can($license, 'reactivate')) {
				throw new \DomainException(sprintf('Cannot reactivate license from state "%s".', $license->getState()));
			}

			$prev = $license->getState();
			$this->licenseWorkflow->apply($license, 'reactivate');
			$license->setGraceUntil(null);
			if (null !== $newExpiresAt) {
				$license->setExpiresAt($newExpiresAt);
			}
			$this->entityManager->flush();

			return ['license' => $license, 'prev' => $prev];
		});
		$license = $result['license'];
		$prev = $result['prev'];
		if (null === $prev) {
			return $license;
		}

		$this->auditRecorder->record(
			summary: sprintf('Reactivated license #%d', $licenseId),
			action: 'ecom_lic_reactivated',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			beforeState: ['state' => $prev],
			afterState: ['state' => $license->getState(), 'expiresAt' => $license->getExpiresAt()?->format(\DateTimeInterface::ATOM)],
			siteId: $siteId,
			actorType: $actorType,
		);

		return $license;
	}

	public function expire(int $siteId, int $licenseId, string $actorType = 'system'): License
	{
		/** @var array{license: License, prev: string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId): array {
			$license = $this->lockLicense($siteId, $licenseId);
			if (!$this->licenseWorkflow->can($license, 'expire')) {
				throw new \DomainException(sprintf('Cannot expire license from state "%s".', $license->getState()));
			}

			$prev = $license->getState();
			$this->licenseWorkflow->apply($license, 'expire');
			$this->entityManager->flush();

			return ['license' => $license, 'prev' => $prev];
		});
		$license = $result['license'];
		$prev = $result['prev'];

		$payload = $this->safePayload($license);

		$this->auditRecorder->record(
			summary: sprintf('Expired license #%d', $licenseId),
			action: 'ecom_lic_expired',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			beforeState: ['state' => $prev],
			afterState: ['state' => $license->getState()],
			siteId: $siteId,
			actorType: $actorType,
		);

		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			siteId: $siteId,
			eventType: 'ecommerce.license.expired',
			data: $payload,
			idempotencyKey: sprintf('ecom_lic_exp:%d', $licenseId),
		));
		$this->pipelineDispatcher?->dispatch($siteId, 'ecommerce.license.expired', $payload);

		return $license;
	}

	public function revoke(int $siteId, int $licenseId, string $reason = 'admin_revoked', string $actorType = 'user'): License
	{
		/** @var array{license: License, prev: ?string} $result */
		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId, $reason): array {
			$license = $this->lockLicense($siteId, $licenseId);
			if (License::STATE_REVOKED === $license->getState()) {
				return ['license' => $license, 'prev' => null];
			}
			if (!$this->licenseWorkflow->can($license, 'revoke')) {
				throw new \DomainException(sprintf('Cannot revoke license from state "%s".', $license->getState()));
			}

			$prev = $license->getState();
			$this->licenseWorkflow->apply($license, 'revoke');
			$license->markRevoked($reason);
			$this->entityManager->flush();

			return ['license' => $license, 'prev' => $prev];
		});
		$license = $result['license'];
		$prev = $result['prev'];
		if (null === $prev) {
			return $license;
		}

		$payload = $this->safePayload($license);
		$payload['reason'] = $license->getRevocationReason();

		$this->auditRecorder->record(
			summary: sprintf('Revoked license #%d (%s)', $licenseId, $reason),
			action: 'ecom_lic_revoked',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			beforeState: ['state' => $prev],
			afterState: ['state' => $license->getState(), 'reason' => $license->getRevocationReason()],
			siteId: $siteId,
			actorType: $actorType,
		);

		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			siteId: $siteId,
			eventType: 'ecommerce.license.revoked',
			data: $payload,
			idempotencyKey: sprintf('ecom_lic_rev:%d', $licenseId),
		));
		$this->pipelineDispatcher?->dispatch($siteId, 'ecommerce.license.revoked', $payload);

		$policy = $this->entityManager->find(LicensePolicy::class, $license->getPolicyId());
		$prefix = $policy instanceof LicensePolicy ? $policy->getKeyPrefix() : 'LIC';
		if ('' !== $license->getCustomerEmail() && 'redacted@deleted.invalid' !== $license->getCustomerEmail()) {
			$this->messageBus->dispatch(new SendLicenseEmailMessage(
				siteId: $siteId,
				licenseId: $licenseId,
				senderKey: EcommerceLicensingEmailSenderProvider::LICENSE_REVOKED,
				recipientEmail: $license->getCustomerEmail(),
				context: [
					'masked_key' => $license->getMaskedKey($prefix),
					'reason' => $license->getRevocationReason() ?? '',
				],
				includeKey: false,
			));
		}

		return $license;
	}

	public function extendExpiry(int $siteId, int $licenseId, int $days, string $actorType = 'system'): License
	{
		if ($days <= 0) {
			throw new \InvalidArgumentException('Extension days must be greater than zero.');
		}
		$license = $this->requireLicense($siteId, $licenseId);
		$base = $license->getExpiresAt();
		$now = new \DateTimeImmutable();
		if (null === $base || $base < $now) {
			$base = $now;
		}
		$newExpiry = $base->add(new \DateInterval(sprintf('P%dD', $days)));
		$license->setExpiresAt($newExpiry);

		if (in_array($license->getState(), [License::STATE_EXPIRED, License::STATE_GRACE_PERIOD], true) && $this->licenseWorkflow->can($license, 'reactivate')) {
			$this->licenseWorkflow->apply($license, 'reactivate');
			$license->setGraceUntil(null);
		}
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Extended license #%d expiry by %d days', $licenseId, $days),
			action: 'ecom_lic_reactivated',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			afterState: ['expiresAt' => $newExpiry->format(\DateTimeInterface::ATOM), 'state' => $license->getState()],
			siteId: $siteId,
			actorType: $actorType,
		);

		return $license;
	}

	public function updateMaxSeats(int $siteId, int $licenseId, ?int $maxSeats, string $actorType = 'user'): License
	{
		$license = $this->requireLicense($siteId, $licenseId);
		$prev = $license->getMaxSeats();
		$license->setMaxSeats($maxSeats);
		$this->entityManager->flush();

		$this->auditRecorder->record(
			summary: sprintf('Updated max seats on license #%d', $licenseId),
			action: 'ecom_lic_seats_updated',
			objectType: 'ecommerce_license',
			objectId: $licenseId,
			beforeState: ['maxSeats' => $prev],
			afterState: ['maxSeats' => $license->getMaxSeats()],
			siteId: $siteId,
			actorType: $actorType,
		);

		return $license;
	}

	public function revokeAllForOrder(int $siteId, int $orderId, string $reason, string $actorType = 'system'): int
	{
		/** @var list<License> $licenses */
		$licenses = $this->entityManager->getRepository(License::class)->findBy([
			'siteId' => $siteId,
			'orderId' => $orderId,
		]);
		$count = 0;
		foreach ($licenses as $license) {
			if (License::STATE_REVOKED === $license->getState() || null === $license->getId()) {
				continue;
			}
			$this->revoke($siteId, $license->getId(), $reason, $actorType);
			++$count;
		}

		return $count;
	}

	/**
	 * Expires elapsed licenses in bounded batches (called by ExpireLicensesTask).
	 */
	public function expireElapsedBatch(int $batchSize = 200): int
	{
		$now = new \DateTimeImmutable();
		$conn = $this->entityManager->getConnection();
		$qSchema = $conn->quoteSingleIdentifier(new ObjectLookupViewBuilder()->resolveSchemaName($conn));

		$rows = $conn->fetchAllAssociative(
			sprintf(
				"SELECT id, site_id FROM %s.ecommerce_licenses
				 WHERE state IN (:states)
				   AND (
				     (state = 'grace_period' AND grace_until IS NOT NULL AND grace_until < :now)
				     OR (state <> 'grace_period' AND expires_at IS NOT NULL AND expires_at < :now)
				   )
				 ORDER BY expires_at ASC NULLS LAST
				 LIMIT :limit",
				$qSchema,
			),
			[
				'states' => [License::STATE_ACTIVE, License::STATE_GRACE_PERIOD, License::STATE_SUSPENDED],
				'now' => $now->format('Y-m-d H:i:sP'),
				'limit' => $batchSize,
			],
			[
				'states' => ArrayParameterType::STRING,
				'limit' => ParameterType::INTEGER,
			],
		);

		$expired = 0;
		foreach ($rows as $row) {
			try {
				$this->expire((int) $row['site_id'], (int) $row['id'], 'system');
				++$expired;
			} catch (\DomainException) {
				continue;
			}
		}

		return $expired;
	}

	private function lockLicense(int $siteId, int $licenseId): License
	{
		$this->entityManager->getConnection()->executeStatement(
			'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
			['lockKey' => sprintf('ecom_lic:%d:%d', $siteId, $licenseId)],
		);

		$license = $this->entityManager->find(License::class, $licenseId, LockMode::PESSIMISTIC_WRITE);
		if (!$license instanceof License || $license->getSiteId() !== $siteId) {
			throw new \InvalidArgumentException(sprintf('License #%d not found.', $licenseId));
		}

		return $license;
	}

	/**
	 * @param callable(License): License $callback
	 */
	private function withLicenseLock(int $siteId, int $licenseId, callable $callback): License
	{
		/** @var License $license */
		$license = $this->entityManager->wrapInTransaction(function () use ($siteId, $licenseId, $callback): License {
			return $callback($this->lockLicense($siteId, $licenseId));
		});

		return $license;
	}

	private function requireLicense(int $siteId, int $licenseId): License
	{
		$license = $this->entityManager->getRepository(License::class)->findOneBy([
			'id' => $licenseId,
			'siteId' => $siteId,
		]);
		if (!$license instanceof License) {
			throw new \InvalidArgumentException(sprintf('License #%d not found.', $licenseId));
		}

		return $license;
	}

	/** @return array<string, mixed> */
	private function safePayload(License $license): array
	{
		return [
			'site_id' => $license->getSiteId(),
			'license_id' => $license->getId(),
			'policy_id' => $license->getPolicyId(),
			'order_id' => $license->getOrderId(),
			'subscription_id' => $license->getSubscriptionId(),
			'key_last4' => $license->getKeyLast4(),
			'state' => $license->getState(),
			'active_seats_count' => $license->getActiveSeatsCount(),
			'max_seats' => $license->getMaxSeats(),
		];
	}
}
