<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceLicensing\Entity\License;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceLicensingBundle extends PluginBundle
{
	public const string PLUGIN_SLUG = 'iikiti-ecommerce-licensing';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_license' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [License::class],
						'initial_marking' => License::STATE_ACTIVE,
						'places' => [
							License::STATE_ACTIVE,
							License::STATE_GRACE_PERIOD,
							License::STATE_SUSPENDED,
							License::STATE_EXPIRED,
							License::STATE_REVOKED,
						],
						'transitions' => [
							'enter_grace' => [
								'from' => [License::STATE_ACTIVE],
								'to' => License::STATE_GRACE_PERIOD,
							],
							'suspend' => [
								'from' => [License::STATE_ACTIVE, License::STATE_GRACE_PERIOD],
								'to' => License::STATE_SUSPENDED,
							],
							'reactivate' => [
								'from' => [License::STATE_GRACE_PERIOD, License::STATE_SUSPENDED, License::STATE_EXPIRED],
								'to' => License::STATE_ACTIVE,
							],
							'expire' => [
								'from' => [License::STATE_ACTIVE, License::STATE_GRACE_PERIOD, License::STATE_SUSPENDED],
								'to' => License::STATE_EXPIRED,
							],
							'revoke' => [
								'from' => [License::STATE_ACTIVE, License::STATE_GRACE_PERIOD, License::STATE_SUSPENDED, License::STATE_EXPIRED],
								'to' => License::STATE_REVOKED,
							],
						],
					],
				],
			]);
		}
	}
}
