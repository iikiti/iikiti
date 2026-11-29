<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

/** Which draft channel(s) a restore (or replace) writes. */
enum RestoreScope: string
{
	case Both = 'both';
	case Blocks = 'blocks';
	case Settings = 'settings';

	public function includesBlocks(): bool
	{
		return self::Settings !== $this;
	}

	public function includesSettings(): bool
	{
		return self::Blocks !== $this;
	}
}
