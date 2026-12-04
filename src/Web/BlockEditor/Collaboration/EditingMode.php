<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Effective editing mode for a block editor session.
 */
enum EditingMode: string
{
	case Collaborative = 'collaborative';
	case Exclusive = 'exclusive';

	public static function tryFromNullable(mixed $value): ?self
	{
		if (!is_string($value)) {
			return null;
		}

		return self::tryFrom(strtolower(trim($value)));
	}
}
