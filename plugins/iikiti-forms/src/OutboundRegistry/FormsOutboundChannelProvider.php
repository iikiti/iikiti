<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\OutboundRegistry;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\OutboundRegistry\OutboundChannelAssignmentDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelDescriptor;
use iikiti\CMS\OutboundRegistry\OutboundChannelProviderInterface;

final readonly class FormsOutboundChannelProvider implements OutboundChannelProviderInterface
{
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
	) {
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	#[\Override]
	public function getRegisteredChannels(?int $siteId = null): array
	{
		$channels = [];
		$where = null !== $siteId ? 'WHERE site_id = :siteId' : '';
		$params = null !== $siteId ? ['siteId' => $siteId] : [];

		$notifAssignments = [];
		foreach ($this->connection->fetchAllAssociative(
			sprintf('SELECT rule_id, site_id, form_id, enabled FROM %s %s', $this->tableNames->resolve('form_notification_assignments'), $where),
			$params,
		) as $a) {
			$notifAssignments[(int) $a['rule_id']][] = new OutboundChannelAssignmentDescriptor((int) $a['site_id'], 'form', (string) $a['form_id'], 'Form #'.$a['form_id'], '/forms/'.$a['form_id'], filter_var($a['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN));
		}

		$notifRules = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, scope, owner_form_id, name, enabled, recipients FROM %s %s', $this->tableNames->resolve('form_notification_rules'), $where),
			$params,
		);
		foreach ($notifRules as $r) {
			$recipients = is_string($r['recipients'] ?? null) ? json_decode($r['recipients'], true) : [];
			$assignments = [];
			if ('local' === ($r['scope'] ?? 'local') && is_numeric($r['owner_form_id'] ?? null)) {
				$assignments[] = new OutboundChannelAssignmentDescriptor((int) $r['site_id'], 'form', (string) $r['owner_form_id'], 'Form #'.$r['owner_form_id'], '/forms/'.$r['owner_form_id']);
			} else {
				$assignments = $notifAssignments[(int) $r['id']] ?? [];
			}
			$channels[] = new OutboundChannelDescriptor(
				siteId: (int) $r['site_id'],
				channelType: OutboundChannelDescriptor::TYPE_EMAIL_NOTIFICATION,
				pluginSlug: 'iikiti-forms',
				externalKey: 'notification_rule:'.$r['id'],
				name: (string) $r['name'],
				scope: (string) ($r['scope'] ?? 'local'),
				enabled: filter_var($r['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
				providerKey: 'smtp',
				targetSummary: sprintf('%d recipient(s)', is_array($recipients) ? count($recipients) : 0),
				adminUrl: '/forms',
				assignments: $assignments,
			);
		}

		$intAssignments = [];
		foreach ($this->connection->fetchAllAssociative(
			sprintf('SELECT rule_id, site_id, form_id, enabled FROM %s %s', $this->tableNames->resolve('form_integration_assignments'), $where),
			$params,
		) as $a) {
			$intAssignments[(int) $a['rule_id']][] = new OutboundChannelAssignmentDescriptor((int) $a['site_id'], 'form', (string) $a['form_id'], 'Form #'.$a['form_id'], '/forms/'.$a['form_id'], filter_var($a['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN));
		}

		$intRules = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, scope, owner_form_id, provider_key, name, enabled FROM %s %s', $this->tableNames->resolve('form_integration_rules'), $where),
			$params,
		);
		foreach ($intRules as $r) {
			$assignments = [];
			if ('local' === ($r['scope'] ?? 'local') && is_numeric($r['owner_form_id'] ?? null)) {
				$assignments[] = new OutboundChannelAssignmentDescriptor((int) $r['site_id'], 'form', (string) $r['owner_form_id'], 'Form #'.$r['owner_form_id'], '/forms/'.$r['owner_form_id']);
			} else {
				$assignments = $intAssignments[(int) $r['id']] ?? [];
			}
			$channels[] = new OutboundChannelDescriptor(
				siteId: (int) $r['site_id'],
				channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
				pluginSlug: 'iikiti-forms',
				externalKey: 'integration_rule:'.$r['id'],
				name: (string) $r['name'],
				scope: (string) ($r['scope'] ?? 'local'),
				enabled: filter_var($r['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
				providerKey: (string) $r['provider_key'],
				targetSummary: (string) $r['provider_key'],
				adminUrl: '/forms',
				assignments: $assignments,
			);
		}

		$webhookBindings = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, scope, form_id, webhook_subscription_id, enabled FROM %s %s', $this->tableNames->resolve('form_webhook_bindings'), $where),
			$params,
		);
		foreach ($webhookBindings as $b) {
			$assignments = [];
			if (is_numeric($b['form_id'] ?? null)) {
				$assignments[] = new OutboundChannelAssignmentDescriptor((int) $b['site_id'], 'form', (string) $b['form_id'], 'Form #'.$b['form_id'], '/forms/'.$b['form_id']);
			}
			$channels[] = new OutboundChannelDescriptor(
				siteId: (int) $b['site_id'],
				channelType: OutboundChannelDescriptor::TYPE_WEBHOOK,
				pluginSlug: 'iikiti-forms',
				externalKey: 'webhook_binding:'.$b['id'],
				name: 'Webhook Subscription #'.$b['webhook_subscription_id'],
				scope: (string) ($b['scope'] ?? 'form'),
				enabled: filter_var($b['enabled'] ?? true, FILTER_VALIDATE_BOOLEAN),
				providerKey: 'webhook',
				targetSummary: 'Subscription #'.$b['webhook_subscription_id'],
				adminUrl: '/forms',
				assignments: $assignments,
			);
		}

		$formRows = $this->connection->fetchAllAssociative(
			sprintf('SELECT id, site_id, title, slug, status, fields_schema FROM %s %s', $this->tableNames->resolve('form_definitions'), $where),
			$params,
		);
		foreach ($formRows as $f) {
			$schema = is_string($f['fields_schema'] ?? null) ? json_decode($f['fields_schema'], true) : (is_array($f['fields_schema'] ?? null) ? $f['fields_schema'] : []);
			if (!is_array($schema)) {
				continue;
			}
			foreach ($schema as $fieldDef) {
				if (!is_array($fieldDef) || ($fieldDef['type'] ?? null) !== 'payment') {
					continue;
				}
				$gatewayCode = is_string($fieldDef['gatewayCode'] ?? null) && '' !== trim($fieldDef['gatewayCode']) ?
					strtolower(trim($fieldDef['gatewayCode'])) :
					'stripe';
				$channels[] = new OutboundChannelDescriptor(
					siteId: (int) $f['site_id'],
					channelType: OutboundChannelDescriptor::TYPE_INTEGRATION,
					pluginSlug: 'iikiti-forms',
					externalKey: sprintf('form_payment:%d:%s', (int) $f['id'], $gatewayCode),
					name: sprintf('Form Payment (%s)', $gatewayCode),
					scope: 'local',
					enabled: 'active' === ($f['status'] ?? ''),
					providerKey: $gatewayCode,
					targetSummary: sprintf('Direct payment via %s', $gatewayCode),
					adminUrl: '/forms',
					assignments: [
						new OutboundChannelAssignmentDescriptor((int) $f['site_id'], 'form', (string) $f['id'], (string) ($f['title'] ?? 'Form #'.$f['id']), '/forms/'.$f['id']),
					],
				);
				break;
			}
		}

		return $channels;
	}
}
