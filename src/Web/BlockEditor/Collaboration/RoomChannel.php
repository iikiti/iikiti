<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Value\LocaleTag;

/**
 * Canonical collaboration room identifier, scoped by site, context,
 * `content_epoch`, and optional content locale so restore/replace abandons
 * stale Yjs documents and locales never collide.
 */
final class RoomChannel
{
	public const EPOCH_PROPERTY = 'content_epoch';

	public static function for(
		string $contextType,
		int $contextId,
		int $epoch = 0,
		int $siteId = 0,
		?string $locale = null,
	): string {
		$base = sprintf('room/%d:%s:%d:%d', $siteId, $contextType, $contextId, $epoch);
		if (is_string($locale) && '' !== trim($locale)) {
			$parsed = LocaleTag::tryFromString(trim($locale));
			if (null !== $parsed) {
				return $base.':'.$parsed->getTag();
			}
		}

		return $base;
	}
}
