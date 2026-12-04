<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use iikiti\CMS\Entity\Object\Site;

/**
 * Reads and validates per-site configuration for `iikiti-redirects` stored
 * under `plugins.configuration.iikiti-redirects`.
 */
final readonly class RedirectSettings
{
	public const PLUGIN_SLUG = 'iikiti-redirects';

	public const DEFAULT_MAX_404_ENTRIES = 5000;
	public const MIN_404_ENTRIES = 100;
	public const MAX_404_ENTRIES = 50000;

	public const DEFAULT_RETENTION_DAYS = 30;
	public const MIN_RETENTION_DAYS = 1;
	public const MAX_RETENTION_DAYS = 365;

	/** @var list<string> */
	public const DEFAULT_IGNORED_404_PATTERNS = [
		'*.php',
		'*.env',
		'/.git/*',
		'/wp-admin/*',
		'/wp-login.php',
		'/xmlrpc.php',
		'/.htaccess',
		'/phpmyadmin/*',
	];

	/**
	 * @return array{
	 *     auto_create_on_page_move: bool,
	 *     track_404: bool,
	 *     max_404_entries: int,
	 *     retention_days: int,
	 *     allow_external_targets: bool,
	 *     ignored_404_patterns: list<string>
	 * }
	 */
	public function forSite(Site $site): array
	{
		$raw = $site->getConfiguration()->getPluginConfiguration(self::PLUGIN_SLUG);

		return $this->normalize((array) $raw);
	}

	/**
	 * @param array<string, mixed> $raw
	 *
	 * @return array{
	 *     auto_create_on_page_move: bool,
	 *     track_404: bool,
	 *     max_404_entries: int,
	 *     retention_days: int,
	 *     allow_external_targets: bool,
	 *     ignored_404_patterns: list<string>
	 * }
	 */
	public function normalize(array $raw): array
	{
		$maxEntries = isset($raw['max_404_entries']) && is_numeric($raw['max_404_entries']) ?
			(int) $raw['max_404_entries'] :
			self::DEFAULT_MAX_404_ENTRIES;
		$maxEntries = max(self::MIN_404_ENTRIES, min(self::MAX_404_ENTRIES, $maxEntries));

		$retentionDays = isset($raw['retention_days']) && is_numeric($raw['retention_days']) ?
			(int) $raw['retention_days'] :
			self::DEFAULT_RETENTION_DAYS;
		$retentionDays = max(self::MIN_RETENTION_DAYS, min(self::MAX_RETENTION_DAYS, $retentionDays));

		$patterns = self::DEFAULT_IGNORED_404_PATTERNS;
		if (array_key_exists('ignored_404_patterns', $raw) && is_array($raw['ignored_404_patterns'])) {
			$cleaned = [];
			foreach ($raw['ignored_404_patterns'] as $pattern) {
				if (!is_string($pattern)) {
					continue;
				}
				$p = trim($pattern);
				if ('' !== $p && strlen($p) <= 255 && 1 !== preg_match('/[\x00-\x1F\x7F]/', $p)) {
					$cleaned[] = $p;
				}
				if (count($cleaned) >= 100) {
					break;
				}
			}
			$patterns = array_values(array_unique($cleaned));
		}

		return [
			'auto_create_on_page_move' => array_key_exists('auto_create_on_page_move', $raw) ? (bool) $raw['auto_create_on_page_move'] : true,
			'track_404' => array_key_exists('track_404', $raw) ? (bool) $raw['track_404'] : true,
			'max_404_entries' => $maxEntries,
			'retention_days' => $retentionDays,
			'allow_external_targets' => array_key_exists('allow_external_targets', $raw) ? (bool) $raw['allow_external_targets'] : true,
			'ignored_404_patterns' => $patterns,
		];
	}
}
