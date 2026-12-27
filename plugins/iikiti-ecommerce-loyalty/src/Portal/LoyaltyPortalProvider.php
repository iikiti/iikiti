<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Portal;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\EcommerceCore\Contract\CustomerLoyaltyPortalProviderInterface;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTier;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyTierHistory;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyConversionService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Intl\Currencies;

#[AsAlias(id: CustomerLoyaltyPortalProviderInterface::class)]
final readonly class LoyaltyPortalProvider implements CustomerLoyaltyPortalProviderInterface
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyConversionService $conversionService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getCustomerLoyaltySummary(int $siteId, int $userId, int $ledgerLimit = 20): ?array
	{
		/** @var LoyaltyProgram|null $program */
		$program = $this->entityManager->getRepository(LoyaltyProgram::class)->findOneBy([
			'siteId' => $siteId,
			'enabled' => true,
		]);
		if (null === $program) {
			return null;
		}

		$now = new \DateTimeImmutable();
		$account = $this->ledgerService->findAccount($siteId, $userId);
		$balancePoints = $account?->getBalancePoints() ?? 0;
		$redeemablePoints = null !== $account && $balancePoints > 0 ?
			min($balancePoints, $this->ledgerService->getRedeemablePoints($siteId, (int) $account->getId(), $now)) :
			0;

		$baseCurrency = $program->getBaseCurrencyCode();
		$fractionDigits = Currencies::getFractionDigits($baseCurrency);
		$currencyValue = $redeemablePoints > 0 ?
			$this->conversionService->pointsToMoney($program, $redeemablePoints, $baseCurrency) :
			null;
		$currencyValueMinor = null !== $currencyValue ? $currencyValue->amountMinor : 0;
		$divisor = 10 ** $fractionDigits;
		$currencyValueFormatted = sprintf(
			'%s %s',
			$baseCurrency,
			number_format($currencyValueMinor / $divisor, $fractionDigits),
		);

		/** @var list<LoyaltyTier> $allTiers */
		$allTiers = $this->entityManager->getRepository(LoyaltyTier::class)->findBy(
			['siteId' => $siteId],
			['rankOrder' => 'ASC'],
		);
		$activeTiers = array_values(array_filter($allTiers, static fn (LoyaltyTier $t): bool => $t->isActive()));

		$currentTier = null;
		$nextTier = null;
		if (null !== $account && null !== $account->getCurrentTierId()) {
			foreach ($activeTiers as $t) {
				if ($t->getId() === $account->getCurrentTierId()) {
					$currentTier = $t;
					break;
				}
			}
		}
		foreach ($activeTiers as $t) {
			if (null === $currentTier || $t->getRankOrder() > $currentTier->getRankOrder()) {
				$nextTier = $t;
				break;
			}
		}

		$qualifyingValue = null !== $account ?
			$this->tierEvaluator->computeQualifyingValue($siteId, (int) $account->getId(), $program, $now) :
			0;

		$progressPercent = 100;
		if (null !== $nextTier && $nextTier->getThresholdValue() > 0) {
			$progressPercent = max(0, min(100, intdiv($qualifyingValue * 100, $nextTier->getThresholdValue())));
		}

		$expiringSoonPoints = 0;
		$earliestExpiresAt = null;
		$ledgerEntries = [];
		$tierHistory = [];

		if (null !== $account) {
			$accountId = (int) $account->getId();
			$warningDays = $program->getExpiryWarningDays();
			if ($warningDays > 0) {
				$cutoff = $now->modify(sprintf('+%d days', $warningDays));
				$row = $this->entityManager->getConnection()->fetchAssociative(
					sprintf(
						'SELECT COALESCE(SUM(remaining_points), 0) AS pts, MIN(expires_at) AS earliest
						FROM %s
						WHERE site_id = :siteId AND account_id = :accountId
							AND remaining_points > 0
							AND expires_at IS NOT NULL
							AND expires_at > :now
							AND expires_at <= :cutoff',
						$this->tableNames->resolve('ecommerce_loyalty_ledger'),
					),
					[
						'siteId' => $siteId,
						'accountId' => $accountId,
						'now' => $now->format(\DateTimeInterface::ATOM),
						'cutoff' => $cutoff->format(\DateTimeInterface::ATOM),
					],
				);
				if (false !== $row) {
					$expiringSoonPoints = (int) $row['pts'];
					$earliestExpiresAt = is_string($row['earliest']) ? $row['earliest'] : null;
				}
			}

			/** @var list<LoyaltyLedgerEntry> $entries */
			$entries = $this->entityManager->getRepository(LoyaltyLedgerEntry::class)->findBy(
				['siteId' => $siteId, 'accountId' => $accountId],
				['createdAt' => 'DESC', 'id' => 'DESC'],
				max(1, min(50, $ledgerLimit)),
			);
			$ledgerEntries = array_map(static fn (LoyaltyLedgerEntry $e): array => $e->toArray(), $entries);

			/** @var list<LoyaltyTierHistory> $history */
			$history = $this->entityManager->getRepository(LoyaltyTierHistory::class)->findBy(
				['siteId' => $siteId, 'accountId' => $accountId],
				['createdAt' => 'DESC', 'id' => 'DESC'],
				10,
			);
			// Include inactive tiers so historical transitions show their original names.
			$tierMap = [];
			foreach ($allTiers as $t) {
				$tierMap[(int) $t->getId()] = $t->getName();
			}
			$tierHistory = array_map(static fn (LoyaltyTierHistory $h): array => [
				'fromTierName' => null !== $h->getFromTierId() ? ($tierMap[$h->getFromTierId()] ?? '#'.$h->getFromTierId()) : null,
				'toTierName' => null !== $h->getToTierId() ? ($tierMap[$h->getToTierId()] ?? '#'.$h->getToTierId()) : null,
				'qualifyingValue' => $h->getQualifyingValue(),
				'reason' => $h->getReason(),
				'createdAt' => $h->getCreatedAt()->format(\DateTimeInterface::ATOM),
			], $history);
		}

		$lockedUntil = $account?->getBirthdayLockedUntil();
		$isBirthdayLocked = null !== $lockedUntil && $lockedUntil > $now;

		return [
			'pointsName' => $program->getPointsName(),
			'baseCurrencyCode' => $baseCurrency,
			'currencyFractionDigits' => $fractionDigits,
			'balancePoints' => $balancePoints,
			'redeemablePoints' => $redeemablePoints,
			'currencyValueMinor' => $currencyValueMinor,
			'currencyValueFormatted' => $currencyValueFormatted,
			'lifetimeEarnedPoints' => $account?->getLifetimeEarnedPoints() ?? 0,
			'lifetimeRedeemedPoints' => $account?->getLifetimeRedeemedPoints() ?? 0,
			'tierBasis' => $program->getTierBasis(),
			'qualifyingValue' => $qualifyingValue,
			'currentTier' => $currentTier?->toArray(),
			'nextTier' => $nextTier?->toArray(),
			'progressPercent' => $progressPercent,
			'tierGraceUntil' => $account?->getTierGraceUntil()?->format(\DateTimeInterface::ATOM),
			'expiringSoonPoints' => $expiringSoonPoints,
			'earliestExpiresAt' => $earliestExpiresAt,
			'birthdayPoints' => $program->getBirthdayPoints(),
			'birthMonth' => $account?->getBirthMonth(),
			'birthDay' => $account?->getBirthDay(),
			'birthdayLockedUntil' => $lockedUntil?->format(\DateTimeInterface::ATOM),
			'isBirthdayLocked' => $isBirthdayLocked,
			'ledger' => $ledgerEntries,
			'tierHistory' => $tierHistory,
		];
	}
}
