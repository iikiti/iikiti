<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Mode;

enum MaintenanceMode: string
{
	case Normal = 'normal';
	case ReadOnly = 'read_only';
	case Maintenance = 'maintenance';

	public function isActive(): bool
	{
		return self::Normal !== $this;
	}

	public function blocksWrites(): bool
	{
		return self::Normal !== $this;
	}

	public function blocksReads(): bool
	{
		return self::Maintenance === $this;
	}
}
