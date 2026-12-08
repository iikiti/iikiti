<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings;

use iikiti\CMS\Content\Revision\CanonicalJson;
use iikiti\CMS\Settings\Schema\SettingsSchema;

final readonly class SettingsDiffer
{
	/**
	 * Computes a key-level structured diff between two (secret-redacted) snapshots.
	 *
	 * @param array<string,mixed> $from
	 * @param array<string,mixed> $to
	 *
	 * @return array{added: array<string,mixed>, removed: array<string,mixed>, changed: array<string,array{from:mixed,to:mixed}>}
	 */
	public function diff(SettingsSchema $schema, array $from, array $to): array
	{
		$fieldsByKey = $schema->fieldsByKey();
		$allKeys = array_values(array_unique([...array_keys($from), ...array_keys($to)]));
		sort($allKeys, SORT_STRING);

		$added = [];
		$removed = [];
		$changed = [];

		foreach ($allKeys as $key) {
			$inFrom = array_key_exists($key, $from);
			$inTo = array_key_exists($key, $to);
			$isSensitive = ($fieldsByKey[$key]->sensitive ?? false);

			if (!$inFrom && $inTo) {
				$added[$key] = $isSensitive ? '[redacted]' : $to[$key];
				continue;
			}
			if ($inFrom && !$inTo) {
				$removed[$key] = $isSensitive ? '[redacted]' : $from[$key];
				continue;
			}
			if (CanonicalJson::encode($from[$key]) !== CanonicalJson::encode($to[$key])) {
				$changed[$key] = $isSensitive ?
					['from' => '[redacted]', 'to' => '[redacted]'] :
					['from' => $from[$key], 'to' => $to[$key]];
			}
		}

		return [
			'added' => $added,
			'removed' => $removed,
			'changed' => $changed,
		];
	}
}
