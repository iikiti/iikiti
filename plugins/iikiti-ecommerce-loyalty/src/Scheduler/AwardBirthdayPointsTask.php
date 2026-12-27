<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLoyalty\Scheduler;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\Extension\EcommerceLoyalty\EcommerceLoyaltyBundle;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyAccount;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyLedgerEntry;
use iikiti\Extension\EcommerceLoyalty\Entity\LoyaltyProgram;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyLedgerService;
use iikiti\Extension\EcommerceLoyalty\Service\LoyaltyTierEvaluatorService;
use Symfony\Component\Scheduler\Attribute\AsCronTask;

/**
 * Daily birthday bonus award task. Awards Feb 29 birthdays on Feb 28 in non-leap years,
 * enforces minimum account age, and prevents duplicate awards per calendar year.
 */
#[AsCronTask('0 7 * * *', jitter: 120)]
final readonly class AwardBirthdayPointsTask
{
	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private LoyaltyLedgerService $ledgerService,
		private LoyaltyTierEvaluatorService $tierEvaluator,
		private DatabaseTableNameResolver $tableNames,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	public function __invoke(): void
	{
		$this->runForDate(new \DateTimeImmutable('today UTC'));
	}

	public function runForDate(\DateTimeImmutable $date): int
	{
		$month = (int) $date->format('n');
		$day = (int) $date->format('j');
		$year = (int) $date->format('Y');
		$isLeapYear = '1' === $date->format('L');

		/** @var list<LoyaltyProgram> $programs */
		$programs = $this->entityManager->getRepository(LoyaltyProgram::class)->findBy(['enabled' => true]);
		$awarded = 0;

		foreach ($programs as $program) {
			$points = $program->getBirthdayPoints();
			if ($points <= 0) {
				continue;
			}

			$siteId = $program->getSiteId();
			if (null !== $this->activationChecker) {
				$site = $this->entityManager->find(Site::class, $siteId);
				if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(EcommerceLoyaltyBundle::PLUGIN_SLUG, $site)) {
					continue;
				}
			}
			$minCreatedAt = $date->modify(sprintf('-%d days', $program->getBirthdayMinAccountAgeDays()));
			$includeLeapDay = (2 === $month && 28 === $day && !$isLeapYear);

			$accountsTable = $this->tableNames->resolve('ecommerce_loyalty_accounts');
			$sql = $includeLeapDay ?
				sprintf(
					'SELECT id, user_id FROM %s
					WHERE site_id = :siteId
						AND ((birth_month = 2 AND birth_day IN (28, 29)))
						AND (birthday_last_awarded_year IS NULL OR birthday_last_awarded_year <> :year)
						AND created_at <= :minCreatedAt
					ORDER BY id ASC LIMIT 200',
					$accountsTable,
				) :
				sprintf(
					'SELECT id, user_id FROM %s
					WHERE site_id = :siteId
						AND birth_month = :month
						AND birth_day = :day
						AND (birthday_last_awarded_year IS NULL OR birthday_last_awarded_year <> :year)
						AND created_at <= :minCreatedAt
					ORDER BY id ASC LIMIT 200',
					$accountsTable,
				);

			$params = [
				'siteId' => $siteId,
				'year' => $year,
				'minCreatedAt' => $minCreatedAt->format(\DateTimeInterface::ATOM),
			];
			if (!$includeLeapDay) {
				$params['month'] = $month;
				$params['day'] = $day;
			}

			/** @var list<array{id: int|string, user_id: int|string}> $rows */
			$rows = $this->connection->fetchAllAssociative($sql, $params);
			foreach ($rows as $row) {
				$userId = (int) $row['user_id'];
				$expiresAt = null !== $program->getDefaultExpiryDays() ?
					$date->modify(sprintf('+%d days', $program->getDefaultExpiryDays())) :
					null;

				$this->ledgerService->credit(
					siteId: $siteId,
					userId: $userId,
					points: $points,
					reason: LoyaltyLedgerEntry::REASON_BIRTHDAY_BONUS,
					idempotencyKey: sprintf('birthday:%d:%d:%d', $siteId, $userId, $year),
					qualifyingPoints: $points,
					referenceType: 'user',
					referenceId: $userId,
					expiresAt: $expiresAt,
					actorType: 'system',
					auditAction: 'ecom_loyalty_points_earned',
				);

				/** @var LoyaltyAccount|null $account */
				$account = $this->entityManager->find(LoyaltyAccount::class, (int) $row['id']);
				if (null !== $account) {
					$account->markBirthdayAwarded($year);
					$this->entityManager->flush();
				}

				$this->tierEvaluator->evaluateAndSync($siteId, $userId, actorType: 'system');
				++$awarded;
			}
		}

		return $awarded;
	}
}
