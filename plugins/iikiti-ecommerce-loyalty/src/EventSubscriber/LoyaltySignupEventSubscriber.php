<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;

/**
 * Awards one-time signup milestone points idempotently when a customer first enrolls
 * in a site's loyalty program.
 */
final readonly class LoyaltySignupEventSubscriber
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
	) {
	}

	public function awardSignupBonusIfEligible(int $siteId, int $userId): ?LoyaltyLedgerEntry
	{
		if ($siteId <= 0 || $userId <= 0) {
			return null;
		}

		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program || $program->getMilestoneSignupPoints() <= 0) {
			return null;
		}

		$idempotencyKey = sprintf('milestone_signup:%d:%d', $siteId, $userId);
		$existing = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findOneBy([
			'siteId' => $siteId,
			'idempotencyKey' => $idempotencyKey,
		]);
		if (null !== $existing) {
			return null;
		}

		$expiresAt = null !== $program->getDefaultExpiryDays() ?
			new \DateTimeImmutable()->modify(sprintf('+%d days', $program->getDefaultExpiryDays())) :
			null;

		$entry = $this->ledgerService->credit(
			siteId: $siteId,
			userId: $userId,
			points: $program->getMilestoneSignupPoints(),
			reason: LoyaltyLedgerEntry::REASON_MILESTONE_SIGNUP,
			idempotencyKey: $idempotencyKey,
			qualifyingPoints: $program->getMilestoneSignupPoints(),
			referenceType: 'user',
			referenceId: $userId,
			expiresAt: $expiresAt,
			actorType: 'system',
			auditAction: 'ecom_loyalty_points_earned',
		);

		$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');

		return $entry;
	}
}
