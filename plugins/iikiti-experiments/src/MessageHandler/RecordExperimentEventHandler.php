<?php

declare(strict_types=1);

namespace iikiti\Extension\Experiments\MessageHandler;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\ObjectLookupViewBuilder;
use iikiti\Extension\Experiments\Message\RecordExperimentEventMessage;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Atomically deduplicates and upserts exposure or conversion counters into `experiment_daily_rollups`.
 */
#[AsMessageHandler]
final readonly class RecordExperimentEventHandler
{
	public function __construct(
		private Connection $connection,
	) {
	}

	public function __invoke(RecordExperimentEventMessage $message): void
	{
		$schema = new ObjectLookupViewBuilder()->resolveSchemaName($this->connection);
		$q = static fn (string $t): string => '' !== $schema ? $schema.'.'.$t : $t;

		$expiresAt = new \DateTimeImmutable(sprintf('+%d seconds', max(60, $message->dedupTtlSeconds)), new \DateTimeZone('UTC'));
		$insertedDedup = (int) $this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (dedup_key, site_id, expires_at) VALUES (:dedupKey, :siteId, :expiresAt) ON CONFLICT (dedup_key) DO NOTHING',
				$q('experiment_event_dedup'),
			),
			[
				'dedupKey' => $message->dedupKey,
				'siteId' => $message->siteId,
				'expiresAt' => $expiresAt->format(\DateTimeInterface::ATOM),
			],
		);

		$isUnique = $insertedDedup > 0 ? 1 : 0;
		$isConversion = null !== $message->goalId;
		$exposures = $isConversion ? 0 : 1;
		$uniqueExposures = $isConversion ? 0 : $isUnique;
		$conversions = $isConversion ? 1 : 0;
		$uniqueConversions = $isConversion ? $isUnique : 0;
		$revenueMinor = $isConversion && $isUnique > 0 ? max(0, $message->revenueMinor) : 0;
		$currencyCode = null !== $message->currencyCode && '' !== $message->currencyCode ? strtoupper(substr($message->currencyCode, 0, 3)) : null;

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, experiment_id, variant_id, goal_id, bucket_date, consent_state, exposures, unique_exposures, conversions, unique_conversions, revenue_minor, currency_code)
				VALUES (:siteId, :experimentId, :variantId, :goalId, :bucketDate, :consentState, :exposures, :uniqueExposures, :conversions, :uniqueConversions, :revenueMinor, :currencyCode)
				ON CONFLICT (experiment_id, variant_id, COALESCE(goal_id, 0), bucket_date, consent_state, COALESCE(currency_code, \'\'))
				DO UPDATE SET
					exposures = %1$s.exposures + EXCLUDED.exposures,
					unique_exposures = %1$s.unique_exposures + EXCLUDED.unique_exposures,
					conversions = %1$s.conversions + EXCLUDED.conversions,
					unique_conversions = %1$s.unique_conversions + EXCLUDED.unique_conversions,
					revenue_minor = %1$s.revenue_minor + EXCLUDED.revenue_minor',
				$q('experiment_daily_rollups'),
			),
			[
				'siteId' => $message->siteId,
				'experimentId' => $message->experimentId,
				'variantId' => $message->variantId,
				'goalId' => $message->goalId,
				'bucketDate' => $message->bucketDate,
				'consentState' => $message->consentState,
				'exposures' => $exposures,
				'uniqueExposures' => $uniqueExposures,
				'conversions' => $conversions,
				'uniqueConversions' => $uniqueConversions,
				'revenueMinor' => $revenueMinor,
				'currencyCode' => $currencyCode,
			],
		);
	}
}
