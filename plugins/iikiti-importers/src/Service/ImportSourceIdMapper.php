<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

/**
 * Maps arbitrary importer source identifiers (UUIDs, file paths, slugs, CSV keys,
 * numeric WordPress/Drupal IDs) into deterministic, kind-disjoint positive 63-bit
 * decimal strings compatible with SiteTransferImporter (`ctype_digit` check and
 * `site_transfer_object_map` lookup without `source_object_type` filtering).
 */
final readonly class ImportSourceIdMapper
{
	public function sourceInstanceId(string $driver, string $sourceFingerprint): string
	{
		$cleanDriver = strtolower(trim($driver));
		$cleanFp = substr(strtolower(trim($sourceFingerprint)), 0, 32);

		return sprintf('importer:%s:%s', $cleanDriver, $cleanFp);
	}

	/**
	 * Produces a deterministic positive decimal ID in [1, 9_223_372_036_854_775_807]
	 * namespaced by `$kind` so e.g. post #42, term #42, and media #42 never collide.
	 */
	public function numericId(string $kind, string $rawSourceId): string
	{
		$digest = hash('sha256', $kind."\0".$rawSourceId, true);
		$unpacked = unpack('Jvalue', substr($digest, 0, 8));
		if (false === $unpacked || !isset($unpacked['value'])) {
			throw new \RuntimeException('Failed to unpack deterministic importer ID.');
		}
		// Mask sign bit to keep a positive signed 64-bit integer; avoid 0.
		$positive = ((int) $unpacked['value']) & 0x7FFFFFFFFFFFFFFF;

		return (string) (0 === $positive ? 1 : $positive);
	}

	/**
	 * Produces a safe BatchMessage key (1..128 chars matching `[A-Za-z0-9][A-Za-z0-9_.:-]*`).
	 */
	public function messageKey(string $kind, string $rawSourceId): string
	{
		$prefix = match ($kind) {
			'taxonomy' => 'tax',
			'taxonomy_term' => 'term',
			'media' => 'media',
			'redirect' => 'redir',
			default => 'item',
		};

		return $prefix.'_'.substr(hash('sha256', $kind."\0".$rawSourceId), 0, 24);
	}

	public function idempotencyKey(int $runId, string $kind, string $rawSourceId): string
	{
		return sprintf('imp:%d:%s', $runId, substr(hash('sha256', $kind."\0".$rawSourceId), 0, 48));
	}
}
