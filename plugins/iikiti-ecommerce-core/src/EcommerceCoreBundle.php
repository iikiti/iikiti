<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCore;

use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Plugin\PluginBundle;

final class EcommerceCoreBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-core';

	public const ROLE_ECOMMERCE_MANAGER = 'ROLE_ECOMMERCE_MANAGER';
	public const ROLE_ECOMMERCE_FULFILLMENT = 'ROLE_ECOMMERCE_FULFILLMENT';
	public const ROLE_ECOMMERCE_SUPPORT = 'ROLE_ECOMMERCE_SUPPORT';

	#[\Override]
	public function boot(): void
	{
		parent::boot();

		$roles = [
			self::ROLE_ECOMMERCE_MANAGER => 'E-Commerce Manager',
			self::ROLE_ECOMMERCE_FULFILLMENT => 'E-Commerce Fulfillment',
			self::ROLE_ECOMMERCE_SUPPORT => 'E-Commerce Support',
		];

		foreach ($roles as $role => $label) {
			if (null === UserRoleEnum::tryFrom($role)) {
				UserRoleEnum::register($label, $role);
			}
		}
	}
}
