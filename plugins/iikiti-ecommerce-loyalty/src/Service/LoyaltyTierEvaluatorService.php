<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Security\UserGroupMembershipService;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTier;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTierHistory;
use iikiti\Extension\EcommerceLoyalty\Pipeline\LoyaltyPipelineProvider;

/**
 * Evaluates VIP tier qualification (rolling window or lifetime, points or spend),
 * manages grace-period demotion deferral, records tier history, and reconciles
 * UserGroup memberships under the `loyalty:<siteId>` provenance source.
 */
final readonly class LoyaltyTierEvaluatorService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private UserGroupMembershipService $groupMemberships,
		private AuditRecorder $auditRecorder,
		private DatabaseTableNameResolver $tableNames,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	/**
	 * Pure decision helper determining the target tier transition given current state and grace period.
	 *
	 * @return array{transition: 'none'|'upgrade'|'start_grace'|'keep_grace'|'downgrade', graceUntil: ?\DateTimeImmutable, reason: string}
	 */
	public static function decideTransition(
		?LoyaltyTier $currentTier,
		?LoyaltyTier $qualifiedTier,
		?\DateTimeImmutable $currentGraceUntil,
		int $tierGraceDays,
		\DateTimeImmutable $now,
		bool $forceImmediateDemotion = false,
	): array {
		$currentRank = $currentTier?->getRankOrder() ?? -1;
		$qualifiedRank = $qualifiedTier?->getRankOrder() ?? -1;

		if ($qualifiedRank > $currentRank) {
			return [
				'transition' => 'upgrade',
				'graceUntil' => null,
				'reason' => null === $currentTier ? LoyaltyTierHistory::REASON_QUALIFIED : LoyaltyTierHistory::REASON_UPGRADED,
			];
		}

		if ($qualifiedRank === $currentRank) {
			return [
				'transition' => 'none',
				'graceUntil' => null,
				'reason' => '',
			];
		}

		// Demotion case ($qualifiedRank < $currentRank)
		if ($forceImmediateDemotion || $tierGraceDays <= 0) {
			return [
				'transition' => 'downgrade',
				'graceUntil' => null,
				'reason' => $forceImmediateDemotion ? LoyaltyTierHistory::REASON_ADMIN_RECALCULATED : LoyaltyTierHistory::REASON_DOWNGRADED_GRACE_EXPIRED,
			];
		}

		if (null === $currentGraceUntil) {
			return [
				'transition' => 'start_grace',
				'graceUntil' => $now->modify(sprintf('+%d days', $tierGraceDays)),
				'reason' => '',
			];
		}

		if ($now >= $currentGraceUntil) {
			return [
				'transition' => 'downgrade',
				'graceUntil' => null,
				'reason' => LoyaltyTierHistory::REASON_DOWNGRADED_GRACE_EXPIRED,
			];
		}

		return [
			'transition' => 'keep_grace',
			'graceUntil' => $currentGraceUntil,
			'reason' => '',
		];
	}

	public function evaluateAndSync(
		int $siteId,
		int $userId,
		string $actorType = 'system',
		bool $forceImmediateDemotion = false,
		?\DateTimeImmutable $now = null,
	): ?LoyaltyTier {
		$now ??= new \DateTimeImmutable();
		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy(['siteId' => $siteId]);
		if (null === $program) {
			return null;
		}

		$result = $this->entityManager->wrapInTransaction(function () use ($siteId, $userId, $program, $actorType, $forceImmediateDemotion, $now): array {
			$account = $this->ledgerService->acquireAccountLock($siteId, $userId);
			$qualifyingValue = $this->computeQualifyingValue($siteId, (int) $account->getId(), $program, $now);

			/** @var list<LoyaltyTier> $activeTiers */
			$activeTiers = $this->entityManager->getRepository(LoyaltyTier::class)->findBy(
				['siteId' => $siteId, 'isActive' => true],
				['rankOrder' => 'ASC'],
			);

			$currentTier = null;
			if (null !== $account->getCurrentTierId()) {
				foreach ($activeTiers as $t) {
					if ($t->getId() === $account->getCurrentTierId()) {
						$currentTier = $t;
						break;
					}
				}
				if (null === $currentTier) {
					$currentTier = $this->entityManager->find(LoyaltyTier::class, $account->getCurrentTierId());
				}
			}

			$qualifiedTier = null;
			foreach ($activeTiers as $tier) {
				if ($qualifyingValue >= $tier->getThresholdValue()) {
					$qualifiedTier = $tier;
				}
			}

			$currentInactive = null !== $currentTier && !$currentTier->isActive();
			$decision = self::decideTransition(
				$currentTier,
				$qualifiedTier,
				$account->getTierGraceUntil(),
				$program->getTierGraceDays(),
				$now,
				$forceImmediateDemotion || $currentInactive,
			);

			$changed = false;
			$fromTierId = $account->getCurrentTierId();
			$effectiveTier = $currentTier;
			$resolvedReason = $decision['reason'];

			if ('upgrade' === $decision['transition'] || 'downgrade' === $decision['transition']) {
				$effectiveTier = $qualifiedTier;
				$account->setCurrentTierId($qualifiedTier?->getId());
				$account->setTierQualifiedAt(null !== $qualifiedTier ? $now : null);
				$account->setTierGraceUntil(null);

				$resolvedReason = $currentInactive ? LoyaltyTierHistory::REASON_TIER_DEACTIVATED : $decision['reason'];
				$this->entityManager->persist(new LoyaltyTierHistory(
					siteId: $siteId,
					accountId: (int) $account->getId(),
					fromTierId: $fromTierId,
					toTierId: $qualifiedTier?->getId(),
					qualifyingValue: $qualifyingValue,
					reason: $resolvedReason,
				));
				$changed = true;
			} elseif ('start_grace' === $decision['transition']) {
				$account->setTierGraceUntil($decision['graceUntil']);
			} elseif ('none' === $decision['transition'] && null !== $account->getTierGraceUntil()) {
				$account->setTierGraceUntil(null);
			}

			// Always advance updated_at on evaluation so EvaluateLoyaltyTiersTask rotates past 200 accounts.
			$account->touch();
			$this->entityManager->flush();

			// Reconcile UserGroup memberships inside the advisory-locked transaction to prevent out-of-order races.
			$targetGroups = null !== $effectiveTier && null !== $effectiveTier->getUserGroupId() ?
				[$effectiveTier->getUserGroupId()] :
				[];

			$this->groupMemberships->reconcileSourceMemberships(
				UserGroupMembershipService::loyaltySourceKey($siteId),
				$userId,
				$targetGroups,
				actorType: $actorType,
				siteId: $siteId,
			);

			return [
				'account' => $account,
				'effectiveTier' => $effectiveTier,
				'changed' => $changed,
				'fromTierId' => $fromTierId,
				'qualifyingValue' => $qualifyingValue,
				'reason' => $resolvedReason,
			];
		});

		/** @var LoyaltyTier|null $effectiveTier */
		$effectiveTier = $result['effectiveTier'];

		if ($result['changed']) {
			/** @var LoyaltyAccount $account */
			$account = $result['account'];
			$fromLabel = null !== $result['fromTierId'] ? '#'.$result['fromTierId'] : 'none';
			$toLabel = null !== $effectiveTier ? $effectiveTier->getSlug() : 'none';
			$this->auditRecorder->record(
				summary: sprintf('Loyalty tier changed for user #%d (%s → %s)', $userId, $fromLabel, $toLabel),
				action: 'ecom_loyalty_tier_changed',
				objectType: 'ecommerce_loyalty_accounts',
				objectId: $account->getId(),
				siteId: $siteId,
				actorType: $actorType,
			);

			$this->pipelineDispatcher?->dispatch(
				$siteId,
				LoyaltyPipelineProvider::TRIGGER_TIER_CHANGED,
				[
					'site_id' => $siteId,
					'user_id' => $userId,
					'from_tier_id' => $result['fromTierId'] ?? 0,
					'to_tier_id' => $effectiveTier?->getId() ?? 0,
					'to_tier_slug' => $effectiveTier?->getSlug() ?? '',
					'qualifying_value' => $result['qualifyingValue'],
					'reason' => $result['reason'],
				],
			);
		}

		return $effectiveTier;
	}

	public function computeQualifyingValue(
		int $siteId,
		int $accountId,
		LoyaltyProgram $program,
		?\DateTimeImmutable $now = null,
	): int {
		$now ??= new \DateTimeImmutable();
		$column = LoyaltyProgram::TIER_BASIS_SPEND_MINOR === $program->getTierBasis() ?
			'qualifying_spend_minor' :
			'qualifying_points';

		$params = [
			'siteId' => $siteId,
			'accountId' => $accountId,
		];
		$windowSql = '';
		if (null !== $program->getTierEvaluationWindowDays()) {
			$since = $now->modify(sprintf('-%d days', $program->getTierEvaluationWindowDays()));
			$windowSql = ' AND created_at >= :since';
			$params['since'] = $since->format(\DateTimeInterface::ATOM);
		}

		$sum = $this->entityManager->getConnection()->fetchOne(
			sprintf(
				'SELECT COALESCE(SUM(%s), 0) FROM %s WHERE site_id = :siteId AND account_id = :accountId%s',
				$column,
				$this->tableNames->resolve('ecommerce_loyalty_ledger'),
				$windowSql,
			),
			$params,
		);

		return max(0, (int) $sum);
	}

	public function resolveCurrentTierMultiplierBps(int $siteId, int $userId): int
	{
		$account = $this->ledgerService->findAccount($siteId, $userId);
		if (null === $account || null === $account->getCurrentTierId()) {
			return 10000;
		}
		/** @var LoyaltyTier|null $tier */
		$tier = $this->entityManager->find(LoyaltyTier::class, $account->getCurrentTierId());

		return null !== $tier && $tier->isActive() ? $tier->getEarnMultiplierBps() : 10000;
	}
}
