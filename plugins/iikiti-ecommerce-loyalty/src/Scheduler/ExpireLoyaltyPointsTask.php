<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Scheduler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Pipeline\LoyaltyPipelineProvider;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Daily FIFO expiration sweep (up to 200 accounts/run) and deduplicated expiring-soon alerts.
 */
#[AsCronTask('0 2 * * *', jitter: 120)]
final readonly class ExpireLoyaltyPointsTask
{
	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private AuditRecorder $auditRecorder,
		private DatabaseTableNameResolver $tableNames,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function __invoke(): void
	{
		$now = new \DateTimeImmutable();
		$this->expireDueLots($now);
		$this->emitExpiringSoonWarnings($now);
	}

	public function expireDueLots(\DateTimeImmutable $now): int
	{
		/** @var list<array{site_id: int|string, user_id: int|string}> $rows */
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT DISTINCT a.site_id, a.user_id
				FROM %s l
				INNER JOIN %s a ON a.id = l.account_id
				WHERE l.remaining_points > 0
					AND l.expires_at IS NOT NULL
					AND l.expires_at <= :now
				ORDER BY a.site_id ASC, a.user_id ASC
				LIMIT 200',
				$this->tableNames->resolve('ecommerce_loyalty_ledger'),
				$this->tableNames->resolve('ecommerce_loyalty_accounts'),
			),
			['now' => $now->format(\DateTimeInterface::ATOM)],
		);

		$expiredAccounts = 0;
		$siteActiveCache = [];
		foreach ($rows as $row) {
			$siteId = (int) $row['site_id'];
			$userId = (int) $row['user_id'];

			if (null !== $this->activationChecker) {
				if (!array_key_exists($siteId, $siteActiveCache)) {
					$site = $this->entityManager->find(Site::class, $siteId);
					$siteActiveCache[$siteId] = $site instanceof Site && $this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site);
				}
				if (!$siteActiveCache[$siteId]) {
					continue;
				}
			}

			/** @var LoyaltyLedgerEntry|null $entry */
			$entry = $this->entityManager->wrapInTransaction(
				fn (): ?LoyaltyLedgerEntry => $this->ledgerService->expireLotsForAccountInTransaction($siteId, $userId, $now),
			);
			if (null === $entry) {
				continue;
			}

			++$expiredAccounts;
			$this->auditRecorder->record(
				summary: sprintf('Expired %d loyalty points for user #%d', abs($entry->getDeltaPoints()), $userId),
				action: 'ecom_loyalty_points_expired',
				objectType: 'ecommerce_loyalty_accounts',
				objectId: $entry->getAccountId(),
				siteId: $siteId,
				actorType: 'system',
			);

			$this->pipelineDispatcher?->dispatch(
				$siteId,
				LoyaltyPipelineProvider::TRIGGER_POINTS_EXPIRED,
				[
					'site_id' => $siteId,
					'user_id' => $userId,
					'points_expired' => abs($entry->getDeltaPoints()),
					'balance_after' => $entry->getBalanceAfterPoints(),
				],
			);
		}

		return $expiredAccounts;
	}

	public function emitExpiringSoonWarnings(\DateTimeImmutable $now): int
	{
		$warnedAccounts = 0;
		/** @var list<LoyaltyProgram> $programs */
		$programs = $this->entityManager->getRepository(LoyaltyProgram::class)->findBy(['enabled' => true]);
		foreach ($programs as $program) {
			$warningDays = $program->getExpiryWarningDays();
			if ($warningDays <= 0) {
				continue;
			}

			if (null !== $this->activationChecker) {
				$site = $this->entityManager->find(Site::class, $program->getSiteId());
				if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
					continue;
				}
			}

			$cutoff = $now->modify(sprintf('+%d days', $warningDays));
			/** @var list<LoyaltyLedgerEntry> $lots */
			$lots = $this->entityManager->createQueryBuilder()->
				select('l')->
				from(LoyaltyLedgerEntry::class, 'l')->
				where('l.siteId = :siteId AND l.remainingPoints > 0 AND l.expiresAt IS NOT NULL AND l.expiresAt > :now AND l.expiresAt <= :cutoff AND l.expiryWarnedAt IS NULL')->
				setParameter('siteId', $program->getSiteId())->
				setParameter('now', $now)->
				setParameter('cutoff', $cutoff)->
				setMaxResults(200)->
				getQuery()->
				getResult();

			if ([] === $lots) {
				continue;
			}

			$byAccount = [];
			foreach ($lots as $lot) {
				$lot->markExpiryWarned($now);
				$byAccount[$lot->getAccountId()][] = $lot;
			}
			$this->entityManager->flush();

			// Batch-load accounts in a single query (no N+1).
			/** @var list<LoyaltyAccount> $accounts */
			$accounts = $this->entityManager->getRepository(LoyaltyAccount::class)->findBy([
				'id' => array_keys($byAccount),
			]);
			$accountMap = [];
			foreach ($accounts as $acc) {
				$accountMap[(int) $acc->getId()] = $acc;
			}

			foreach ($byAccount as $accountId => $accountLots) {
				$account = $accountMap[$accountId] ?? null;
				if (null === $account) {
					continue;
				}
				$totalExpiring = 0;
				$earliest = null;
				foreach ($accountLots as $l) {
					$totalExpiring += $l->getRemainingPoints();
					if (null === $earliest || (null !== $l->getExpiresAt() && $l->getExpiresAt() < $earliest)) {
						$earliest = $l->getExpiresAt();
					}
				}

				$this->pipelineDispatcher?->dispatch(
					$program->getSiteId(),
					LoyaltyPipelineProvider::TRIGGER_POINTS_EXPIRING_SOON,
					[
						'site_id' => $program->getSiteId(),
						'user_id' => $account->getUserId(),
						'points_expiring' => $totalExpiring,
						'earliest_expires_at' => $earliest?->format(\DateTimeInterface::ATOM) ?? '',
					],
				);
				++$warnedAccounts;
			}
		}

		return $warnedAccounts;
	}
}
