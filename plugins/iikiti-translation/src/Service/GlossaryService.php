<?php

declare(strict_types=1);

namespace iikiti\Extension\Translation\Service;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Value\LocaleTag;

/**
 * Per-site (with optional global `site_id = 0` fallback) glossary and
 * Do-Not-Translate (DNT) terminology store using Unicode word-boundary matching.
 */
final readonly class GlossaryService
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableResolver,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/**
	 * @return list<array{
	 *     id: int,
	 *     siteId: int,
	 *     sourceLocale: string,
	 *     targetLocale: string,
	 *     sourceTerm: string,
	 *     targetTerm: ?string,
	 *     doNotTranslate: bool,
	 *     caseSensitive: bool,
	 *     notes: string,
	 * }>
	 */
	public function listTerms(int $siteId, ?string $sourceLocale = null, ?string $targetLocale = null, bool $includeGlobal = true): array
	{
		$where = [$includeGlobal ? 'site_id IN (:siteId, 0)' : 'site_id = :siteId'];
		$params = ['siteId' => $siteId];
		$types = ['siteId' => ParameterType::INTEGER];

		if (null !== $sourceLocale && '' !== trim($sourceLocale)) {
			$where[] = 'source_locale = :src';
			$params['src'] = LocaleTag::fromString(trim($sourceLocale))->getTag();
			$types['src'] = ParameterType::STRING;
		}
		if (null !== $targetLocale && '' !== trim($targetLocale)) {
			$trg = LocaleTag::fromString(trim($targetLocale))->getTag();
			$where[] = "(target_locale = :trg OR target_locale = '')";
			$params['trg'] = $trg;
			$types['trg'] = ParameterType::STRING;
		}

		$table = $this->tableResolver->resolve('translation_glossary_terms');
		$rows = $this->connection->fetchAllAssociative(
			sprintf(
				'SELECT id, site_id, source_locale, target_locale, source_term, target_term, do_not_translate, case_sensitive, notes '.
				'FROM %s WHERE %s ORDER BY (site_id = :siteId) DESC, source_term ASC',
				$table,
				implode(' AND ', $where),
			),
			$params,
			$types,
		);

		return array_map(static fn (array $r): array => [
			'id' => (int) $r['id'],
			'siteId' => (int) $r['site_id'],
			'sourceLocale' => (string) $r['source_locale'],
			'targetLocale' => (string) $r['target_locale'],
			'sourceTerm' => (string) $r['source_term'],
			'targetTerm' => is_string($r['target_term'] ?? null) ? $r['target_term'] : null,
			'doNotTranslate' => (bool) $r['do_not_translate'],
			'caseSensitive' => (bool) $r['case_sensitive'],
			'notes' => (string) $r['notes'],
		], $rows);
	}

	/**
	 * Matches preloaded glossary terms against `$text` using Unicode word boundaries
	 * so short terms (e.g. "AI", "Pro") do not false-positive inside words ("email", "product").
	 *
	 * @param list<array{sourceTerm: string, targetTerm: ?string, doNotTranslate: bool, caseSensitive: bool}> $terms
	 *
	 * @return list<array{sourceTerm: string, targetTerm: ?string, doNotTranslate: bool, caseSensitive: bool}>
	 */
	public static function matchTermsInMemory(array $terms, string $text): array
	{
		if ('' === trim($text) || [] === $terms) {
			return [];
		}

		$matches = [];
		$seen = [];
		foreach ($terms as $term) {
			$needle = $term['sourceTerm'];
			if ('' === $needle) {
				continue;
			}
			$key = mb_strtolower($needle, 'UTF-8');
			if (isset($seen[$key])) {
				continue;
			}
			if (!self::containsWholeTerm($text, $needle, $term['caseSensitive'])) {
				continue;
			}
			$seen[$key] = true;
			$matches[] = [
				'sourceTerm' => $term['sourceTerm'],
				'targetTerm' => $term['targetTerm'],
				'doNotTranslate' => $term['doNotTranslate'],
				'caseSensitive' => $term['caseSensitive'],
			];
		}

		return $matches;
	}

	/**
	 * Finds glossary terms appearing in `$sourceText` for the given locale pair.
	 *
	 * @return list<array{sourceTerm: string, targetTerm: ?string, doNotTranslate: bool, caseSensitive: bool}>
	 */
	public function findMatchingTerms(Site $site, string $sourceLocale, string $targetLocale, string $sourceText): array
	{
		if ('' === trim($sourceText)) {
			return [];
		}
		$terms = $this->listTerms((int) ($site->getId() ?? 0), $sourceLocale, $targetLocale, includeGlobal: true);

		return self::matchTermsInMemory($terms, $sourceText);
	}

	/**
	 * Checks a translated string for missing Do-Not-Translate (DNT) terms using Unicode word boundaries.
	 *
	 * @param list<array{sourceTerm: string, targetTerm: ?string, doNotTranslate: bool, caseSensitive: bool}> $matchedTerms
	 *
	 * @return list<string>
	 */
	public function findDntViolations(array $matchedTerms, string $targetText): array
	{
		$violations = [];
		foreach ($matchedTerms as $term) {
			if (!$term['doNotTranslate']) {
				continue;
			}
			if (!self::containsWholeTerm($targetText, $term['sourceTerm'], $term['caseSensitive'])) {
				$violations[] = $term['sourceTerm'];
			}
		}

		return $violations;
	}

	public static function containsWholeTerm(string $haystack, string $needle, bool $caseSensitive = false): bool
	{
		$quoted = preg_quote($needle, '/');
		$flags = $caseSensitive ? 'u' : 'iu';
		$pattern = sprintf('/(?<![\p{L}\p{N}_])%s(?![\p{L}\p{N}_])/%s', $quoted, $flags);

		return 1 === preg_match($pattern, $haystack);
	}

	public function upsertTerm(
		int $siteId,
		string $sourceLocale,
		string $targetLocale,
		string $sourceTerm,
		?string $targetTerm,
		bool $doNotTranslate,
		bool $caseSensitive = false,
		string $notes = '',
	): int {
		$srcTag = LocaleTag::fromString($sourceLocale)->getTag();
		$trgTag = '' === trim($targetLocale) ? '' : LocaleTag::fromString(trim($targetLocale))->getTag();
		$cleanSource = trim($sourceTerm);
		if ('' === $cleanSource) {
			throw new \InvalidArgumentException('Source term must not be empty.');
		}
		$normalized = mb_strtolower($cleanSource, 'UTF-8');
		$cleanTarget = null !== $targetTerm && '' !== trim($targetTerm) ? trim($targetTerm) : null;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$table = $this->tableResolver->resolve('translation_glossary_terms');

		$id = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, source_locale, target_locale, source_term, normalized_term, '.
				'target_term, do_not_translate, case_sensitive, notes, updated_at) '.
				'VALUES (:siteId, :src, :trg, :sourceTerm, :norm, :targetTerm, :dnt, :cs, :notes, :now) '.
				'ON CONFLICT (site_id, source_locale, target_locale, normalized_term) DO UPDATE SET '.
				'source_term = EXCLUDED.source_term, target_term = EXCLUDED.target_term, '.
				'do_not_translate = EXCLUDED.do_not_translate, case_sensitive = EXCLUDED.case_sensitive, '.
				'notes = EXCLUDED.notes, updated_at = EXCLUDED.updated_at RETURNING id',
				$table,
			),
			[
				'siteId' => $siteId,
				'src' => $srcTag,
				'trg' => $trgTag,
				'sourceTerm' => mb_substr($cleanSource, 0, 160, 'UTF-8'),
				'norm' => mb_substr($normalized, 0, 160, 'UTF-8'),
				'targetTerm' => null !== $cleanTarget ? mb_substr($cleanTarget, 0, 160, 'UTF-8') : null,
				'dnt' => $doNotTranslate,
				'cs' => $caseSensitive,
				'notes' => mb_substr(trim($notes), 0, 300, 'UTF-8'),
				'now' => $now,
			],
		);

		$termId = (int) $id;
		$this->auditRecorder?->record(
			summary: sprintf('Updated translation glossary term "%s" (%s -> %s).', $cleanSource, $srcTag, '' !== $trgTag ? $trgTag : '*'),
			action: 'translation_glossary_update',
			objectType: 'translation_glossary',
			objectId: $termId,
			siteId: $siteId,
		);

		return $termId;
	}

	public function updateTerm(
		int $siteId,
		int $id,
		?string $targetTerm,
		bool $doNotTranslate,
		bool $caseSensitive = false,
		string $notes = '',
	): bool {
		$cleanTarget = null !== $targetTerm && '' !== trim($targetTerm) ? trim($targetTerm) : null;
		$now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		$table = $this->tableResolver->resolve('translation_glossary_terms');

		$affected = $this->connection->executeStatement(
			sprintf(
				'UPDATE %s SET target_term = :targetTerm, do_not_translate = :dnt, case_sensitive = :cs, notes = :notes, updated_at = :now '.
				'WHERE id = :id AND site_id = :siteId',
				$table,
			),
			[
				'targetTerm' => null !== $cleanTarget ? mb_substr($cleanTarget, 0, 160, 'UTF-8') : null,
				'dnt' => $doNotTranslate,
				'cs' => $caseSensitive,
				'notes' => mb_substr(trim($notes), 0, 300, 'UTF-8'),
				'now' => $now,
				'id' => $id,
				'siteId' => $siteId,
			],
		);

		return $affected > 0;
	}

	public function deleteTerm(int $siteId, int $id): bool
	{
		$table = $this->tableResolver->resolve('translation_glossary_terms');

		return $this->connection->executeStatement(
			sprintf('DELETE FROM %s WHERE id = :id AND site_id = :siteId', $table),
			['id' => $id, 'siteId' => $siteId],
			['id' => ParameterType::INTEGER, 'siteId' => ParameterType::INTEGER],
		) > 0;
	}
}
