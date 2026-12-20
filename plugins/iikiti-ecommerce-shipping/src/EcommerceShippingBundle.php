<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceShipping;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceShipping\Entity\Shipment;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceShippingBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-shipping';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_shipment' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [Shipment::class],
						'initial_marking' => Shipment::STATE_PENDING,
						'places' => [
							Shipment::STATE_PENDING,
							Shipment::STATE_ALLOCATED,
							Shipment::STATE_PACKED,
							Shipment::STATE_SHIPPED,
							Shipment::STATE_IN_TRANSIT,
							Shipment::STATE_DELIVERED,
							Shipment::STATE_CANCELLED,
							Shipment::STATE_RETURNED,
						],
						'transitions' => [
							'allocate' => ['from' => Shipment::STATE_PENDING, 'to' => Shipment::STATE_ALLOCATED],
							'pack' => ['from' => Shipment::STATE_ALLOCATED, 'to' => Shipment::STATE_PACKED],
							'ship' => ['from' => [Shipment::STATE_PENDING, Shipment::STATE_ALLOCATED, Shipment::STATE_PACKED], 'to' => Shipment::STATE_SHIPPED],
							'mark_in_transit' => ['from' => Shipment::STATE_SHIPPED, 'to' => Shipment::STATE_IN_TRANSIT],
							'deliver' => ['from' => [Shipment::STATE_SHIPPED, Shipment::STATE_IN_TRANSIT], 'to' => Shipment::STATE_DELIVERED],
							'cancel' => ['from' => [Shipment::STATE_PENDING, Shipment::STATE_ALLOCATED, Shipment::STATE_PACKED], 'to' => Shipment::STATE_CANCELLED],
							'mark_returned' => ['from' => [Shipment::STATE_SHIPPED, Shipment::STATE_IN_TRANSIT, Shipment::STATE_DELIVERED], 'to' => Shipment::STATE_RETURNED],
						],
					],
				],
			]);
		}
	}
}
