<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Canonical collaboration room identifier, versioned by `content_epoch` so
 * restore/replace abandons any stale in-memory Yjs document on the relay.
 */
final class RoomChannel
{
	public const EPOCH_PROPERTY = 'content_epoch';

	public static function for(string $contextType, int $contextId, int $epoch = 0): string
	{
		return sprintf('room/%s:%d:%d', $contextType, $contextId, $epoch);
	}
}
