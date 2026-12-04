<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Value\LocaleTag;

/**
 * Canonical exclusive-lock key builder.
 *
 * Normalizes `'page' => 'object'` so content endpoints (`object`) and settings
 * endpoints (`page`) always map to the exact same `editor_locks.lock_key`.
 */
final class EditorLockKey
{
	public static function for(
		int $siteId,
		string $contextType,
		int $contextId,
		?string $locale = null,
	): string {
		$normalizedType = 'page' === $contextType ? 'object' : $contextType;
		$localePart = 'default';
		if (is_string($locale) && '' !== trim($locale)) {
			try {
				$parsed = LocaleTag::tryFromString(trim($locale));
			} catch (\InvalidArgumentException) {
				$parsed = null;
			}
			if (null !== $parsed) {
				$localePart = $parsed->getTag();
			}
		}

		return sprintf('%d:%s:%d:%s', max(0, $siteId), $normalizedType, max(0, $contextId), $localePart);
	}
}
