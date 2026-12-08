<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

enum SettingsScope: string
{
	case Application = 'application';
	case Site = 'site';
	case User = 'user';

	public static function tryFromString(?string $value): ?self
	{
		if (null === $value) {
			return null;
		}

		return self::tryFrom(strtolower(trim($value)));
	}
}
