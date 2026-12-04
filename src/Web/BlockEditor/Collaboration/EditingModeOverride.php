<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

/**
 * Site- or target-level editing mode override (supports inheriting from parent scope).
 */
enum EditingModeOverride: string
{
	case Inherit = 'inherit';
	case Collaborative = 'collaborative';
	case Exclusive = 'exclusive';

	public static function tryFromNullable(mixed $value): ?self
	{
		if (!is_string($value)) {
			return null;
		}

		return self::tryFrom(strtolower(trim($value)));
	}

	public function toEditingMode(): ?EditingMode
	{
		return match ($this) {
			self::Collaborative => EditingMode::Collaborative,
			self::Exclusive => EditingMode::Exclusive,
			self::Inherit => null,
		};
	}
}
