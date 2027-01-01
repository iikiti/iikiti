<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

/**
 * Controls whether a settings schema is projected from the Control Plane to
 * enrolled Remote Site Runtimes. Defaults to {@see self::None} (fail-closed).
 */
enum RuntimeVisibility: string
{
	case None = 'none';
	case SharedReadOnly = 'shared_read_only';
	case SiteScopedSecret = 'site_scoped_secret';

	public static function tryFromNullable(?string $value): ?self
	{
		if (null === $value || '' === trim($value)) {
			return null;
		}

		return self::tryFrom(strtolower(trim($value)));
	}
}
