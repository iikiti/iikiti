<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Service;

use iikiti\CMS\Privacy\DataSubjectAttachment;
use iikiti\CMS\Privacy\DataSubjectExportResult;
use iikiti\CMS\Storage\AssetStorageInterface;

/**
 * Builds private, integrity-verified ZIP archives for DSAR Access / Portability
 * exports with defense-in-depth secret redaction, strict entry path allowlists,
 * atomic file writes (0700 dir / 0600 file), and bounded attachment streaming.
 */
final readonly class DsarExportPackageBuilder
{
	private const string SECRET_KEY_REGEX = '/(secret|access_?token|refresh_?token|auth_?token|api_?token|csrf_?token|session_?token|password|passwd|passphrase|api_?key|private_?key|credential|cookie|authorization|bearer|totp|otp|recovery|backup_code|signature|saml|jwt|^code$|_hash$|^sig$|^key$)/i';
	private const string ENTRY_PATH_REGEX = '/^[a-z0-9][a-z0-9._-]{0,63}\/[a-z0-9._-]{1,120}$/D';
	private const int MAX_ENTRIES = 1_000;
	private const int MAX_SINGLE_ATTACHMENT_BYTES = 26_214_400; // 25 MiB

	public function __construct(
		private string $exportDir,
		private ?AssetStorageInterface $assetStorage = null,
	) {
	}

	/**
	 * @param list<DataSubjectExportResult> $results
	 *
	 * @return array{relativePath: string, sha256: string, sizeBytes: int}
	 */
	public function build(
		string $requestUuid,
		string $requestType,
		int $siteId,
		array $results,
		bool $includeAttachments,
		int $maxZipBytes,
	): array {
		if (1 !== preg_match('/^[a-f0-9-]{36}$/i', $requestUuid)) {
			throw new \InvalidArgumentException('Invalid request UUID for export package.');
		}

		if (!is_dir($this->exportDir)) {
			mkdir($this->exportDir, 0o700, true);
		}
		@chmod($this->exportDir, 0o700);

		$relativeFilename = $requestUuid.'.zip';
		$finalPath = $this->exportDir.'/'.$relativeFilename;
		$tmpPath = $finalPath.'.tmp.'.bin2hex(random_bytes(6));

		@touch($tmpPath);
		@chmod($tmpPath, 0o600);
		$zip = new \ZipArchive();
		if (true !== $zip->open($tmpPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE)) {
			throw new \RuntimeException('Failed to create DSAR export ZIP archive.');
		}

		$manifestEntries = [];
		$totalBytes = 0;
		$entryCount = 0;
		$summaryRows = [];

		try {
			foreach ($results as $result) {
				$sanitizedRecords = $this->redactRecursive($result->records);
				$sanitizedNotes = $this->redactRecursive($result->notes);
				$json = json_encode([
					'contributorKey' => $result->contributorKey,
					'pluginSlug' => $result->pluginSlug,
					'recordCount' => $result->recordCount,
					'notes' => $sanitizedNotes,
					'records' => $sanitizedRecords,
				], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

				$entryPath = 'data/'.$this->sanitizeSegment($result->contributorKey).'.json';
				$this->assertValidEntryPath($entryPath);
				$bytes = \strlen($json);
				if (($totalBytes + $bytes) > $maxZipBytes || ++$entryCount > self::MAX_ENTRIES) {
					throw new \OverflowException('DSAR export exceeded configured size or entry limits.');
				}
				$zip->addFromString($entryPath, $json);
				$totalBytes += $bytes;
				$manifestEntries[] = [
					'path' => $entryPath,
					'sha256' => hash('sha256', $json),
					'bytes' => $bytes,
				];
				$summaryRows[] = [
					'contributor' => $result->contributorKey,
					'plugin' => $result->pluginSlug,
					'records' => $result->recordCount,
					'attachments' => \count($result->attachments),
				];

				if ($includeAttachments && null !== $this->assetStorage) {
					foreach ($result->attachments as $index => $attachment) {
						$added = $this->addAttachment($zip, $result->contributorKey, $index, $attachment, $totalBytes, $entryCount, $maxZipBytes);
						if (null !== $added) {
							$manifestEntries[] = $added;
							$totalBytes += $added['bytes'];
							++$entryCount;
						}
					}
				}
			}

			$summaryHtml = $this->renderSummaryHtml($requestUuid, $requestType, $siteId, $summaryRows);
			$zip->addFromString('summary.html', $summaryHtml);
			$manifestEntries[] = [
				'path' => 'summary.html',
				'sha256' => hash('sha256', $summaryHtml),
				'bytes' => \strlen($summaryHtml),
			];

			$manifestJson = json_encode([
				'schemaVersion' => 1,
				'requestUuid' => $requestUuid,
				'requestType' => $requestType,
				'siteId' => $siteId,
				'generatedAt' => new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
				'entries' => $manifestEntries,
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			$zip->addFromString('manifest.json', $manifestJson);

			$zip->close();
			@chmod($tmpPath, 0o600);
			if (!rename($tmpPath, $finalPath)) {
				throw new \RuntimeException('Failed to move DSAR export ZIP into place.');
			}
			@chmod($finalPath, 0o600);

			$sha256 = hash_file('sha256', $finalPath);
			$size = filesize($finalPath);
			if (false === $sha256 || false === $size) {
				throw new \RuntimeException('Failed to compute DSAR export ZIP integrity checksum.');
			}

			return [
				'relativePath' => $relativeFilename,
				'sha256' => $sha256,
				'sizeBytes' => $size,
			];
		} catch (\Throwable $e) {
			@$zip->close();
			if (is_file($tmpPath)) {
				@unlink($tmpPath);
			}
			throw $e;
		}
	}

	public function resolveAbsolutePath(string $relativePath): string
	{
		if (1 !== preg_match('/^[a-f0-9-]{36}\.zip$/i', $relativePath)) {
			throw new \InvalidArgumentException('Invalid export artifact path.');
		}

		return $this->exportDir.'/'.$relativePath;
	}

	public function deleteArtifact(?string $relativePath): bool
	{
		if (null === $relativePath || '' === $relativePath) {
			return false;
		}
		$abs = $this->resolveAbsolutePath($relativePath);
		if (is_file($abs)) {
			return @unlink($abs);
		}

		return false;
	}

	/**
	 * @return array{path: string, sha256: string, bytes: int}|null
	 */
	private function addAttachment(
		\ZipArchive $zip,
		string $contributorKey,
		int $index,
		DataSubjectAttachment $attachment,
		int $currentBytes,
		int $currentEntries,
		int $maxZipBytes,
	): ?array {
		if (null === $this->assetStorage || '' === $attachment->storageKey) {
			return null;
		}
		if ($currentEntries + 1 > self::MAX_ENTRIES) {
			return null;
		}
		if ($attachment->sizeBytes > self::MAX_SINGLE_ATTACHMENT_BYTES) {
			return null;
		}

		try {
			$stream = $this->assetStorage->readStream($attachment->storageKey);
		} catch (\Throwable) {
			return null;
		}

		try {
			$content = stream_get_contents($stream, self::MAX_SINGLE_ATTACHMENT_BYTES + 1);
		} finally {
			fclose($stream);
		}

		if (false === $content) {
			return null;
		}
		$bytes = \strlen($content);
		if ($bytes > self::MAX_SINGLE_ATTACHMENT_BYTES || ($currentBytes + $bytes) > $maxZipBytes) {
			return null;
		}

		$safeBase = $this->sanitizeSegment(basename($attachment->filename));
		$combined = substr($this->sanitizeSegment($contributorKey).'_'.$index.'_'.$safeBase, 0, 120);
		$entryPath = 'attachments/'.$combined;
		$this->assertValidEntryPath($entryPath);
		$zip->addFromString($entryPath, $content);

		return [
			'path' => $entryPath,
			'sha256' => hash('sha256', $content),
			'bytes' => $bytes,
		];
	}

	private function sanitizeSegment(string $value): string
	{
		$clean = strtolower((string) preg_replace('/[^a-zA-Z0-9._-]+/', '_', $value));
		$clean = ltrim($clean, '._-');
		$clean = str_replace('..', '_', $clean);

		return '' !== $clean ? substr($clean, 0, 80) : 'item';
	}

	private function assertValidEntryPath(string $entryPath): void
	{
		if (str_contains($entryPath, '..') || str_contains($entryPath, "\0") || 1 !== preg_match(self::ENTRY_PATH_REGEX, $entryPath)) {
			throw new \InvalidArgumentException(sprintf('Unsafe ZIP entry path "%s".', $entryPath));
		}
	}

	private function redactRecursive(mixed $value): mixed
	{
		if (\is_string($value)) {
			$trimmed = trim($value);
			if ('' !== $trimmed && ('{' === $trimmed[0] || '[' === $trimmed[0])) {
				try {
					$decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
					if (\is_array($decoded)) {
						return $this->redactRecursive($decoded);
					}
				} catch (\JsonException) {
				}
			}

			return $value;
		}
		if (!\is_array($value)) {
			return $value;
		}

		$out = [];
		foreach ($value as $k => $v) {
			if (\is_string($k) && 1 === preg_match(self::SECRET_KEY_REGEX, $k)) {
				$out[$k] = '[REDACTED]';
				continue;
			}
			$out[$k] = $this->redactRecursive($v);
		}

		return $out;
	}

	/**
	 * @param list<array{contributor: string, plugin: string, records: int, attachments: int}> $rows
	 */
	private function renderSummaryHtml(string $requestUuid, string $requestType, int $siteId, array $rows): string
	{
		$esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$trs = '';
		foreach ($rows as $row) {
			$trs .= sprintf(
				'<tr><td>%s</td><td>%s</td><td>%d</td><td>%d</td></tr>',
				$esc($row['contributor']),
				$esc($row['plugin']),
				$row['records'],
				$row['attachments'],
			);
		}

		return sprintf(
			'<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>DSAR Export %s</title></head><body><h1>Data Subject Export</h1><p>Request: %s | Type: %s | Site ID: %d</p><table border="1" cellpadding="6"><thead><tr><th>Contributor</th><th>Plugin</th><th>Records</th><th>Attachments</th></tr></thead><tbody>%s</tbody></table></body></html>',
			$esc($requestUuid),
			$esc($requestUuid),
			$esc($requestType),
			$siteId,
			$trs,
		);
	}
}
