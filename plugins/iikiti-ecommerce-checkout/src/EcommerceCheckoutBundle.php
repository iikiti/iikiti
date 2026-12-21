<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceCheckout;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceCheckout\Entity\Order;
use iikiti\Extension\EcommerceCheckout\Entity\ReturnRequest;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceCheckoutBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-checkout';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_order' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [Order::class],
						'initial_marking' => Order::STATE_DRAFT,
						'places' => [
							Order::STATE_DRAFT,
							Order::STATE_AWAITING_PAYMENT,
							Order::STATE_PAYMENT_FAILED,
							Order::STATE_PAID,
							Order::STATE_PROCESSING,
							Order::STATE_PARTIALLY_SHIPPED,
							Order::STATE_SHIPPED,
							Order::STATE_COMPLETED,
							Order::STATE_CANCELLED,
							Order::STATE_REFUNDED,
						],
						'transitions' => [
							'submit_checkout' => ['from' => Order::STATE_DRAFT, 'to' => Order::STATE_AWAITING_PAYMENT],
							'confirm_payment' => ['from' => Order::STATE_AWAITING_PAYMENT, 'to' => Order::STATE_PAID],
							'fail_payment' => ['from' => Order::STATE_AWAITING_PAYMENT, 'to' => Order::STATE_PAYMENT_FAILED],
							'retry_payment' => ['from' => Order::STATE_PAYMENT_FAILED, 'to' => Order::STATE_AWAITING_PAYMENT],
							'cancel' => ['from' => [Order::STATE_DRAFT, Order::STATE_AWAITING_PAYMENT, Order::STATE_PAYMENT_FAILED, Order::STATE_PAID], 'to' => Order::STATE_CANCELLED],
							'start_processing' => ['from' => Order::STATE_PAID, 'to' => Order::STATE_PROCESSING],
							'start_processing_on_terms' => ['from' => Order::STATE_AWAITING_PAYMENT, 'to' => Order::STATE_PROCESSING],
							'cancel_unpaid_terms' => ['from' => Order::STATE_PROCESSING, 'to' => Order::STATE_CANCELLED],
							'ship_partial' => ['from' => Order::STATE_PROCESSING, 'to' => Order::STATE_PARTIALLY_SHIPPED],
							'ship_all' => ['from' => [Order::STATE_PROCESSING, Order::STATE_PARTIALLY_SHIPPED], 'to' => Order::STATE_SHIPPED],
							'complete' => ['from' => Order::STATE_SHIPPED, 'to' => Order::STATE_COMPLETED],
							'complete_direct' => ['from' => [Order::STATE_PAID, Order::STATE_PROCESSING], 'to' => Order::STATE_COMPLETED],
							'refund_full' => ['from' => [Order::STATE_PAID, Order::STATE_PROCESSING, Order::STATE_PARTIALLY_SHIPPED, Order::STATE_SHIPPED, Order::STATE_COMPLETED], 'to' => Order::STATE_REFUNDED],
						],
					],
					'ecommerce_rma' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [ReturnRequest::class],
						'initial_marking' => ReturnRequest::STATE_REQUESTED,
						'places' => [
							ReturnRequest::STATE_REQUESTED,
							ReturnRequest::STATE_APPROVED,
							ReturnRequest::STATE_RECEIVED,
							ReturnRequest::STATE_INSPECTED,
							ReturnRequest::STATE_REFUNDED,
							ReturnRequest::STATE_REJECTED,
						],
						'transitions' => [
							'approve' => ['from' => ReturnRequest::STATE_REQUESTED, 'to' => ReturnRequest::STATE_APPROVED],
							'reject' => ['from' => [ReturnRequest::STATE_REQUESTED, ReturnRequest::STATE_INSPECTED], 'to' => ReturnRequest::STATE_REJECTED],
							'receive' => ['from' => ReturnRequest::STATE_APPROVED, 'to' => ReturnRequest::STATE_RECEIVED],
							'inspect' => ['from' => ReturnRequest::STATE_RECEIVED, 'to' => ReturnRequest::STATE_INSPECTED],
							'refund' => ['from' => ReturnRequest::STATE_INSPECTED, 'to' => ReturnRequest::STATE_REFUNDED],
						],
					],
				],
			]);
		}
	}
}
