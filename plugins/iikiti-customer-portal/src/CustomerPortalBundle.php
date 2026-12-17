<?php

declare(strict_types=1);

namespace iikiti\Extension\CustomerPortal;

use iikiti\CMS\Plugin\PluginBundle;

final class CustomerPortalBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-customer-portal';

	#[\Override]
	public function getPath(): string
	{
		return \dirname(__DIR__);
	}
}
