<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceTaxProviders\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceTaxProviders\EcommerceTaxProvidersBundle;

final readonly class TaxProvidersPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce Tax Providers';

	public const string TRIGGER_VAT_VALIDATED = 'ecommerce.tax.vat_validated';
	public const string TRIGGER_COMMITTED = 'ecommerce.tax.transaction_committed';
	public const string TRIGGER_FAILED = 'ecommerce.tax.transaction_failed';

	public const string ACTION_RETRY_COMMIT = 'ecommerce.tax.retry_commit';

	public function __construct(
		private RetryTaxCommitActionHandler $retryCommitHandler,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_VAT_VALIDATED,
				label: 'VAT ID Validated',
				pluginSlug: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an EU/UK VAT ID is validated via VIES or HMRC.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('country_code', 'Country Code', 'output', 'string'),
					new PipelineSocketDefinition('valid', 'Valid', 'output', 'boolean'),
					new PipelineSocketDefinition('reverse_charge_eligible', 'Reverse Charge Eligible', 'output', 'boolean'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_COMMITTED,
				label: 'Tax Transaction Committed',
				pluginSlug: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when an order tax transaction is committed to the live tax provider.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('provider_code', 'Provider Code', 'output', 'string'),
					new PipelineSocketDefinition('total_tax_minor', 'Total Tax (Minor)', 'output', 'number'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_FAILED,
				label: 'Tax Transaction Failed',
				pluginSlug: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when committing a tax transaction fails or live tax falls back.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
					new PipelineSocketDefinition('order_number', 'Order Number', 'output', 'string'),
					new PipelineSocketDefinition('provider_code', 'Provider Code', 'output', 'string'),
					new PipelineSocketDefinition('error', 'Error', 'output', 'string'),
				],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_RETRY_COMMIT,
				label: 'Retry Tax Transaction Commit',
				pluginSlug: EcommerceTaxProvidersBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Re-queues committing an order tax transaction to the active tax provider.',
				inputSockets: [
					new PipelineSocketDefinition('order_id', 'Order ID', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('queued', 'Queued', 'output', 'boolean'),
					new PipelineSocketDefinition('order_id', 'Order ID', 'output', 'number'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_RETRY_COMMIT => $this->retryCommitHandler,
			default => null,
		};
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['ecommerce_tax_provider', 'ecommerce_tax_transaction'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return ['label' => 'Open Live Tax Providers', 'path' => '/ecommerce/tax-providers'];
	}
}
