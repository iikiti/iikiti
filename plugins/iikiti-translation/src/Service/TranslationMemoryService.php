<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Value\LocaleTag;

/**
 * Site-scoped (with optional global `site_id = 0` fallback) Translation Memory
 * using exact normalized SHA-256 hash lookups and PostgreSQL `pg_trgm` GIN-indexed
 * `%` fuzzy similarity matching.
 */
final readonly class TranslationMemoryService
{
	private const VALID_ORIGINS = ['human', 'imported', 'agency', 'ai_reviewed'];

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableResolver,
		private ?AuditRecorder $auditRecorder = null,
		private ?ProfilerTimer $profiler = null,
	) {
	}

	public static function normalizeText(string $text): string
	{
		$normalized = $text;
		if (class_exists(\Normalizer::class)) {
			$nfc = \Normalizer::normalize($normalized, \Normalizer::FORM_C);
			if (is_string($nfc)) {
				$normalized = $nfc;
			}
		}

		return preg_replace('/\s+/u', ' ', trim($normalized)) ?? trim($normalized);
	}

	public static function hashSource(string $sourceText): string
	{
		return hash('sha256', self::normalizeText($sourceText));
	}

	/**
	 * @return list<string>
	 */
	public static function extractPlaceholders(string $text): array
	{
		if (1 !== preg_match_all('/(\{\{[^{}]+\}\}|\{[A-Za-z0-9_.-]+\}|%(?:\d+\$)?[sdifuxX])/u', $text, $matches)) {
			return [];
		}
		$tokens = $matches[1];
		sort($tokens);

		return $tokens;
	}

	public static function hasPlaceholderParity(string $sourceText, string $targetText): bool
	{
		return self::extractPlaceholders($sourceText) === self::extractPlaceholders($targetText);
	}

	/**
	 * Batch-loads exact hash matches for multiple source strings in a single SQL query.
	 *
	 * @param list<string> $sourceTexts
	 *
	 * @return array<string, array{id: int, siteId: int, sourceText: string, targetText: string, origin: string, qualityScore: int}>
	 */
	public function lookupBatchExact(Site $site, string $sourceLocale, string $targetLocale, array $sourceTexts): array
	{
		$hashes = [];
		foreach ($sourceTexts as $text) {
			$norm = self::normalizeText($text);
			if ('' !== $norm) {
				$hashes[hash('sha256', $norm)] = true;
			}
		}
		if ([] === $hashes) {
			return [];
		}

		$siteId = (int) ($site->getId() ?? 0);
		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$table = $this->tableResolver->resolve('translation_memory_entries');

		$hashList = array_keys($hashes);
		$placeholders = implode(', ', array_fill(0, count($hashList), '?'));
		$sql = sprintf(
			'SELECT id, site_id, source_hash, source_text, target_text, origin, quality_score '.
			'FROM %s WHERE site_id IN (?, 0) AND source_locale = ? AND target_locale = ? AND source_hash IN (%s) '.
			'ORDER BY (site_id = ?) DESC, quality_score DESC, updated_at DESC',
			$table,
			$placeholders,
		);

		$params = array_merge([$siteId, $srcTag, $trgTag], $hashList, [$siteId]);
		$rows = $this->connection->fetchAllAssociative($sql, $params);

		$out = [];
		foreach ($rows as $row) {
			$h = (string) $row['source_hash'];
			if (isset($out[$h])) {
				continue;
			}
			$out[$h] = [
				'id' => (int) $row['id'],
				'siteId' => (int) $row['site_id'],
				'sourceText' => (string) $row['source_text'],
				'targetText' => (string) $row['target_text'],
				'origin' => (string) $row['origin'],
				'qualityScore' => (int) $row['quality_score'],
			];
		}

		return $out;
	}

	/**
	 * Returns exact and GIN-indexed `pg_trgm` fuzzy TM matches, prioritizing site-scoped entries over global (`site_id = 0`).
	 *
	 * @return list<array{
	 *     id: int,
	 *     siteId: int,
	 *     sourceText: string,
	 *     targetText: string,
	 *     similarity: float,
	 *     exact: bool,
	 *     origin: string,
	 *     qualityScore: int,
	 * }>
	 */
	public function lookup(
		Site $site,
		string $sourceLocale,
		string $targetLocale,
		string $sourceText,
		float $minSimilarity = 0.70,
		int $limit = 5,
	): array {
		$fn = fn (): array => $this->doLookup($site, $sourceLocale, $targetLocale, $sourceText, $minSimilarity, $limit);

		return null !== $this->profiler ?
			$this->profiler->measure('iikiti.translation.tm_lookup', $fn, 'translation') :
			$fn();
	}

	/**
	 * @return list<array{
	 *     id: int,
	 *     siteId: int,
	 *     sourceText: string,
	 *     targetText: string,
	 *     similarity: float,
	 *     exact: bool,
	 *     origin: string,
	 *     qualityScore: int,
	 * }>
	 */
	private function doLookup(
		Site $site,
		string $sourceLocale,
		string $targetLocale,
		string $sourceText,
		float $minSimilarity,
		int $limit,
	): array {
		$normalizedSource = self::normalizeText($sourceText);
		if ('' === $normalizedSource) {
			return [];
		}

		$siteId = (int) ($site->getId() ?? 0);
		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$hash = hash('sha256', $normalizedSource);
		$boundedLimit = max(1, min(20, $limit));
		$boundedMin = max(0.3, min(1.0, $minSimilarity));
		$table = $this->tableResolver->resolve('translation_memory_entries');

		$results = [];
		$seenIds = [];

		$exactRows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, source_text, target_text, origin, quality_score '.
				'FROM %s WHERE site_id IN (:siteId, 0) AND source_locale = :src AND target_locale = :trg AND source_hash = :hash '.
				'ORDER BY (site_id = :siteId) DESC, quality_score DESC, updated_at DESC LIMIT :lim',
				$table,
			),
			['siteId' => $siteId, 'src' => $srcTag, 'trg' => $trgTag, 'hash' => $hash, 'lim' => $boundedLimit],
			['siteId' => ParameterType::INTEGER, 'src' => ParameterType::STRING, 'trg' => ParameterType::STRING, 'hash' => ParameterType::STRING, 'lim' => ParameterType::INTEGER],
		);

		foreach ($exactRows as $row) {
			$id = (int) $row['id'];
			$seenIds[$id] = true;
			$results[] = [
				'id' => $id,
				'siteId' => (int) $row['site_id'],
				'sourceText' => (string) $row['source_text'],
				'targetText' => (string) $row['target_text'],
				'similarity' => 1.0,
				'exact' => true,
				'origin' => (string) $row['origin'],
				'qualityScore' => (int) $row['quality_score'],
			];
		}

		if (count($results) >= $boundedLimit || $boundedMin >= 1.0) {
			return $results;
		}

		$remaining = $boundedLimit - count($results);
		$startedTxn = false;
		if (!$this->connection->isTransactionActive()) {
			$this->connection->beginTransaction();
			$startedTxn = true;
		}
		try {
			// Setting local similarity_threshold lets PostgreSQL use the GIN `gin_trgm_ops` index via `%`.
			$this->connection->executeStatement(sprintf('SET LOCAL pg_trgm.similarity_threshold = %F', $boundedMin));
			$fuzzyRows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT id, site_id, source_text, target_text, origin, quality_score, '.
					'similarity(source_text, :text) AS sim '.
					'FROM %s WHERE site_id IN (:siteId, 0) AND source_locale = :src AND target_locale = :trg '.
					'AND source_text %% :text '.
					'ORDER BY (site_id = :siteId) DESC, sim DESC, quality_score DESC LIMIT :lim',
					$table,
				),
				[
					'siteId' => $siteId,
					'src' => $srcTag,
					'trg' => $trgTag,
					'text' => $normalizedSource,
					'lim' => $remaining + count($seenIds),
				],
				[
					'siteId' => ParameterType::INTEGER,
					'src' => ParameterType::STRING,
					'trg' => ParameterType::STRING,
					'text' => ParameterType::STRING,
					'lim' => ParameterType::INTEGER,
				],
			);
			if ($startedTxn) {
				$this->connection->commit();
			}
		} catch (\Throwable $e) {
			if ($startedTxn && $this->connection->isTransactionActive()) {
				$this->connection->rollBack();
			}
			throw $e;
		}

		foreach ($fuzzyRows as $row) {
			$id = (int) $row['id'];
			if (isset($seenIds[$id])) {
				continue;
			}
			$results[] = [
				'id' => $id,
				'siteId' => (int) $row['site_id'],
				'sourceText' => (string) $row['source_text'],
				'targetText' => (string) $row['target_text'],
				'similarity' => round((float) $row['sim'], 4),
				'exact' => false,
				'origin' => (string) $row['origin'],
				'qualityScore' => (int) $row['quality_score'],
			];
			if (count($results) >= $boundedLimit) {
				break;
			}
		}

		return $results;
	}

	/**
	 * Upserts a human-authored, agency-imported, or human-reviewed AI translation into TM.
	 * Unreviewed raw AI drafts MUST NOT be passed to this method.
	 */
	public function upsertEntry(
		int $siteId,
		string $sourceLocale,
		string $targetLocale,
		string $sourceText,
		string $targetText,
		string $origin = 'human',
		string $contextKey = '',
		int $qualityScore = 100,
		?User $actor = null,
		bool $recordAudit = true,
	): int {
		if (!in_array($origin, self::VALID_ORIGINS, true)) {
			throw new \InvalidArgumentException(sprintf('Invalid TM origin "%s".', $origin));
		}

		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = LocaleTag::fromString($targetLocale)->getTag();
		$normSource = self::normalizeText($sourceText);
		$normTarget = trim($targetText);
		if ('' === $normSource || '' === $normTarget) {
			throw new \InvalidArgumentException('Source and target text must not be empty.');
		}

		$hash = hash('sha256', $normSource);
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$quality = max(0, min(100, $qualityScore));
		$actorId = null !== $actor?->getId() ? (int) $actor->getId() : null;
		$table = $this->tableResolver->resolve('translation_memory_entries');

		$id = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, source_locale, target_locale, source_hash, context_key, '.
				'source_text, target_text, origin, quality_score, usage_count, created_by_id, created_at, updated_at) '.
				'VALUES (:siteId, :src, :trg, :hash, :ctx, :sourceText, :targetText, :origin, :quality, 0, :actorId, :now, :now) '.
				'ON CONFLICT (site_id, source_locale, target_locale, source_hash, context_key) DO UPDATE SET '.
				'target_text = EXCLUDED.target_text, origin = EXCLUDED.origin, quality_score = EXCLUDED.quality_score, updated_at = EXCLUDED.updated_at '.
				'RETURNING id',
				$table,
			),
			[
				'siteId' => $siteId,
				'src' => $srcTag,
				'trg' => $trgTag,
				'hash' => $hash,
				'ctx' => mb_substr(trim($contextKey), 0, 128, 'UTF-8'),
				'sourceText' => $normSource,
				'targetText' => $normTarget,
				'origin' => $origin,
				'quality' => $quality,
				'actorId' => $actorId,
				'now' => $now,
			],
		);

		$entryId = (int) $id;
		if ($recordAudit) {
			$this->auditRecorder?->record(
				summary: sprintf('Upserted translation memory entry #%d (%s -> %s, %s).', $entryId, $srcTag, $trgTag, $origin),
				action: 'translation_tm_upsert',
				objectType: 'translation_memory',
				objectId: $entryId,
				siteId: $siteId,
			);
		}

		return $entryId;
	}

	public function updateEntry(int $siteId, int $id, string $targetText, ?int $qualityScore = null): bool
	{
		$cleanTarget = trim($targetText);
		if ('' === $cleanTarget) {
			throw new \InvalidArgumentException('Target text must not be empty.');
		}
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$table = $this->tableResolver->resolve('translation_memory_entries');

		$sql = sprintf(
			'UPDATE %s SET target_text = :targetText, quality_score = COALESCE(:quality, quality_score), updated_at = :now WHERE id = :id AND site_id = :siteId',
			$table,
		);
		$affected = $this->connection->executeStatement($sql, [
			'targetText' => $cleanTarget,
			'quality' => null !== $qualityScore ? max(0, min(100, $qualityScore)) : null,
			'now' => $now,
			'id' => $id,
			'siteId' => $siteId,
		]);

		if ($affected > 0) {
			$this->auditRecorder?->record(
				summary: sprintf('Updated translation memory entry #%d.', $id),
				action: 'translation_tm_upsert',
				objectType: 'translation_memory',
				objectId: $id,
				siteId: $siteId,
			);
		}

		return $affected > 0;
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	public function listEntries(
		int $siteId,
		?string $sourceLocale = null,
		?string $targetLocale = null,
		?string $search = null,
		bool $includeGlobal = true,
		int $limit = 100,
		int $offset = 0,
	): array {
		$where = [$includeGlobal ? 'site_id IN (:siteId, 0)' : 'site_id = :siteId'];
		$params = ['siteId' => $siteId];
		$types = ['siteId' => ParameterType::INTEGER];

		if (null !== $sourceLocale && '' !== trim($sourceLocale)) {
			$where[] = 'source_locale = :src';
			$params['src'] = LocaleTag::fromString(trim($sourceLocale))->getTag();
			$types['src'] = ParameterType::STRING;
		}
		if (null !== $targetLocale && '' !== trim($targetLocale)) {
			$where[] = 'target_locale = :trg';
			$params['trg'] = LocaleTag::fromString(trim($targetLocale))->getTag();
			$types['trg'] = ParameterType::STRING;
		}
		if (null !== $search && '' !== trim($search)) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
			$where[] = "(source_text ILIKE :q ESCAPE '\\' OR target_text ILIKE :q ESCAPE '\\')";
			$params['q'] = '%'.$escaped.'%';
			$types['q'] = ParameterType::STRING;
		}

		$params['lim'] = max(1, min(200, $limit));
		$params['off'] = max(0, $offset);
		$types['lim'] = ParameterType::INTEGER;
		$types['off'] = ParameterType::INTEGER;
		$table = $this->tableResolver->resolve('translation_memory_entries');

		$sql = sprintf(
			'SELECT id, site_id, source_locale, target_locale, context_key, source_text, target_text, origin, quality_score, usage_count, updated_at '.
			'FROM %s WHERE %s ORDER BY (site_id = :siteId) DESC, updated_at DESC LIMIT :lim OFFSET :off',
			$table,
			implode(' AND ', $where),
		);

		$rows = $this->connection->fetchAllAssociative($sql, $params, $types);

		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'siteId' => (int) $r['site_id'],
			'sourceLocale' => (string) $r['source_locale'],
			'targetLocale' => (string) $r['target_locale'],
			'contextKey' => (string) $r['context_key'],
			'sourceText' => (string) $r['source_text'],
			'targetText' => (string) $r['target_text'],
			'origin' => (string) $r['origin'],
			'qualityScore' => (int) $r['quality_score'],
			'usageCount' => (int) $r['usage_count'],
			'updatedAt' => (string) $r['updated_at'],
		], $rows);
	}

	public function deleteEntry(int $siteId, int $id): bool
	{
		$table = $this->tableResolver->resolve('translation_memory_entries');

		return $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $table),
			['id' => $id, 'siteId' => $siteId],
			['id' => ParameterType::INTEGER, 'siteId' => ParameterType::INTEGER],
		) > 0;
	}
}
