<?php

declare(strict_types=1);

namespace iikiti\CMS\Runtime;

/**
 * Deployment topology role configured via `APPLICATION_ROLE`.
 */
enum ApplicationRole: string
{
	case Api = 'api';
	case Consumer = 'consumer';
	case ControlPlane = 'control_plane';
	case SiteRuntime = 'site_runtime';

	public static function fromString(string $value): self
	{
		$normalized = strtolower(trim($value));

		return self::tryFrom($normalized) ?? throw new \InvalidArgumentException(sprintf('Unsupported APPLICATION_ROLE "%s". Allowed values: %s.', $value, implode(', ', array_map(static fn (self $role): string => $role->value, self::cases()))));
	}
}
