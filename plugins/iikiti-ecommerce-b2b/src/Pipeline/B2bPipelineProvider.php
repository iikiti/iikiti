<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceB2b\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceB2b\EcommerceB2bBundle;

final readonly class B2bPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce B2B';

	public function __construct(
		private ?SendInvoiceReminderActionHandler $sendInvoiceReminderHandler = null,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		$triggers = [
			'ecommerce.b2b.company_approved' => 'B2B Company Approved',
			'ecommerce.b2b.approval_requested' => 'B2B Approval Requested',
			'ecommerce.b2b.approval_decided' => 'B2B Approval Decided',
			'ecommerce.b2b.rfq_submitted' => 'B2B RFQ Submitted',
			'ecommerce.b2b.rfq_quoted' => 'B2B RFQ Quoted',
			'ecommerce.b2b.rfq_converted' => 'B2B RFQ Converted',
			'ecommerce.b2b.invoice_issued' => 'B2B Invoice Issued',
			'ecommerce.b2b.invoice_overdue' => 'B2B Invoice Overdue',
			'ecommerce.b2b.invoice_paid' => 'B2B Invoice Paid',
		];

		$descriptors = [];
		foreach ($triggers as $key => $label) {
			$descriptors[] = new PipelineTriggerDescriptor(
				key: $key,
				label: $label,
				pluginSlug: EcommerceB2bBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: sprintf('Fires when %s occurs.', strtolower($label)),
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('entity_id', 'Entity ID', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			);
		}

		return $descriptors;
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: 'ecommerce.b2b.send_invoice_reminder',
				label: 'Send B2B Invoice Reminder',
				pluginSlug: EcommerceB2bBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Queues a payment reminder email for an open or overdue B2B invoice.',
				inputSockets: [
					new PipelineSocketDefinition('invoice_id', 'Invoice ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('sent', 'Sent', 'output', 'boolean'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return 'ecommerce.b2b.send_invoice_reminder' === $actionKey ? $this->sendInvoiceReminderHandler : null;
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return str_starts_with($contextType, 'ecommerce_b2b_');
	}

	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return ['label' => 'Open B2B Management', 'path' => '/ecommerce/b2b'];
	}
}
