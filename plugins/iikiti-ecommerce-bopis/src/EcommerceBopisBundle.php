<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceBopis;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceBopis\Entity\PickupOrder;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceBopisBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-bopis';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_pickup' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [PickupOrder::class],
						'initial_marking' => PickupOrder::STATE_PENDING,
						'places' => [
							PickupOrder::STATE_PENDING,
							PickupOrder::STATE_PREPARING,
							PickupOrder::STATE_READY_FOR_PICKUP,
							PickupOrder::STATE_PICKED_UP,
							PickupOrder::STATE_EXPIRED,
							PickupOrder::STATE_CANCELLED,
						],
						'transitions' => [
							'start_preparing' => ['from' => PickupOrder::STATE_PENDING, 'to' => PickupOrder::STATE_PREPARING],
							'mark_ready' => ['from' => [PickupOrder::STATE_PENDING, PickupOrder::STATE_PREPARING], 'to' => PickupOrder::STATE_READY_FOR_PICKUP],
							'handover' => ['from' => PickupOrder::STATE_READY_FOR_PICKUP, 'to' => PickupOrder::STATE_PICKED_UP],
							'expire' => ['from' => PickupOrder::STATE_READY_FOR_PICKUP, 'to' => PickupOrder::STATE_EXPIRED],
							'cancel' => ['from' => [PickupOrder::STATE_PENDING, PickupOrder::STATE_PREPARING, PickupOrder::STATE_READY_FOR_PICKUP], 'to' => PickupOrder::STATE_CANCELLED],
						],
					],
				],
			]);
		}
	}
}
