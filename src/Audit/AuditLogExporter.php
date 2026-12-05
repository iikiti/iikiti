<?php

declare(strict_types=1);

namespace iikiti\CMS\Audit;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Streams audit log entries in CSV or NDJSON format using keyset pagination
 * (`parent_id IS NULL AND id > :lastId`) with O(1) memory, secret/URI redaction,
 * CSV formula-injection neutralization, and streaming SHA-256 integrity manifests.
 */
class AuditLogExporter
{
	public const string FORMAT_NDJSON = 'ndjson';
	public const string FORMAT_CSV = 'csv';

	public const int DEFAULT_BATCH_SIZE = 500;
	public const int DEFAULT_MAX_SYNC_ROWS = 100_000;
	public const int DEFAULT_MAX_BYTES = 268_435_456; // 256 MiB

	private const string SECRET_KEY_REGEX = '/(secret|token|password|passwd|passphrase|api_?key|private_?key|credential|cookie|authorization|bearer|totp|otp|recovery|backup_code|signature|saml|jwt|^code$|^state$|^_hash$|^sig$|^key$)/i';

	public function __construct(
		private readonly Connection $connection,
		private readonly DatabaseTableNameResolver $tableNames,
		#[Autowire('%kernel.project_dir%/var/tmp/audit-exports')]
		private readonly string $exportTmpDir,
	) {
	}

	/**
	 * Streams matching audit rows directly to a PHP stream resource while computing SHA-256.
	 *
	 * @param resource $stream
	 *
	 * @return array{rowCount: int, subEventCount: int, byteLength: int, sha256: string}
	 */
	public function exportToStream(
		AuditLogFilter $filter,
		string $format,
		$stream,
		?int $maxRows = null,
		?int $maxBytes = null,
	): array {
		$format = $this->normalizeFormat($format);
		$hashCtx = hash_init('sha256');
		$byteLength = 0;
		$rowCount = 0;
		$subEventCount = 0;

		$write = static function (string $chunk) use ($stream, $hashCtx, &$byteLength, $maxBytes): void {
			$len = \strlen($chunk);
			if (null !== $maxBytes && ($byteLength + $len) > $maxBytes) {
				throw new \OverflowException('Audit log export exceeded the maximum allowed byte size.');
			}
			fwrite($stream, $chunk);
			hash_update($hashCtx, $chunk);
			$byteLength += $len;
		};

		if (self::FORMAT_CSV === $format) {
			$write($this->encodeCsvRow([
				'id',
				'parent_id',
				'site_id',
				'created_at',
				'actor_type',
				'user_id',
				'username',
				'action',
				'object_type',
				'object_id',
				'summary',
				'ip_address',
				'request_uri',
				'before_state',
				'after_state',
				'context',
			]));
		}

		$table = $this->tableNames->resolve('audit_log_entries');
		[$whereSql, $params] = $this->buildWhereClause($filter, $table);
		$lastId = 0;

		while (true) {
			$batchSql = sprintf(
				'SELECT l.id, l.parent_id, l.site_id, l.created_at, l.actor_type, l.user_id, l.username_snapshot, l.action, l.object_type, l.object_id, l.summary, l.ip_address, l.request_uri, l.before_state, l.after_state, l.context
				FROM %s l
				WHERE l.parent_id IS NULL AND l.id > :lastId%s
				ORDER BY l.id ASC
				LIMIT %d',
				$table,
				$whereSql,
				self::DEFAULT_BATCH_SIZE,
			);

			/** @var list<array<string, mixed>> $rows */
			$rows = $this->connection->fetchAllAssociative($batchSql, array_merge($params, ['lastId' => $lastId]));
			if ([] === $rows) {
				break;
			}

			$parentIds = array_map(static fn (array $r): int => (int) $r['id'], $rows);
			$subEventsByParent = [];
			if ($filter->includeSubEvents) {
				$lastSubId = 0;
				while (true) {
					/** @var list<array<string, mixed>> $subs */
					$subs = $this->connection->fetchAllAssociative(
						sprintf(
							'SELECT id, parent_id, site_id, created_at, actor_type, user_id, username_snapshot, action, object_type, object_id, summary, ip_address, request_uri, before_state, after_state, context
							FROM %s
							WHERE parent_id IN (:parentIds) AND id > :lastSubId
							ORDER BY id ASC
							LIMIT 5000',
							$table,
						),
						['parentIds' => $parentIds, 'lastSubId' => $lastSubId],
						['parentIds' => ArrayParameterType::INTEGER],
					);
					if ([] === $subs) {
						break;
					}
					foreach ($subs as $sub) {
						$lastSubId = (int) $sub['id'];
						$pid = (int) $sub['parent_id'];
						$subEventsByParent[$pid][] = $this->normalizeRow($sub);
						++$subEventCount;
						if (null !== $maxRows && ($rowCount + $subEventCount) > $maxRows) {
							throw new \OverflowException(sprintf('Audit log export exceeded the synchronous limit of %d total rows (including sub-events). Use the CLI command `iikiti:audit:export` for larger ranges.', $maxRows));
						}
					}
					if (\count($subs) < 5000) {
						break;
					}
				}
			}

			foreach ($rows as $rawRow) {
				++$rowCount;
				if (null !== $maxRows && ($rowCount + $subEventCount) > $maxRows) {
					throw new \OverflowException(sprintf('Audit log export exceeded the synchronous limit of %d rows. Use the CLI command `iikiti:audit:export` for larger ranges.', $maxRows));
				}

				$rowId = (int) $rawRow['id'];
				$lastId = $rowId;
				$normalized = $this->normalizeRow($rawRow);
				$subs = $subEventsByParent[$rowId] ?? [];

				if (self::FORMAT_NDJSON === $format) {
					if ($filter->includeSubEvents) {
						$normalized['subEvents'] = $subs;
					}
					$write(json_encode($normalized, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n");
				} else {
					$write($this->encodeCsvRow($this->rowToCsvColumns($normalized)));
					if ($filter->includeSubEvents) {
						foreach ($subs as $sub) {
							$write($this->encodeCsvRow($this->rowToCsvColumns($sub)));
						}
					}
				}
			}
		}

		return [
			'rowCount' => $rowCount,
			'subEventCount' => $subEventCount,
			'byteLength' => $byteLength,
			'sha256' => hash_final($hashCtx),
		];
	}

	/**
	 * Exports to a `0600` temp file (and optionally packages a `.tar.gz` bundle with `manifest.json`).
	 *
	 * @param array<string, mixed> $exportedBy
	 *
	 * @return array{filePath: string, downloadName: string, contentType: string, manifest: array<string, mixed>}
	 */
	public function exportToTempFile(
		AuditLogFilter $filter,
		string $format,
		bool $bundleManifest,
		array $exportedBy,
		int $maxRows = self::DEFAULT_MAX_SYNC_ROWS,
		int $maxBytes = self::DEFAULT_MAX_BYTES,
	): array {
		$format = $this->normalizeFormat($format);
		$this->ensureTmpDir();
		$this->sweepStaleTempFiles();

		$timestamp = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Ymd-His');
		$nonce = bin2hex(random_bytes(8));
		$ext = self::FORMAT_CSV === $format ? 'csv' : 'ndjson';
		$dataFileName = sprintf('audit-log-%s.%s', $timestamp, $ext);
		$tmpDataPath = $this->exportTmpDir.'/'.$nonce.'-'.$dataFileName;

		$fh = fopen($tmpDataPath, 'wb');
		if (false === $fh) {
			throw new \RuntimeException('Unable to create temporary audit export file.');
		}
		@chmod($tmpDataPath, 0600);

		try {
			$stats = $this->exportToStream($filter, $format, $fh, $maxRows, $maxBytes);
		} catch (\Throwable $e) {
			fclose($fh);
			@unlink($tmpDataPath);
			throw $e;
		}
		fclose($fh);

		$manifest = $this->buildManifest($filter, $format, $dataFileName, $stats, $exportedBy);

		if (!$bundleManifest) {
			return [
				'filePath' => $tmpDataPath,
				'downloadName' => $dataFileName,
				'contentType' => self::FORMAT_CSV === $format ? 'text/csv; charset=utf-8' : 'application/x-ndjson; charset=utf-8',
				'manifest' => $manifest,
			];
		}

		$bundleName = sprintf('audit-log-%s.tar.gz', $timestamp);
		$tarGzPath = $this->exportTmpDir.'/'.$nonce.'-'.$bundleName;
		try {
			$this->createTarGzBundle($tarGzPath, $dataFileName, $tmpDataPath, json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
			@chmod($tarGzPath, 0600);
		} finally {
			@unlink($tmpDataPath);
		}

		return [
			'filePath' => $tarGzPath,
			'downloadName' => $bundleName,
			'contentType' => 'application/gzip',
			'manifest' => $manifest,
		];
	}

	/**
	 * @param array{rowCount: int, subEventCount: int, byteLength: int, sha256: string} $stats
	 * @param array<string, mixed>                                                      $exportedBy
	 *
	 * @return array<string, mixed>
	 */
	public function buildManifest(
		AuditLogFilter $filter,
		string $format,
		string $fileName,
		array $stats,
		array $exportedBy,
	): array {
		return [
			'schemaVersion' => '1.0',
			'exportedAt' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format(\DateTimeInterface::ATOM),
			'exportedBy' => $exportedBy,
			'siteId' => $filter->siteId,
			'format' => $format,
			'filters' => $filter->toArray(),
			'fileName' => $fileName,
			'rowCount' => $stats['rowCount'],
			'subEventCount' => $stats['subEventCount'],
			'byteLength' => $stats['byteLength'],
			'sha256' => $stats['sha256'],
		];
	}

	public function sweepStaleTempFiles(int $maxAgeSeconds = 900): int
	{
		if (!is_dir($this->exportTmpDir)) {
			return 0;
		}
		$cutoff = time() - $maxAgeSeconds;
		$removed = 0;
		$files = glob($this->exportTmpDir.'/*');
		foreach (\is_array($files) ? $files : [] as $file) {
			$mtime = filemtime($file);
			if (is_file($file) && (false !== $mtime ? $mtime : 0) < $cutoff) {
				if (@unlink($file)) {
					++$removed;
				}
			}
		}

		return $removed;
	}

	public static function neutralizeCsvCell(?string $value): string
	{
		if (null === $value || '' === $value) {
			return '';
		}
		if (1 === preg_match('/^[\s\t\r\n]*[=+\-@|]/', $value) || str_starts_with($value, "\t") || str_starts_with($value, "\r")) {
			return "'".$value;
		}

		return $value;
	}

	public static function sanitizeRequestUri(?string $uri): ?string
	{
		if (null === $uri || '' === $uri) {
			return $uri;
		}
		$parts = parse_url($uri);
		if (!\is_array($parts) || !isset($parts['query'])) {
			return $uri;
		}

		parse_str($parts['query'], $query);
		$changed = false;
		foreach ($query as $k => $v) {
			if (1 === preg_match(self::SECRET_KEY_REGEX, (string) $k)) {
				$query[$k] = '[REDACTED]';
				$changed = true;
			}
		}
		if (!$changed) {
			return $uri;
		}

		$base = ($parts['path'] ?? '').'?'.http_build_query($query);

		return isset($parts['fragment']) ? $base.'#'.$parts['fragment'] : $base;
	}

	/**
	 * @param array<mixed> $data
	 *
	 * @return array<mixed>
	 */
	public static function redactSensitiveData(array $data): array
	{
		$redacted = [];
		foreach ($data as $key => $value) {
			if (\is_string($key) && 1 === preg_match(self::SECRET_KEY_REGEX, $key)) {
				$redacted[$key] = '[REDACTED]';
			} elseif (\is_array($value)) {
				$redacted[$key] = self::redactSensitiveData($value);
			} else {
				$redacted[$key] = $value;
			}
		}

		return $redacted;
	}

	private function normalizeFormat(string $format): string
	{
		$normalized = strtolower(trim($format));
		if (!\in_array($normalized, [self::FORMAT_NDJSON, self::FORMAT_CSV], true)) {
			throw new \InvalidArgumentException(sprintf('Unsupported audit export format "%s". Use "csv" or "ndjson".', $format));
		}

		return $normalized;
	}

	/**
	 * @return array{0: string, 1: array<string, mixed>}
	 */
	private function buildWhereClause(AuditLogFilter $filter, string $table): array
	{
		$clauses = [];
		$params = [];

		if (null !== $filter->siteId) {
			$clauses[] = 'l.site_id = :siteId';
			$params['siteId'] = $filter->siteId;
		}
		if (null !== $filter->from) {
			$clauses[] = 'l.created_at >= :fromDate';
			$params['fromDate'] = $filter->from->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		}
		if (null !== $filter->to) {
			$clauses[] = 'l.created_at <= :toDate';
			$params['toDate'] = $filter->to->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM);
		}
		if (null !== $filter->actorType) {
			$clauses[] = 'l.actor_type = :actorType';
			$params['actorType'] = $filter->actorType;
		}
		if (null !== $filter->action || null !== $filter->objectType || null !== $filter->objectId) {
			$parentParts = [];
			$subParts = ['sub.parent_id = l.id'];
			if (null !== $filter->action) {
				$parentParts[] = 'l.action = :action';
				$subParts[] = 'sub.action = :action';
				$params['action'] = $filter->action;
			}
			if (null !== $filter->objectType) {
				$parentParts[] = 'l.object_type = :objectType';
				$subParts[] = 'sub.object_type = :objectType';
				$params['objectType'] = $filter->objectType;
			}
			if (null !== $filter->objectId) {
				$parentParts[] = 'l.object_id = :objectId';
				$subParts[] = 'sub.object_id = :objectId';
				$params['objectId'] = $filter->objectId;
			}

			$parentExpr = '('.implode(' AND ', $parentParts).')';
			if ($filter->includeSubEvents) {
				$clauses[] = sprintf('(%s OR EXISTS (SELECT 1 FROM %s sub WHERE %s))', $parentExpr, $table, implode(' AND ', $subParts));
			} else {
				$clauses[] = $parentExpr;
			}
		}
		if (null !== $filter->actorId) {
			$clauses[] = 'l.user_id = :actorId';
			$params['actorId'] = $filter->actorId;
		}
		if (null !== $filter->ipAddress) {
			$clauses[] = 'l.ip_address = :ipAddress';
			$params['ipAddress'] = $filter->ipAddress;
		}
		if (null !== $filter->search) {
			$escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], strtolower($filter->search));
			$clauses[] = '(LOWER(COALESCE(l.summary, \'\')) LIKE :search OR LOWER(COALESCE(l.username_snapshot, \'\')) LIKE :search)';
			$params['search'] = '%'.$escaped.'%';
		}

		return [[] !== $clauses ? ' AND '.implode(' AND ', $clauses) : '', $params];
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return array<string, mixed>
	 */
	private function normalizeRow(array $row): array
	{
		$before = $this->decodeJsonField($row['before_state'] ?? null);
		$after = $this->decodeJsonField($row['after_state'] ?? null);
		$context = $this->decodeJsonField($row['context'] ?? null) ?? [];

		return [
			'id' => (int) $row['id'],
			'parentId' => null !== ($row['parent_id'] ?? null) ? (int) $row['parent_id'] : null,
			'siteId' => null !== ($row['site_id'] ?? null) ? (int) $row['site_id'] : null,
			'createdAt' => (string) $row['created_at'],
			'actorType' => (string) $row['actor_type'],
			'userId' => null !== ($row['user_id'] ?? null) ? (int) $row['user_id'] : null,
			'username' => $row['username_snapshot'] ?? null,
			'action' => (string) $row['action'],
			'objectType' => (string) $row['object_type'],
			'objectId' => null !== ($row['object_id'] ?? null) ? (int) $row['object_id'] : null,
			'summary' => $row['summary'] ?? null,
			'ipAddress' => $row['ip_address'] ?? null,
			'requestUri' => self::sanitizeRequestUri(\is_string($row['request_uri'] ?? null) ? $row['request_uri'] : null),
			'beforeState' => null !== $before ? self::redactSensitiveData($before) : null,
			'afterState' => null !== $after ? self::redactSensitiveData($after) : null,
			'context' => self::redactSensitiveData($context),
		];
	}

	/**
	 * @return array<mixed>|null
	 */
	private function decodeJsonField(mixed $raw): ?array
	{
		if (\is_array($raw)) {
			return $raw;
		}
		if (!\is_string($raw) || '' === $raw) {
			return null;
		}
		$decoded = json_decode($raw, true);

		return \is_array($decoded) ? $decoded : null;
	}

	/**
	 * @param array<string, mixed> $row
	 *
	 * @return list<string>
	 */
	private function rowToCsvColumns(array $row): array
	{
		return [
			(string) $row['id'],
			null !== $row['parentId'] ? (string) $row['parentId'] : '',
			null !== $row['siteId'] ? (string) $row['siteId'] : '',
			(string) $row['createdAt'],
			self::neutralizeCsvCell((string) $row['actorType']),
			null !== $row['userId'] ? (string) $row['userId'] : '',
			self::neutralizeCsvCell(\is_string($row['username']) ? $row['username'] : ''),
			self::neutralizeCsvCell((string) $row['action']),
			self::neutralizeCsvCell((string) $row['objectType']),
			null !== $row['objectId'] ? (string) $row['objectId'] : '',
			self::neutralizeCsvCell(\is_string($row['summary']) ? $row['summary'] : ''),
			self::neutralizeCsvCell(\is_string($row['ipAddress']) ? $row['ipAddress'] : ''),
			self::neutralizeCsvCell(\is_string($row['requestUri']) ? $row['requestUri'] : ''),
			self::neutralizeCsvCell(null !== $row['beforeState'] ? (string) json_encode($row['beforeState'], JSON_UNESCAPED_SLASHES) : ''),
			self::neutralizeCsvCell(null !== $row['afterState'] ? (string) json_encode($row['afterState'], JSON_UNESCAPED_SLASHES) : ''),
			self::neutralizeCsvCell((string) json_encode($row['context'], JSON_UNESCAPED_SLASHES)),
		];
	}

	/**
	 * @param list<string> $fields
	 */
	private function encodeCsvRow(array $fields): string
	{
		$buf = fopen('php://temp', 'rb+');
		if (false === $buf) {
			throw new \RuntimeException('Failed to open memory buffer for CSV encoding.');
		}
		fputcsv($buf, $fields, ',', '"', '');
		rewind($buf);
		$line = stream_get_contents($buf);
		fclose($buf);

		return false !== $line ? $line : '';
	}

	/**
	 * Pure-PHP streaming POSIX ustar `.tar.gz` writer (zero external extension dependencies beyond `zlib`).
	 */
	private function createTarGzBundle(string $tarGzPath, string $dataName, string $dataPath, string $manifestJson): void
	{
		$gz = gzopen($tarGzPath, 'wb6');
		if (false === $gz) {
			throw new \RuntimeException('Unable to open gzip archive for writing.');
		}

		try {
			$dataSize = filesize($dataPath);
			if (false === $dataSize) {
				throw new \RuntimeException('Unable to determine export file size.');
			}

			gzwrite($gz, $this->buildTarHeader($dataName, $dataSize));
			$in = fopen($dataPath, 'rb');
			if (false === $in) {
				throw new \RuntimeException('Unable to read export temp file.');
			}
			try {
				while (!feof($in)) {
					$chunk = fread($in, 65536);
					if (false !== $chunk && '' !== $chunk) {
						gzwrite($gz, $chunk);
					}
				}
			} finally {
				fclose($in);
			}
			$pad = (512 - ($dataSize % 512)) % 512;
			if ($pad > 0) {
				gzwrite($gz, str_repeat("\0", $pad));
			}

			$manifestSize = \strlen($manifestJson);
			gzwrite($gz, $this->buildTarHeader('manifest.json', $manifestSize));
			gzwrite($gz, $manifestJson);
			$mPad = (512 - ($manifestSize % 512)) % 512;
			if ($mPad > 0) {
				gzwrite($gz, str_repeat("\0", $mPad));
			}

			// End-of-archive marker (two 512-byte zero blocks)
			gzwrite($gz, str_repeat("\0", 1024));
		} finally {
			gzclose($gz);
		}
	}

	private function buildTarHeader(string $name, int $size): string
	{
		$header = pack(
			'a100a8a8a8a12a12a8a1a100a6a2a32a32a8a8a155a12',
			substr($name, 0, 100),
			'0000644',
			'0000000',
			'0000000',
			sprintf('%011o', $size),
			sprintf('%011o', time()),
			'        ',
			'0',
			'',
			'ustar',
			'00',
			'',
			'',
			'0000000',
			'0000000',
			'',
			'',
		);

		$checksum = 0;
		for ($i = 0; $i < 512; ++$i) {
			$checksum += \ord($header[$i]);
		}

		return substr($header, 0, 148).sprintf('%06o', $checksum)."\0 ".substr($header, 156);
	}

	private function ensureTmpDir(): void
	{
		if (!is_dir($this->exportTmpDir)) {
			mkdir($this->exportTmpDir, 0700, true);
		}
	}
}
