<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

/**
 * Resolves effective spam configuration by merging built-in defaults,
 * site-level defaults (`form_site_settings.default_spam_config`), and
 * per-form overrides (`form_definitions.spam_config`).
 */
final readonly class FormSpamConfigResolver
{
	/** @var array<string,mixed> */
	public const DEFAULTS = [
		'spamThreshold' => 50,
		'firewallStrikesEnabled' => true,
		'honeypotEnabled' => true,
		'timeTrapEnabled' => true,
		'duplicateCheckEnabled' => true,
		'knownSpammerCheckEnabled' => true,
		'knownSpammerScore' => 60,
		'contentHeuristicsEnabled' => true,
		'defaultPhrasesEnabled' => true,
		'defaultPhraseScore' => 50,
		'keywordCheckEnabled' => true,
		'linkCheckEnabled' => true,
		'maxLinks' => 3,
		'inheritSiteKeywords' => true,
		'blockedKeywords' => [],
		'allowedKeywords' => [],
	];

	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function getSiteDefaults(int $siteId): array
	{
		if ($siteId <= 0) {
			return self::DEFAULTS;
		}

		$table = $this->tableNames->resolve('form_site_settings');
		$raw = $this->connection->fetchOne(
			sprintf('SELECT default_spam_config FROM %s WHERE site_id = :siteId LIMIT 1', $table),
			['siteId' => $siteId],
		);

		$siteConfig = [];
		if (is_string($raw) && '' !== $raw) {
			$decoded = json_decode($raw, true);
			if (is_array($decoded)) {
				$siteConfig = $decoded;
			}
		} elseif (is_array($raw)) {
			$siteConfig = $raw;
		}

		return array_merge(self::DEFAULTS, $siteConfig);
	}

	/**
	 * @param array<string,mixed> $formSpamConfig
	 *
	 * @return array<string,mixed>
	 */
	public function resolve(int $siteId, array $formSpamConfig = []): array
	{
		$siteConfig = $this->getSiteDefaults($siteId);
		$merged = array_merge($siteConfig, $formSpamConfig);

		$inheritKeywords = false !== ($merged['inheritSiteKeywords'] ?? true);
		if ($inheritKeywords) {
			$merged['blockedKeywords'] = $this->mergeStringLists(
				is_array($siteConfig['blockedKeywords'] ?? null) ? $siteConfig['blockedKeywords'] : [],
				is_array($formSpamConfig['blockedKeywords'] ?? null) ? $formSpamConfig['blockedKeywords'] : [],
			);
			$merged['allowedKeywords'] = $this->mergeStringLists(
				is_array($siteConfig['allowedKeywords'] ?? null) ? $siteConfig['allowedKeywords'] : [],
				is_array($formSpamConfig['allowedKeywords'] ?? null) ? $formSpamConfig['allowedKeywords'] : [],
			);
		}

		return $merged;
	}

	/**
	 * @param array<mixed> $a
	 * @param array<mixed> $b
	 *
	 * @return list<string>
	 */
	private function mergeStringLists(array $a, array $b): array
	{
		$seen = [];
		foreach (array_merge($a, $b) as $item) {
			if (!is_string($item)) {
				continue;
			}
			$trimmed = trim($item);
			if ('' === $trimmed) {
				continue;
			}
			$seen[mb_strtolower($trimmed)] = $trimmed;
		}

		return array_values($seen);
	}
}
