<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Value\LocaleTag;
use iikiti\Extension\Translation\Dto\TranslatableUnit;

/**
 * Materializes and queries per-object, per-locale translation coverage and drift state.
 */
final readonly class TranslationDriftService
{
	public const STATUS_MISSING = 'missing';
	public const STATUS_DRAFT = 'draft';
	public const STATUS_IN_REVIEW = 'in_review';
	public const STATUS_CURRENT = 'current';
	public const STATUS_DRIFTED = 'drifted';

	public function __construct(
		private Connection $connection,
		private TranslatableTargetRegistry $targetRegistry,
		private DatabaseTableNameResolver $tableResolver,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?AuditRecorder $auditRecorder = null,
		private ?ProfilerTimer $profiler = null,
	) {
	}

	/**
	 * @param list<TranslatableUnit> $units
	 */
	public static function computeSourceHash(array $units): string
	{
		$map = [];
		foreach ($units as $unit) {
			$map[$unit->unitId] = TranslationMemoryService::normalizeText($unit->sourceText);
		}
		ksort($map);

		return hash('sha256', json_encode($map, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
	}

	/**
	 * @return array{status: string, previousStatus: ?string, coveragePct: int, sourceHash: string, totalUnits: int, translatedUnits: int}
	 */
	public function refreshObjectLocale(
		Site $site,
		string $objectType,
		\iikiti\CMS\Entity\DbObject $object,
		string $sourceLocale,
		string $targetLocale,
		?bool $aiGenerated = null,
		?bool $markSyncedToCurrentSource = null,
		?bool $isPublished = null,
		?bool $inReview = null,
		?int $lastJobId = null,
	): array {
		$provider = $this->targetRegistry->get($objectType);
		if (null === $provider) {
			throw new \InvalidArgumentException(sprintf('Unknown translatable object type "%s".', $objectType));
		}

		$siteId = (int) ($site->getId() ?? 0);
		$objectId = (int) ($object->getId() ?? 0);
		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$statesTable = $this->tableResolver->resolve('translation_locale_states');

		$units = $provider->extractUnits($object, $srcTag, $trgTag, preferDraft: false);
		$sourceHash = self::computeSourceHash($units);
		$totalUnits = count($units);
		$translatedUnits = 0;
		foreach ($units as $unit) {
			if (null !== $unit->targetText && '' !== trim($unit->targetText)) {
				++$translatedUnits;
			}
		}

		$coveragePct = $totalUnits > 0 ? (int) round(($translatedUnits / $totalUnits) * 100) : 100;

		$existing = $this->connection->fetchAssociative(
			sprintf(
				'SELECT status, translated_source_hash, ai_generated, last_job_id, translated_published_at '.
				'FROM %s WHERE site_id = :siteId AND object_type = :type AND object_id = :objId AND locale = :locale',
				$statesTable,
			),
			['siteId' => $siteId, 'type' => $objectType, 'objId' => $objectId, 'locale' => $trgTag],
		);

		$previousStatus = is_array($existing) ? (string) $existing['status'] : null;
		$prevSyncedHash = is_array($existing) && is_string($existing['translated_source_hash'] ?? null) ?
			$existing['translated_source_hash'] :
			null;
		$effectiveAi = $aiGenerated ?? (is_array($existing) ? (bool) $existing['ai_generated'] : false);
		$effectiveJobId = $lastJobId ?? (is_array($existing) && null !== $existing['last_job_id'] ? (int) $existing['last_job_id'] : null);
		$prevPublishedAt = is_array($existing) && is_string($existing['translated_published_at'] ?? null) ?
			$existing['translated_published_at'] :
			null;

		$translatedSourceHash = true === $markSyncedToCurrentSource ? $sourceHash : $prevSyncedHash;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$translatedPublishedAt = true === $isPublished ? $now : $prevPublishedAt;

		if (0 === $totalUnits) {
			$status = self::STATUS_CURRENT;
		} elseif (0 === $translatedUnits) {
			$status = self::STATUS_MISSING;
		} elseif (true === $inReview) {
			$status = self::STATUS_IN_REVIEW;
		} elseif (null !== $translatedSourceHash && $translatedSourceHash !== $sourceHash) {
			$status = self::STATUS_DRIFTED;
		} elseif ($translatedUnits < $totalUnits) {
			$status = self::STATUS_DRAFT;
		} elseif (true === $isPublished || (null === $isPublished && null !== $translatedPublishedAt)) {
			$status = self::STATUS_CURRENT;
		} else {
			$status = self::STATUS_DRAFT;
		}

		$this->connection->executeStatement(
			sprintf(
				'INSERT INTO %s (site_id, object_type, object_id, locale, source_locale, '.
				'source_content_hash, translated_source_hash, translated_updated_at, '.
				'translated_published_at, status, coverage_pct, total_units, '.
				'translated_units, ai_generated, last_job_id, updated_at) '.
				'VALUES (:siteId, :type, :objId, :locale, :srcLocale, :srcHash, :trgSrcHash, :trgUpdatedAt, '.
				':trgPubAt, :status, :covPct, :total, :translated, :ai, :jobId, :now) '.
				'ON CONFLICT (site_id, object_type, object_id, locale) DO UPDATE SET '.
				'source_locale = EXCLUDED.source_locale, source_content_hash = EXCLUDED.source_content_hash, '.
				'translated_source_hash = EXCLUDED.translated_source_hash, '.
				'translated_updated_at = COALESCE(EXCLUDED.translated_updated_at, %s.translated_updated_at), '.
				'translated_published_at = COALESCE(EXCLUDED.translated_published_at, %s.translated_published_at), '.
				'status = EXCLUDED.status, coverage_pct = EXCLUDED.coverage_pct, total_units = EXCLUDED.total_units, '.
				'translated_units = EXCLUDED.translated_units, ai_generated = EXCLUDED.ai_generated, '.
				'last_job_id = EXCLUDED.last_job_id, updated_at = EXCLUDED.updated_at',
				$statesTable,
				$statesTable,
				$statesTable,
			),
			[
				'siteId' => $siteId,
				'type' => $objectType,
				'objId' => $objectId,
				'locale' => $trgTag,
				'srcLocale' => $srcTag,
				'srcHash' => $sourceHash,
				'trgSrcHash' => $translatedSourceHash,
				'trgUpdatedAt' => true === $markSyncedToCurrentSource ? $now : null,
				'trgPubAt' => $translatedPublishedAt,
				'status' => $status,
				'covPct' => $coveragePct,
				'total' => $totalUnits,
				'translated' => $translatedUnits,
				'ai' => $effectiveAi,
				'jobId' => $effectiveJobId,
				'now' => $now,
			],
		);

		if (self::STATUS_CURRENT === $previousStatus && self::STATUS_DRIFTED === $status) {
			$this->pipelineDispatcher?->dispatch(
				$siteId,
				'translation.drift_detected',
				[
					'site_id' => $siteId,
					'object_type' => $objectType,
					'object_id' => $objectId,
					'source_locale' => $srcTag,
					'target_locale' => $trgTag,
					'source_hash' => $sourceHash,
				],
			);
		}

		return [
			'status' => $status,
			'previousStatus' => $previousStatus,
			'coveragePct' => $coveragePct,
			'sourceHash' => $sourceHash,
			'totalUnits' => $totalUnits,
			'translatedUnits' => $translatedUnits,
		];
	}

	public function refreshObject(Site $site, string $objectType, \iikiti\CMS\Entity\DbObject $object): int
	{
		$sourceLocale = $this->resolveSourceLocale($site, $object);
		$targetLocales = $this->resolveTargetLocales($site, $sourceLocale);
		$count = 0;

		foreach ($targetLocales as $targetLocale) {
			$this->refreshObjectLocale($site, $objectType, $object, $sourceLocale, $targetLocale);
			++$count;
		}

		return $count;
	}

	/**
	 * @return array{scannedObjects: int, updatedStates: int}
	 */
	public function scanSite(Site $site, int $batchSize = 100): array
	{
		$fn = function () use ($site, $batchSize): array {
			$siteId = (int) ($site->getId() ?? 0);
			$scanned = 0;
			$updated = 0;

			foreach ($this->targetRegistry->all() as $provider) {
				$offset = 0;
				$type = $provider->getObjectType();
				while (true) {
					$ids = $provider->listSiteObjectIds($siteId, $batchSize, $offset);
					if ([] === $ids) {
						break;
					}
					foreach ($ids as $id) {
						$object = $provider->loadObject($siteId, $id);
						if (null === $object) {
							continue;
						}
						++$scanned;
						$updated += $this->refreshObject($site, $type, $object);
					}
					$offset += count($ids);
					if (count($ids) < $batchSize) {
						break;
					}
				}
			}

			$this->auditRecorder?->record(
				summary: sprintf('Scanned translation drift for site #%d (%d objects, %d locale states).', $siteId, $scanned, $updated),
				action: 'translation_drift_scan',
				objectType: 'translation_drift',
				siteId: $siteId,
				actorType: 'system',
				details: ['scannedObjects' => $scanned, 'updatedStates' => $updated],
			);

			return ['scannedObjects' => $scanned, 'updatedStates' => $updated];
		};

		return null !== $this->profiler ?
			$this->profiler->measure('iikiti.translation.drift_scan', $fn, 'translation') :
			$fn();
	}

	/**
	 * @return array{
	 *     locales: list<array{locale: string, total: int, current: int, drifted: int, draft: int, inReview: int, missing: int, avgCoveragePct: int}>,
	 *     items: list<array<string, mixed>>,
	 *     total: int,
	 * }
	 */
	public function getCoverageSummary(
		Site $site,
		?string $locale = null,
		?string $status = null,
		?string $objectType = null,
		int $limit = 50,
		int $offset = 0,
	): array {
		$siteId = (int) ($site->getId() ?? 0);
		$statesTable = $this->tableResolver->resolve('translation_locale_states');

		$aggRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT locale, COUNT(*) AS total, '.
				"SUM(CASE WHEN status = 'current' THEN 1 ELSE 0 END) AS current_cnt, ".
				"SUM(CASE WHEN status = 'drifted' THEN 1 ELSE 0 END) AS drifted_cnt, ".
				"SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft_cnt, ".
				"SUM(CASE WHEN status = 'in_review' THEN 1 ELSE 0 END) AS review_cnt, ".
				"SUM(CASE WHEN status = 'missing' THEN 1 ELSE 0 END) AS missing_cnt, ".
				'COALESCE(AVG(coverage_pct), 0) AS avg_cov '.
				'FROM %s WHERE site_id = :siteId GROUP BY locale ORDER BY locale ASC',
				$statesTable,
			),
			['siteId' => $siteId],
			['siteId' => ParameterType::INTEGER],
		);

		$locales = array_map(static fn (array $r): array => [
			'locale' => (string) $r['locale'],
			'total' => (int) $r['total'],
			'current' => (int) $r['current_cnt'],
			'drifted' => (int) $r['drifted_cnt'],
			'draft' => (int) $r['draft_cnt'],
			'inReview' => (int) $r['review_cnt'],
			'missing' => (int) $r['missing_cnt'],
			'avgCoveragePct' => (int) round((float) $r['avg_cov']),
		], $aggRows);

		$where = ['site_id = :siteId'];
		$params = ['siteId' => $siteId];
		$types = ['siteId' => ParameterType::INTEGER];

		if (null !== $locale && '' !== trim($locale)) {
			$where[] = 'locale = :locale';
			$params['locale'] = LocaleTag::fromString(trim($locale))->getTag();
			$types['locale'] = ParameterType::STRING;
		}
		if (null !== $status && '' !== trim($status)) {
			$where[] = 'status = :status';
			$params['status'] = trim($status);
			$types['status'] = ParameterType::STRING;
		}
		if (null !== $objectType && '' !== trim($objectType)) {
			$where[] = 'object_type = :objectType';
			$params['objectType'] = trim($objectType);
			$types['objectType'] = ParameterType::STRING;
		}

		$whereSql = implode(' AND ', $where);
		$total = (int) $this->connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE %s', $statesTable, $whereSql), $params, $types);

		$params['lim'] = max(1, min(200, $limit));
		$params['off'] = max(0, $offset);
		$types['lim'] = ParameterType::INTEGER;
		$types['off'] = ParameterType::INTEGER;

		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT object_type, object_id, locale, source_locale, status, coverage_pct, total_units, translated_units, ai_generated, last_job_id, updated_at '.
				"FROM %s WHERE %s ORDER BY CASE status WHEN 'drifted' THEN 0 WHEN 'in_review' THEN 1 WHEN 'draft' THEN 2 WHEN 'missing' THEN 3 ELSE 4 END, updated_at DESC ".
				'LIMIT :lim OFFSET :off',
				$statesTable,
				$whereSql,
			),
			$params,
			$types,
		);

		$items = array_map(static fn (array $r): array => [
			'objectType' => (string) $r['object_type'],
			'objectId' => (int) $r['object_id'],
			'locale' => (string) $r['locale'],
			'sourceLocale' => (string) $r['source_locale'],
			'status' => (string) $r['status'],
			'coveragePct' => (int) $r['coverage_pct'],
			'totalUnits' => (int) $r['total_units'],
			'translatedUnits' => (int) $r['translated_units'],
			'aiGenerated' => (bool) $r['ai_generated'],
			'lastJobId' => null !== $r['last_job_id'] ? (int) $r['last_job_id'] : null,
			'updatedAt' => (string) $r['updated_at'],
		], $rows);

		return ['locales' => $locales, 'items' => $items, 'total' => $total];
	}

	public function resolveSourceLocale(Site $site, \iikiti\CMS\Entity\DbObject $object): string
	{
		return $object->getDefaultLocale()?->getTag() ??
			$site->getDefaultLocale()?->getTag() ??
			'en';
	}

	/**
	 * @return list<string>
	 */
	public function resolveTargetLocales(Site $site, string $sourceLocale): array
	{
		$out = [];
		$configured = $site->getSupportedContentLocales() ?? [];
		foreach ($configured as $tag) {
			$value = $tag->getTag();
			if ($value !== $sourceLocale) {
				$out[$value] = $value;
			}
		}

		return array_values($out);
	}
}
