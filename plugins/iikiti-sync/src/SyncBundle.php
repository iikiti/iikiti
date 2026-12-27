<?php

declare(strict_types=1);

namespace iikiti\Extension\Sync;

use iikiti\CMS\Plugin\PluginBundle;

final class SyncBundle extends PluginBundle
{
	public function getPluginSlug(): string
	{
		return 'iikiti-sync';
	}
}
