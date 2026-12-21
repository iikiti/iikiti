<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b;

use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Plugin\PluginBundle;
use iikiti\Extension\EcommerceB2b\Entity\B2bApplication;
use iikiti\Extension\EcommerceB2b\Entity\B2bInvoice;
use iikiti\Extension\EcommerceB2b\Entity\B2bPurchaseApproval;
use iikiti\Extension\EcommerceB2b\Entity\B2bRfq;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;

final class EcommerceB2bBundle extends PluginBundle
{
	public const string PLUGIN_SLUG = 'iikiti-ecommerce-b2b';
	public const string ROLE_ECOMMERCE_FINANCE = 'ROLE_ECOMMERCE_FINANCE';

	#[\Override]
	public function boot(): void
	{
		parent::boot();

		if (null === UserRoleEnum::tryFrom(self::ROLE_ECOMMERCE_FINANCE)) {
			UserRoleEnum::register('E-Commerce Finance', self::ROLE_ECOMMERCE_FINANCE);
		}
	}

	#[\Override]
	public function prependExtension(ContainerConfigurator $container, ContainerBuilder $builder): void
	{
		parent::prependExtension($container, $builder);

		if (!$builder->hasExtension('workflow')) {
			return;
		}

		$builder->prependExtensionConfig('workflow', [
			'workflows' => [
				'ecommerce_b2b_application' => [
					'type' => 'state_machine',
					'marking_store' => ['type' => 'method', 'property' => 'state'],
					'supports' => [B2bApplication::class],
					'initial_marking' => B2bApplication::STATE_SUBMITTED,
					'places' => [
						B2bApplication::STATE_SUBMITTED,
						B2bApplication::STATE_UNDER_REVIEW,
						B2bApplication::STATE_APPROVED,
						B2bApplication::STATE_REJECTED,
					],
					'transitions' => [
						'begin_review' => ['from' => B2bApplication::STATE_SUBMITTED, 'to' => B2bApplication::STATE_UNDER_REVIEW],
						'approve' => ['from' => [B2bApplication::STATE_SUBMITTED, B2bApplication::STATE_UNDER_REVIEW], 'to' => B2bApplication::STATE_APPROVED],
						'reject' => ['from' => [B2bApplication::STATE_SUBMITTED, B2bApplication::STATE_UNDER_REVIEW], 'to' => B2bApplication::STATE_REJECTED],
					],
				],
				'ecommerce_b2b_approval' => [
					'type' => 'state_machine',
					'marking_store' => ['type' => 'method', 'property' => 'state'],
					'supports' => [B2bPurchaseApproval::class],
					'initial_marking' => B2bPurchaseApproval::STATE_PENDING,
					'places' => [
						B2bPurchaseApproval::STATE_PENDING,
						B2bPurchaseApproval::STATE_APPROVED,
						B2bPurchaseApproval::STATE_REJECTED,
						B2bPurchaseApproval::STATE_CANCELLED,
						B2bPurchaseApproval::STATE_CONVERTED,
						B2bPurchaseApproval::STATE_EXPIRED,
					],
					'transitions' => [
						'approve' => ['from' => B2bPurchaseApproval::STATE_PENDING, 'to' => B2bPurchaseApproval::STATE_APPROVED],
						'reject' => ['from' => B2bPurchaseApproval::STATE_PENDING, 'to' => B2bPurchaseApproval::STATE_REJECTED],
						'cancel' => ['from' => B2bPurchaseApproval::STATE_PENDING, 'to' => B2bPurchaseApproval::STATE_CANCELLED],
						'expire' => ['from' => B2bPurchaseApproval::STATE_PENDING, 'to' => B2bPurchaseApproval::STATE_EXPIRED],
						'convert' => ['from' => B2bPurchaseApproval::STATE_APPROVED, 'to' => B2bPurchaseApproval::STATE_CONVERTED],
					],
				],
				'ecommerce_b2b_rfq' => [
					'type' => 'state_machine',
					'marking_store' => ['type' => 'method', 'property' => 'state'],
					'supports' => [B2bRfq::class],
					'initial_marking' => B2bRfq::STATE_DRAFT,
					'places' => [
						B2bRfq::STATE_DRAFT,
						B2bRfq::STATE_SUBMITTED,
						B2bRfq::STATE_UNDER_REVIEW,
						B2bRfq::STATE_QUOTED,
						B2bRfq::STATE_REVISION_REQUESTED,
						B2bRfq::STATE_ACCEPTED,
						B2bRfq::STATE_REJECTED,
						B2bRfq::STATE_EXPIRED,
						B2bRfq::STATE_CONVERTED,
						B2bRfq::STATE_CANCELLED,
					],
					'transitions' => [
						'submit' => ['from' => B2bRfq::STATE_DRAFT, 'to' => B2bRfq::STATE_SUBMITTED],
						'begin_review' => ['from' => [B2bRfq::STATE_SUBMITTED, B2bRfq::STATE_REVISION_REQUESTED], 'to' => B2bRfq::STATE_UNDER_REVIEW],
						'send_quote' => ['from' => [B2bRfq::STATE_SUBMITTED, B2bRfq::STATE_UNDER_REVIEW, B2bRfq::STATE_REVISION_REQUESTED], 'to' => B2bRfq::STATE_QUOTED],
						'request_revision' => ['from' => B2bRfq::STATE_QUOTED, 'to' => B2bRfq::STATE_REVISION_REQUESTED],
						'accept' => ['from' => B2bRfq::STATE_QUOTED, 'to' => B2bRfq::STATE_ACCEPTED],
						'reject' => ['from' => [B2bRfq::STATE_SUBMITTED, B2bRfq::STATE_UNDER_REVIEW, B2bRfq::STATE_QUOTED, B2bRfq::STATE_REVISION_REQUESTED], 'to' => B2bRfq::STATE_REJECTED],
						'expire' => ['from' => [B2bRfq::STATE_QUOTED, B2bRfq::STATE_ACCEPTED], 'to' => B2bRfq::STATE_EXPIRED],
						'convert' => ['from' => B2bRfq::STATE_ACCEPTED, 'to' => B2bRfq::STATE_CONVERTED],
						'cancel' => ['from' => [B2bRfq::STATE_DRAFT, B2bRfq::STATE_SUBMITTED, B2bRfq::STATE_UNDER_REVIEW, B2bRfq::STATE_QUOTED, B2bRfq::STATE_REVISION_REQUESTED], 'to' => B2bRfq::STATE_CANCELLED],
					],
				],
				'ecommerce_b2b_invoice' => [
					'type' => 'state_machine',
					'marking_store' => ['type' => 'method', 'property' => 'state'],
					'supports' => [B2bInvoice::class],
					'initial_marking' => B2bInvoice::STATE_DRAFT,
					'places' => [
						B2bInvoice::STATE_DRAFT,
						B2bInvoice::STATE_ISSUED,
						B2bInvoice::STATE_PARTIALLY_PAID,
						B2bInvoice::STATE_PAID,
						B2bInvoice::STATE_OVERDUE,
						B2bInvoice::STATE_VOID,
					],
					'transitions' => [
						'issue' => ['from' => B2bInvoice::STATE_DRAFT, 'to' => B2bInvoice::STATE_ISSUED],
						'record_partial' => ['from' => [B2bInvoice::STATE_ISSUED, B2bInvoice::STATE_PARTIALLY_PAID, B2bInvoice::STATE_OVERDUE], 'to' => B2bInvoice::STATE_PARTIALLY_PAID],
						'mark_paid' => ['from' => [B2bInvoice::STATE_ISSUED, B2bInvoice::STATE_PARTIALLY_PAID, B2bInvoice::STATE_OVERDUE], 'to' => B2bInvoice::STATE_PAID],
						'mark_overdue' => ['from' => [B2bInvoice::STATE_ISSUED, B2bInvoice::STATE_PARTIALLY_PAID], 'to' => B2bInvoice::STATE_OVERDUE],
						'void' => ['from' => [B2bInvoice::STATE_DRAFT, B2bInvoice::STATE_ISSUED, B2bInvoice::STATE_PARTIALLY_PAID, B2bInvoice::STATE_OVERDUE], 'to' => B2bInvoice::STATE_VOID],
					],
				],
			],
		]);
	}
}
