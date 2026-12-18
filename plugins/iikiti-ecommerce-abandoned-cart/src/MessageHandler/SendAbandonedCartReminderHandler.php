<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceAbandonedCart\MessageHandler;

use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartRecovery;
use iikiti\Extension\EcommerceAbandonedCart\Entity\AbandonedCartSequence;
use iikiti\Extension\EcommerceAbandonedCart\Message\SendAbandonedCartReminderMessage;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;

#[AsMessageHandler]
final class SendAbandonedCartReminderHandler
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly EmailSenderInterface $emailSender,
		private readonly AuditRecorder $auditRecorder,
		#[Autowire('%kernel.secret%')]
		private readonly string $appSecret = '',
	) {
	}

	public function __invoke(SendAbandonedCartReminderMessage $message): void
	{
		$shouldSend = false;
		$email = '';
		$senderKey = 'ecommerce.abandoned_cart.reminder';
		$subjectOverride = null;
		$couponCode = null;
		$cartId = 0;
		$recoveryToken = '';
		$unsubscribeToken = '';

		// Phase 1: Validate eligibility, verify tenant-scoped promotion, mint idempotent coupon, and rotate fresh tokens for this send.
		$this->entityManager->wrapInTransaction(function () use (
			$message,
			&$shouldSend,
			&$email,
			&$senderKey,
			&$subjectOverride,
			&$couponCode,
			&$cartId,
			&$recoveryToken,
			&$unsubscribeToken,
		): void {
			/** @var AbandonedCartRecovery|null $recovery */
			$recovery = $this->entityManager->find(AbandonedCartRecovery::class, $message->recoveryId, LockMode::PESSIMISTIC_WRITE);
			if (null === $recovery || $recovery->getSiteId() !== $message->siteId) {
				return;
			}
			if (!$recovery->isConsentGranted()) {
				return;
			}
			if (!in_array($recovery->getStatus(), [AbandonedCartRecovery::STATUS_PENDING, AbandonedCartRecovery::STATUS_IN_PROGRESS], true)) {
				return;
			}
			if ($recovery->getLastStepSent() >= $message->stepNumber) {
				return;
			}

			// Verify cart still has items.
			$itemCount = (int) $this->entityManager->getConnection()->fetchOne(
				'SELECT COUNT(*) FROM ecommerce_cart_items WHERE cart_id = :cartId',
				['cartId' => $recovery->getCartId()],
			);
			if ($itemCount <= 0) {
				$recovery->setStatus(AbandonedCartRecovery::STATUS_EXPIRED)->setNextSendAt(null);
				$this->entityManager->flush();

				return;
			}

			/** @var AbandonedCartSequence|null $step */
			$step = $this->entityManager->getRepository(AbandonedCartSequence::class)->findOneBy([
				'siteId' => $message->siteId,
				'stepNumber' => $message->stepNumber,
				'enabled' => true,
			]);
			if (null === $step) {
				$recovery->setStatus(AbandonedCartRecovery::STATUS_EXPIRED)->setNextSendAt(null);
				$this->entityManager->flush();

				return;
			}

			// Optional single-use coupon minting (deterministic per recovery+step so retries are idempotent; tenant-checked).
			if (null !== $step->getCouponPromotionId() && null === $recovery->getGeneratedCouponCode()) {
				$promoBelongsToSite = (bool) $this->entityManager->getConnection()->fetchOne(
					'SELECT 1 FROM ecommerce_promotions WHERE id = :promoId AND site_id = :siteId',
					['promoId' => $step->getCouponPromotionId(), 'siteId' => $message->siteId],
				);
				if ($promoBelongsToSite) {
					$generated = 'REC-'.strtoupper(substr(hash_hmac('sha256', sprintf('coupon:%d:%d:%d', $message->siteId, $message->recoveryId, $message->stepNumber), $this->appSecret), 0, 10));
					$expiresAt = new \DateTimeImmutable()->modify(sprintf('+%d hours', $step->getCouponExpiryHours() ?? 48));
					$this->entityManager->getConnection()->executeStatement(
						'INSERT INTO ecommerce_coupons (site_id, promotion_id, code_normalized, max_uses, max_uses_per_customer, used_count, enabled, expires_at, require_authenticated_identity)
						 VALUES (:siteId, :promoId, :code, 1, 1, 0, TRUE, :expiresAt, FALSE)
						 ON CONFLICT DO NOTHING',
						[
							'siteId' => $message->siteId,
							'promoId' => $step->getCouponPromotionId(),
							'code' => $generated,
							'expiresAt' => $expiresAt->format('Y-m-d H:i:sP'),
						],
					);
					$recovery->setGeneratedCouponCode($generated);
				}
			}

			$recoveryToken = bin2hex(random_bytes(24));
			$unsubscribeToken = bin2hex(random_bytes(24));
			$recovery->rotateTokenHashes(
				hash_hmac('sha256', 'rec:'.$recoveryToken, $this->appSecret),
				hash_hmac('sha256', 'unsub:'.$unsubscribeToken, $this->appSecret),
			);
			$this->entityManager->flush();

			$email = $recovery->getCustomerEmail();
			$senderKey = $step->getSenderKey();
			$subjectOverride = $step->getSubjectOverride();
			$couponCode = $recovery->getGeneratedCouponCode();
			$cartId = $recovery->getCartId();
			$shouldSend = true;
		});

		if (!$shouldSend || '' === $email) {
			return;
		}

		$recoveryUrl = '/api/ecommerce/v1/abandoned-cart/recover/'.rawurlencode($recoveryToken);
		$unsubscribeUrl = '/api/ecommerce/v1/abandoned-cart/unsubscribe/'.rawurlencode($unsubscribeToken);

		// Phase 2: Send email BEFORE advancing lastStepSent so Messenger retries on transient mail failures.
		$this->emailSender->send(new OutboundEmail(
			senderKey: $senderKey,
			siteId: $message->siteId,
			recipients: [new Address($email)],
			context: [
				'cart_id' => $cartId,
				'step_number' => $message->stepNumber,
				'coupon_code' => $couponCode,
				'recovery_url' => $recoveryUrl,
				'unsubscribe_url' => $unsubscribeUrl,
			],
			idempotencyKey: sprintf('ecom_ac:%d:%d:%d', $message->siteId, $message->recoveryId, $message->stepNumber),
			deliveryMode: DeliveryMode::Auto,
			subjectOverride: $subjectOverride,
			headers: [
				'List-Unsubscribe' => sprintf('<%s>', $unsubscribeUrl),
				'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
			],
		));

		// Phase 3: Advance sequence state now that delivery succeeded.
		$this->entityManager->wrapInTransaction(function () use ($message): void {
			/** @var AbandonedCartRecovery|null $recovery */
			$recovery = $this->entityManager->find(AbandonedCartRecovery::class, $message->recoveryId, LockMode::PESSIMISTIC_WRITE);
			if (null === $recovery || $recovery->getSiteId() !== $message->siteId) {
				return;
			}
			if ($recovery->getLastStepSent() >= $message->stepNumber) {
				return;
			}

			/** @var AbandonedCartSequence|null $nextStep */
			$nextStep = $this->entityManager->createQueryBuilder()->
				select('s')->
				from(AbandonedCartSequence::class, 's')->
				where('s.siteId = :siteId AND s.enabled = TRUE AND s.stepNumber > :current')->
				setParameter('siteId', $message->siteId)->
				setParameter('current', $message->stepNumber)->
				orderBy('s.stepNumber', \SortDirection::Ascending)->
				setMaxResults(1)->
				getQuery()->
				getOneOrNullResult();

			$recovery->setLastStepSent($message->stepNumber);
			if (null !== $nextStep) {
				$recovery->setStatus(AbandonedCartRecovery::STATUS_IN_PROGRESS)->
					setNextSendAt(new \DateTimeImmutable()->modify(sprintf('+%d minutes', $nextStep->getDelayMinutes())));
			} else {
				$recovery->setStatus(AbandonedCartRecovery::STATUS_EXPIRED)->setNextSendAt(null);
			}

			$this->entityManager->flush();
		});

		$this->auditRecorder->record(
			summary: sprintf('Sent abandoned cart reminder step %d for recovery #%d', $message->stepNumber, $message->recoveryId),
			action: 'ecom_ac_reminder_sent',
			objectType: 'ecommerce_abandoned_cart_recoveries',
			objectId: $message->recoveryId,
			siteId: $message->siteId,
			actorType: 'system',
		);
	}
}
