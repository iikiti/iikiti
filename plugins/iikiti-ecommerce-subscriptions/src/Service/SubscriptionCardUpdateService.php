<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions\Service;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionCardUpdateToken;
use iikiti\Extension\EcommerceSubscriptions\Entity\SubscriptionDunningAttempt;

/**
 * Atomic, race-safe card-update committer shared across sync return-URL completion,
 * Square nonce completion, and async webhook completion.
 *
 * Callers MUST execute external gateway HTTP calls (confirmUpdateSession / saveCardFromNonce)
 * BEFORE calling applyVerifiedCardUpdate() so DB locks never span network I/O.
 */
final readonly class SubscriptionCardUpdateService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private SubscriptionDunningService $dunningService,
		private AuditRecorder $auditRecorder,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * @return array{applied: bool, subscription: Subscription|null, retryOutcome: DunningOutcome|null}
	 */
	public function applyVerifiedCardUpdate(
		int $siteId,
		int $subscriptionId,
		?int $tokenId,
		#[\SensitiveParameter]
		string $paymentMethodTokenRef,
		#[\SensitiveParameter]
		?string $externalCustomerId,
		string $actorType = 'user',
	): array {
		$cleanRef = trim($paymentMethodTokenRef);
		if ('' === $cleanRef || $siteId <= 0 || $subscriptionId <= 0) {
			return ['applied' => false, 'subscription' => null, 'retryOutcome' => null];
		}

		$now = new \DateTimeImmutable();

		/** @var array{applied: bool, subscription: ?Subscription} $tx */
		$tx = $this->entityManager->wrapInTransaction(function () use ($siteId, $subscriptionId, $tokenId, $cleanRef, $externalCustomerId, $now): array {
			$conn = $this->entityManager->getConnection();
			if ($conn->getDatabasePlatform() instanceof PostgreSQLPlatform) {
				$conn->executeStatement(
					'SELECT pg_advisory_xact_lock(hashtextextended(:lockKey, 0))',
					['lockKey' => sprintf('ecom_sub:%d:%d', $siteId, $subscriptionId)],
				);
			}

			$sub = $this->entityManager->getRepository(Subscription::class)->findOneBy([
				'id' => $subscriptionId,
				'siteId' => $siteId,
			]);
			if (!$sub instanceof Subscription) {
				return ['applied' => false, 'subscription' => null];
			}
			if ($this->entityManager->contains($sub)) {
				$this->entityManager->refresh($sub);
			}

			// Re-verify allowed subscription state inside the advisory lock.
			$isExhaustedPaused = Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus();
			if (!in_array($sub->getState(), [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING, Subscription::STATE_PAST_DUE], true) && !$isExhaustedPaused) {
				return ['applied' => false, 'subscription' => $sub];
			}

			// Re-read/refresh the winning token inside the advisory lock so concurrent sync + async racers cannot double-apply.
			if (null !== $tokenId) {
				$token = $this->entityManager->find(SubscriptionCardUpdateToken::class, $tokenId);
				if (!$token instanceof SubscriptionCardUpdateToken) {
					return ['applied' => false, 'subscription' => $sub];
				}
				if ($this->entityManager->contains($token)) {
					$this->entityManager->refresh($token);
				}
				if (
					$token->getSiteId() !== $siteId ||
					$token->getSubscriptionId() !== $subscriptionId ||
					!$token->isUsable($now)
				) {
					return ['applied' => false, 'subscription' => $sub];
				}
				$token->markUsed($now);
			}

			$sub->setPaymentMethodTokenRef($cleanRef);
			if (null !== $externalCustomerId && '' !== trim($externalCustomerId)) {
				$sub->setExternalCustomerId(trim($externalCustomerId));
			}
			$this->entityManager->flush();

			// Revoke all remaining active tokens atomically INSIDE the advisory-locked transaction.
			$this->entityManager->createQueryBuilder()->
				update(SubscriptionCardUpdateToken::class, 't')->
				set('t.revokedAt', ':now')->
				where('t.siteId = :siteId AND t.subscriptionId = :subId AND t.revokedAt IS NULL AND t.usedAt IS NULL')->
				setParameter('now', $now)->
				setParameter('siteId', $siteId)->
				setParameter('subId', $subscriptionId)->
				getQuery()->
				execute();

			return ['applied' => true, 'subscription' => $sub];
		});

		if (!$tx['applied'] || !$tx['subscription'] instanceof Subscription) {
			return ['applied' => false, 'subscription' => $tx['subscription'], 'retryOutcome' => null];
		}

		$sub = $tx['subscription'];
		// Refresh any already-managed token entities after DQL bulk revocation so callers in the same EM see revokedAt.
		foreach ($this->entityManager->getUnitOfWork()->getIdentityMap()[SubscriptionCardUpdateToken::class] ?? [] as $managedToken) {
			if (
				$managedToken instanceof SubscriptionCardUpdateToken &&
				$managedToken->getSiteId() === $siteId &&
				$managedToken->getSubscriptionId() === $subscriptionId
			) {
				$this->entityManager->refresh($managedToken);
			}
		}

		$this->auditRecorder->record(
			sprintf('Updated payment method for subscription #%d', $subscriptionId),
			'ecom_sub_card_updated',
			'ecommerce_subscription',
			$subscriptionId,
			['gateway_code' => $sub->getGatewayCode()],
			siteId: $siteId,
			actorType: $actorType,
		);

		$this->pipelineDispatcher?->dispatch(
			$siteId,
			'ecommerce.subscription.payment_method_updated',
			[
				'subscription_id' => $subscriptionId,
				'site_id' => $siteId,
				'user_id' => $sub->getUserId(),
			],
		);

		$retryOutcome = null;
		if (
			Subscription::STATE_PAST_DUE === $sub->getState() ||
			(Subscription::STATE_PAUSED === $sub->getState() && Subscription::DUNNING_EXHAUSTED === $sub->getDunningStatus())
		) {
			$retryOutcome = $this->dunningService->attemptRetry($siteId, $subscriptionId, SubscriptionDunningAttempt::SOURCE_CARD_UPDATE);
		}

		return ['applied' => true, 'subscription' => $sub, 'retryOutcome' => $retryOutcome];
	}
}
