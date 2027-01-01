<?php

declare(strict_types=1);

namespace iikiti\CMS\Site;

/**
 * Lifecycle status of a Site across the Control Plane and isolated runtimes.
 */
enum SiteStatus: string
{
	case Provisioning = 'provisioning';
	case Live = 'live';
	case Disabled = 'disabled';
	case Maintenance = 'maintenance';
	case Deleting = 'deleting';

	public static function fromString(?string $value): self
	{
		if (null === $value || '' === trim($value)) {
			return self::Live;
		}

		return self::tryFrom(strtolower(trim($value))) ?? self::Live;
	}
}
