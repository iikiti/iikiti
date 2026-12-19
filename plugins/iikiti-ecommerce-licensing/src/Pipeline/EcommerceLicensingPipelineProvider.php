<?php

declare(strict_types=1);

namespace iikiti\Extension\EcommerceLicensing\Pipeline;

use iikiti\CMS\Pipeline\Contract\PipelineActionDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineActionHandlerInterface;
use iikiti\CMS\Pipeline\Contract\PipelineActionProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineContextLinkProviderInterface;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerDescriptor;
use iikiti\CMS\Pipeline\Contract\PipelineTriggerProviderInterface;
use iikiti\CMS\Pipeline\Model\PipelineAccessPolicy;
use iikiti\CMS\Pipeline\Model\PipelineExecutionMode;
use iikiti\CMS\Pipeline\Socket\PipelineSocketDefinition;
use iikiti\Extension\EcommerceLicensing\EcommerceLicensingBundle;

final readonly class EcommerceLicensingPipelineProvider implements
	PipelineTriggerProviderInterface,
	PipelineActionProviderInterface,
	PipelineContextLinkProviderInterface
{
	public const string GROUP = 'E-Commerce Software Licensing';

	public const string TRIGGER_ISSUED = 'ecommerce.license.issued';
	public const string TRIGGER_ACTIVATED = 'ecommerce.license.activated';
	public const string TRIGGER_DEACTIVATED = 'ecommerce.license.deactivated';
	public const string TRIGGER_SUSPENDED = 'ecommerce.license.suspended';
	public const string TRIGGER_REVOKED = 'ecommerce.license.revoked';
	public const string TRIGGER_EXPIRED = 'ecommerce.license.expired';

	public const string ACTION_REVOKE = 'ecommerce.license.revoke';
	public const string ACTION_EXTEND_EXPIRY = 'ecommerce.license.extend_expiry';

	public function __construct(
		private RevokeLicenseActionHandler $revokeHandler,
		private ExtendLicenseExpiryActionHandler $extendExpiryHandler,
	) {
	}

	#[\Override]
	public function getTriggers(): array
	{
		$baseSockets = [
			new PipelineSocketDefinition('site_id', 'Site ID', 'output', 'number'),
			new PipelineSocketDefinition('license_id', 'License ID', 'output', 'number'),
			new PipelineSocketDefinition('policy_id', 'Policy ID', 'output', 'number'),
			new PipelineSocketDefinition('key_last4', 'Key Last 4', 'output', 'string'),
			new PipelineSocketDefinition('state', 'State', 'output', 'string'),
			new PipelineSocketDefinition('active_seats_count', 'Active Seats', 'output', 'number'),
			new PipelineSocketDefinition('max_seats', 'Max Seats', 'output', 'number'),
		];

		return [
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_ISSUED,
				label: 'Software License Issued',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a software license is issued (never emits raw keys or hashes).',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $baseSockets,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_ACTIVATED,
				label: 'Software License Activated',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a new device seat is activated on a license.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$baseSockets, new PipelineSocketDefinition('device_label', 'Device Label', 'output', 'string')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_DEACTIVATED,
				label: 'Software License Deactivated',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a device seat is deactivated from a license.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $baseSockets,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_SUSPENDED,
				label: 'Software License Suspended',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a license is suspended.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $baseSockets,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_REVOKED,
				label: 'Software License Revoked',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a license is revoked.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: [...$baseSockets, new PipelineSocketDefinition('reason', 'Reason', 'output', 'string')],
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
			new PipelineTriggerDescriptor(
				key: self::TRIGGER_EXPIRED,
				label: 'Software License Expired',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Fires when a license expires.',
				executionModes: [PipelineExecutionMode::ASYNC],
				outputSockets: $baseSockets,
				accessPolicy: PipelineAccessPolicy::INTERNAL_ONLY,
			),
		];
	}

	#[\Override]
	public function getActions(): array
	{
		return [
			new PipelineActionDescriptor(
				key: self::ACTION_REVOKE,
				label: 'Revoke Software License',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Revokes a software license immediately.',
				inputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('license_id', 'License ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('reason', 'Reason', 'input', 'string', required: false),
				],
				outputSockets: [
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('revoked_at', 'Revoked At', 'output', 'string'),
				],
			),
			new PipelineActionDescriptor(
				key: self::ACTION_EXTEND_EXPIRY,
				label: 'Extend License Expiry',
				pluginSlug: EcommerceLicensingBundle::PLUGIN_SLUG,
				group: self::GROUP,
				description: 'Extends a software license expiration date by the given number of days.',
				inputSockets: [
					new PipelineSocketDefinition('site_id', 'Site ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('license_id', 'License ID', 'input', 'number', required: true),
					new PipelineSocketDefinition('days', 'Days to Extend', 'input', 'number', required: true),
				],
				outputSockets: [
					new PipelineSocketDefinition('state', 'State', 'output', 'string'),
					new PipelineSocketDefinition('expires_at', 'Expires At', 'output', 'string'),
				],
			),
		];
	}

	#[\Override]
	public function getHandler(string $actionKey): ?PipelineActionHandlerInterface
	{
		return match ($actionKey) {
			self::ACTION_REVOKE => $this->revokeHandler,
			self::ACTION_EXTEND_EXPIRY => $this->extendExpiryHandler,
			default => null,
		};
	}

	#[\Override]
	public function supports(string $contextType): bool
	{
		return in_array($contextType, ['ecommerce_license', 'ecommerce_license_policy'], true);
	}

	/**
	 * @return array{label: string, path: string}
	 */
	#[\Override]
	public function resolveLink(int $siteId, string $contextType, string $contextId): array
	{
		return match ($contextType) {
			'ecommerce_license_policy' => ['label' => 'Open License Policies', 'path' => '/ecommerce/licenses?tab=policies'],
			default => ['label' => 'Open Software Licenses', 'path' => '/ecommerce/licenses?tab=licenses'],
		};
	}
}
