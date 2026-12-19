<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceSubscriptions;

use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceSubscriptions\Entity\Subscription;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceSubscriptionsBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-ecommerce-subscriptions';

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if ($builder->hasExtension('workflow')) {
			$builder->prependExtensionConfig('workflow', [
				'workflows' => [
					'ecommerce_subscription' => [
						'type' => 'state_machine',
						'marking_store' => [
							'type' => 'method',
							'property' => 'state',
						],
						'supports' => [Subscription::class],
						'initial_marking' => Subscription::STATE_INCOMPLETE,
						'places' => [
							Subscription::STATE_INCOMPLETE,
							Subscription::STATE_TRIALING,
							Subscription::STATE_ACTIVE,
							Subscription::STATE_PAST_DUE,
							Subscription::STATE_PAUSED,
							Subscription::STATE_CANCELLED,
							Subscription::STATE_EXPIRED,
						],
						'transitions' => [
							'start_trial' => ['from' => Subscription::STATE_INCOMPLETE, 'to' => Subscription::STATE_TRIALING],
							'activate' => ['from' => [Subscription::STATE_INCOMPLETE, Subscription::STATE_TRIALING], 'to' => Subscription::STATE_ACTIVE],
							'renew_fail' => ['from' => [Subscription::STATE_ACTIVE, Subscription::STATE_TRIALING], 'to' => Subscription::STATE_PAST_DUE],
							'recover_payment' => ['from' => [Subscription::STATE_PAST_DUE, Subscription::STATE_PAUSED], 'to' => Subscription::STATE_ACTIVE],
							'suspend' => ['from' => Subscription::STATE_PAST_DUE, 'to' => Subscription::STATE_PAUSED],
							'pause' => ['from' => Subscription::STATE_ACTIVE, 'to' => Subscription::STATE_PAUSED],
							'resume' => ['from' => Subscription::STATE_PAUSED, 'to' => Subscription::STATE_ACTIVE],
							'cancel' => ['from' => [Subscription::STATE_TRIALING, Subscription::STATE_ACTIVE, Subscription::STATE_PAST_DUE, Subscription::STATE_PAUSED], 'to' => Subscription::STATE_CANCELLED],
							'expire' => ['from' => [Subscription::STATE_PAST_DUE, Subscription::STATE_CANCELLED], 'to' => Subscription::STATE_EXPIRED],
						],
					],
				],
			]);
		}
	}
}
