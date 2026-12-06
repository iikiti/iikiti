<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommercePayments;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommercePayments\Entity\PaymentTransaction;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommercePaymentsBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-payments';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_payment' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [PaymentTransaction::class],
						'initial_marking' => PaymentTransaction::STATE_PENDING,
						'places' => [
							PaymentTransaction::STATE_PENDING,
							PaymentTransaction::STATE_AUTHORIZED,
							PaymentTransaction::STATE_CAPTURED,
							PaymentTransaction::STATE_PARTIALLY_REFUNDED,
							PaymentTransaction::STATE_REFUNDED,
							PaymentTransaction::STATE_VOIDED,
							PaymentTransaction::STATE_FAILED,
						],
						'transitions' => [
							'authorize' => ['from' => PaymentTransaction::STATE_PENDING, 'to' => PaymentTransaction::STATE_AUTHORIZED],
							'capture' => ['from' => [PaymentTransaction::STATE_PENDING, PaymentTransaction::STATE_AUTHORIZED], 'to' => PaymentTransaction::STATE_CAPTURED],
							'void' => ['from' => PaymentTransaction::STATE_AUTHORIZED, 'to' => PaymentTransaction::STATE_VOIDED],
							'fail' => ['from' => [PaymentTransaction::STATE_PENDING, PaymentTransaction::STATE_AUTHORIZED], 'to' => PaymentTransaction::STATE_FAILED],
							'refund_partial' => ['from' => [PaymentTransaction::STATE_CAPTURED, PaymentTransaction::STATE_PARTIALLY_REFUNDED], 'to' => PaymentTransaction::STATE_PARTIALLY_REFUNDED],
							'refund_full' => ['from' => [PaymentTransaction::STATE_CAPTURED, PaymentTransaction::STATE_PARTIALLY_REFUNDED], 'to' => PaymentTransaction::STATE_REFUNDED],
						],
					],
				],
			]);
		}
	}
}
