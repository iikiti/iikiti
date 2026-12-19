<?php

declare(strict_types=1);

namespace iikiti\Extension\Events;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\Events\Entity\EventBooking;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EventsBundle extends PluginBundle
{
	public const string PLUGIN_SLUG = 'iikiti-events';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'events_booking' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [EventBooking::class],
						'initial_marking' => EventBooking::STATE_DRAFT,
						'places' => [
							EventBooking::STATE_DRAFT,
							EventBooking::STATE_HELD,
							EventBooking::STATE_AWAITING_PAYMENT,
							EventBooking::STATE_DEPOSIT_PAID,
							EventBooking::STATE_CONFIRMED,
							EventBooking::STATE_CANCELLED,
							EventBooking::STATE_REFUNDED,
							EventBooking::STATE_EXPIRED,
							EventBooking::STATE_NO_SHOW,
						],
						'transitions' => [
							'hold' => [
								'from' => [EventBooking::STATE_DRAFT],
								'to' => EventBooking::STATE_HELD,
							],
							'submit_payment' => [
								'from' => [EventBooking::STATE_DRAFT, EventBooking::STATE_HELD],
								'to' => EventBooking::STATE_AWAITING_PAYMENT,
							],
							'confirm_free' => [
								'from' => [EventBooking::STATE_DRAFT, EventBooking::STATE_HELD],
								'to' => EventBooking::STATE_CONFIRMED,
							],
							'confirm_deposit' => [
								'from' => [EventBooking::STATE_AWAITING_PAYMENT, EventBooking::STATE_HELD],
								'to' => EventBooking::STATE_DEPOSIT_PAID,
							],
							'confirm_paid' => [
								'from' => [EventBooking::STATE_AWAITING_PAYMENT, EventBooking::STATE_HELD],
								'to' => EventBooking::STATE_CONFIRMED,
							],
							'complete_balance' => [
								'from' => [EventBooking::STATE_DEPOSIT_PAID],
								'to' => EventBooking::STATE_CONFIRMED,
							],
							'cancel' => [
								'from' => [
									EventBooking::STATE_DRAFT,
									EventBooking::STATE_HELD,
									EventBooking::STATE_AWAITING_PAYMENT,
									EventBooking::STATE_DEPOSIT_PAID,
									EventBooking::STATE_CONFIRMED,
								],
								'to' => EventBooking::STATE_CANCELLED,
							],
							'refund' => [
								'from' => [
									EventBooking::STATE_DEPOSIT_PAID,
									EventBooking::STATE_CONFIRMED,
									EventBooking::STATE_CANCELLED,
								],
								'to' => EventBooking::STATE_REFUNDED,
							],
							'expire' => [
								'from' => [EventBooking::STATE_DRAFT, EventBooking::STATE_HELD, EventBooking::STATE_AWAITING_PAYMENT],
								'to' => EventBooking::STATE_EXPIRED,
							],
							'mark_no_show' => [
								'from' => [EventBooking::STATE_CONFIRMED],
								'to' => EventBooking::STATE_NO_SHOW,
							],
						],
					],
				],
			]);
		}
	}
}
