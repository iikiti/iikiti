<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Forms\Spam\FormSpamPayloadExtractor;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;

/**
 * Manages site-scoped HMAC-SHA256 spam email and phone identifiers extracted
 * from spam submissions or added manually by administrators.
 */
final readonly class FormSpamIdentifierService
{
	public const KIND_EMAIL = 'email';
	public const KIND_PHONE = 'phone';

	public const SOURCE_SUBMISSION = 'submission';
	public const SOURCE_MANUAL = 'manual';

	/**
	 * @param (\Closure(int,string,string):string)|null $hasher
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private FormSubmissionTokenService $tokens,
		private ?\Closure $hasher = null,
	) {
	}

	/**
	 * Extracts emails and phone numbers from a spam submission and records their
	 * site-scoped HMAC hashes linked to the submission ID.
	 *
	 * @param array<string,mixed>       $payload
	 * @param list<array<string,mixed>> $fieldsSchema
	 */
	public function recordFromSubmission(int $siteId, int $submissionId, array $payload, array $fieldsSchema = [], bool $strictFieldsOnly = false): int
	{
		if ($siteId <= 0 || $submissionId <= 0) {
			return 0;
		}

		$emails = FormSpamPayloadExtractor::extractEmails($payload, $fieldsSchema, $strictFieldsOnly);
		$phones = FormSpamPayloadExtractor::extractPhones($payload, $fieldsSchema);
		$recorded = 0;

		foreach ($emails as $email) {
			$id = $this->upsertIdentifier($siteId, self::KIND_EMAIL, $email, FormSpamPayloadExtractor::maskEmail($email), self::SOURCE_SUBMISSION);
			$this->linkSubmission($id, $submissionId);
			++$recorded;
		}

		foreach ($phones as $phone) {
			$id = $this->upsertIdentifier($siteId, self::KIND_PHONE, $phone, FormSpamPayloadExtractor::maskPhone($phone), self::SOURCE_SUBMISSION);
			$this->linkSubmission($id, $submissionId);
			++$recorded;
		}

		return $recorded;
	}

	/**
	 * Unlinks a submission from spam identifiers (e.g., when unmarked as not-spam)
	 * and removes any submission-sourced identifiers with no remaining links.
	 */
	public function removeForSubmission(int $siteId, int $submissionId): int
	{
		if ($siteId <= 0 || $submissionId <= 0) {
			return 0;
		}

		$idTable = $this->tableNames->resolve('form_spam_identifiers');
		$linkTable = $this->tableNames->resolve('form_spam_identifier_submissions');

		$removedIds = $this->connection->fetchFirstColumn(
			sprintf(
				'DELETE FROM %s l USING %s i WHERE l.identifier_id = i.id AND i.site_id = :siteId AND l.submission_id = :submissionId RETURNING l.identifier_id',
				$linkTable,
				$idTable,
			),
			['siteId' => $siteId, 'submissionId' => $submissionId],
		);
		if ([] === $removedIds) {
			return 0;
		}

		$ids = array_values(array_unique(array_map(static fn (mixed $v): int => (int) $v, $removedIds)));

		return (int) $this->connection->executeStatement(
			sprintf(
				'DELETE FROM %s i WHERE i.site_id = :siteId AND i.source = :source AND i.id IN (:ids) AND NOT EXISTS (SELECT 1 FROM %s l WHERE l.identifier_id = i.id)',
				$idTable,
				$linkTable,
			),
			['siteId' => $siteId, 'source' => self::SOURCE_SUBMISSION, 'ids' => $ids],
			['ids' => ArrayParameterType::INTEGER],
		);
	}

	/**
	 * Manually adds an email or phone number to the site's spam identifier list.
	 *
	 * @return array{id:int,kind:string,maskedHint:string,source:string}
	 */
	public function addManual(int $siteId, string $kind, string $rawValue): array
	{
		if ($siteId <= 0) {
			throw new \InvalidArgumentException('Valid siteId is required.');
		}
		if (!in_array($kind, [self::KIND_EMAIL, self::KIND_PHONE], true)) {
			throw new \InvalidArgumentException('Identifier kind must be "email" or "phone".');
		}

		$normalized = self::KIND_EMAIL === $kind ?
			FormSpamPayloadExtractor::normalizeEmail($rawValue) :
			FormSpamPayloadExtractor::normalizePhone($rawValue);

		if (null === $normalized) {
			throw new \InvalidArgumentException(sprintf('Invalid %s value.', $kind));
		}

		$masked = self::KIND_EMAIL === $kind ?
			FormSpamPayloadExtractor::maskEmail($normalized) :
			FormSpamPayloadExtractor::maskPhone($normalized);

		$id = $this->upsertIdentifier($siteId, $kind, $normalized, $masked, self::SOURCE_MANUAL);

		return [
			'id' => $id,
			'kind' => $kind,
			'maskedHint' => $masked,
			'source' => self::SOURCE_MANUAL,
		];
	}

	/**
	 * Checks whether any extracted emails or phone numbers match known spam
	 * identifiers for the site, updating hit_count and last_matched_at on match.
	 *
	 * @param list<string> $emails
	 * @param list<string> $phones
	 *
	 * @return list<array{id:int,kind:string,maskedHint:?string}>
	 */
	public function findMatches(int $siteId, array $emails, array $phones): array
	{
		if ($siteId <= 0 || ([] === $emails && [] === $phones)) {
			return [];
		}

		$matches = [];
		if ([] !== $emails) {
			$hashes = array_map(fn (string $e): string => $this->hash($siteId, self::KIND_EMAIL, $e), $emails);
			$matches = array_merge($matches, $this->queryByHashes($siteId, self::KIND_EMAIL, $hashes));
		}
		if ([] !== $phones) {
			$hashes = array_map(fn (string $p): string => $this->hash($siteId, self::KIND_PHONE, $p), $phones);
			$matches = array_merge($matches, $this->queryByHashes($siteId, self::KIND_PHONE, $hashes));
		}

		if ([] !== $matches) {
			$ids = array_values(array_unique(array_map(static fn (array $m): int => $m['id'], $matches)));
			$idTable = $this->tableNames->resolve('form_spam_identifiers');
			$this->connection->executeStatement(
				sprintf('UPDATE %s SET hit_count = hit_count + 1, last_matched_at = NOW(), updated_at = NOW() WHERE id IN (:ids)', $idTable),
				['ids' => $ids],
				['ids' => ArrayParameterType::INTEGER],
			);
		}

		return $matches;
	}

	/**
	 * Prunes orphaned submission-sourced spam identifiers older than the retention window.
	 */
	public function pruneOrphaned(?int $siteId = null, int $retentionDays = 180, bool $dryRun = false): int
	{
		$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->
			modify(sprintf('-%d days', max(1, $retentionDays)))->
			format('Y-m-d H:i:sP');

		$idTable = $this->tableNames->resolve('form_spam_identifiers');
		$linkTable = $this->tableNames->resolve('form_spam_identifier_submissions');

		$where = 'i.source = :source AND i.updated_at < :cutoff AND NOT EXISTS (SELECT 1 FROM '.$linkTable.' l WHERE l.identifier_id = i.id)';
		$params = ['source' => self::SOURCE_SUBMISSION, 'cutoff' => $cutoff];
		if (null !== $siteId && $siteId > 0) {
			$where .= ' AND i.site_id = :siteId';
			$params['siteId'] = $siteId;
		}

		if ($dryRun) {
			return (int) $this->connection->fetchOne(
				sprintf('SELECT COUNT(*) FROM %s i WHERE %s', $idTable, $where),
				$params,
			);
		}

		return (int) $this->connection->executeStatement(
			sprintf('DELETE FROM %s i WHERE %s', $idTable, $where),
			$params,
		);
	}

	private function hash(int $siteId, string $kind, string $normalizedValue): string
	{
		if (null !== $this->hasher) {
			return ($this->hasher)($siteId, $kind, $normalizedValue);
		}

		return $this->tokens->hashIdentifier($siteId, $kind, $normalizedValue);
	}

	private function upsertIdentifier(int $siteId, string $kind, string $normalizedValue, string $maskedHint, string $source): int
	{
		$hash = $this->hash($siteId, $kind, $normalizedValue);
		$idTable = $this->tableNames->resolve('form_spam_identifiers');

		$initialHitCount = self::SOURCE_MANUAL === $source ? 0 : 1;
		$rowId = $this->connection->fetchOne(
			sprintf(
				'INSERT INTO %s (site_id, kind, value_hash, masked_hint, source, hit_count, created_at, updated_at) '.
				'VALUES (:siteId, :kind, :hash, :hint, :source, :hitCount, NOW(), NOW()) '.
				'ON CONFLICT (site_id, kind, value_hash) DO UPDATE SET '.
				'source = CASE WHEN %s.source = \'manual\' OR EXCLUDED.source = \'manual\' THEN \'manual\' ELSE %s.source END, '.
				'masked_hint = COALESCE(%s.masked_hint, EXCLUDED.masked_hint), '.
				'updated_at = NOW() '.
				'RETURNING id',
				$idTable,
				$idTable,
				$idTable,
				$idTable,
			),
			[
				'siteId' => $siteId,
				'kind' => $kind,
				'hash' => $hash,
				'hint' => mb_substr($maskedHint, 0, 64),
				'source' => $source,
				'hitCount' => $initialHitCount,
			],
		);

		return (int) $rowId;
	}

	private function linkSubmission(int $identifierId, int $submissionId): void
	{
		$linkTable = $this->tableNames->resolve('form_spam_identifier_submissions');
		$this->connection->executeStatement(
			sprintf('INSERT INTO %s (identifier_id, submission_id) VALUES (:identifierId, :submissionId) ON CONFLICT DO NOTHING', $linkTable),
			['identifierId' => $identifierId, 'submissionId' => $submissionId],
		);
	}

	/**
	 * @param list<string> $hashes
	 *
	 * @return list<array{id:int,kind:string,maskedHint:?string}>
	 */
	private function queryByHashes(int $siteId, string $kind, array $hashes): array
	{
		$idTable = $this->tableNames->resolve('form_spam_identifiers');
		$rows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, kind, masked_hint FROM %s WHERE site_id = :siteId AND kind = :kind AND value_hash IN (:hashes)', $idTable),
			['siteId' => $siteId, 'kind' => $kind, 'hashes' => $hashes],
			['hashes' => ArrayParameterType::STRING],
		);

		$out = [];
		foreach ($rows as $row) {
			$out[] = [
				'id' => (int) $row['id'],
				'kind' => (string) $row['kind'],
				'maskedHint' => is_string($row['masked_hint'] ?? null) ? $row['masked_hint'] : null,
			];
		}

		return $out;
	}
}
