<?php

declare(strict_types=1);

namespace iikiti\CMS\Plugin\External\Model;

enum ExternalVersionPolicy: string
{
	case All = 'all';
	case ExcludeMajor = 'exclude_major';
	case PatchOnly = 'patch_only';
	case Pinned = 'pinned';

	public function label(): string
	{
		return match ($this) {
			self::All => 'All updates (major, minor, and patch)',
			self::ExcludeMajor => 'Exclude major version changes (minor and patch only)',
			self::PatchOnly => 'Patch updates only',
			self::Pinned => 'Pinned (manual updates only)',
		};
	}
}
