<?php

declare(strict_types=1);

namespace iikiti\Extension\PrivacyDsar\Settings;

use iikiti\CMS\Settings\Schema\SettingsField;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsSchemaProviderInterface;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\Extension\PrivacyDsar\Service\PrivacyDsarSettings;

final readonly class PrivacyDsarSettingsSchemaProvider implements SettingsSchemaProviderInterface
{
	#[\Override]
	public function getSettingsSchemas(): iterable
	{
		return [
			new SettingsSchema(
				namespace: PrivacyDsarSettings::NAMESPACE,
				label: 'Privacy DSAR & Retention',
				scopes: [SettingsScope::Application, SettingsScope::Site],
				fields: [
					new SettingsField(key: 'defaultErasureStrategy', type: 'select', label: 'Default Erasure Strategy', default: 'anonymize', options: [
						['value' => 'anonymize', 'label' => 'Anonymize in place (recommended)'],
						['value' => 'delete', 'label' => 'Hard delete where allowed'],
					], order: 10),
					new SettingsField(key: 'requireApprovalForErasure', type: 'bool', label: 'Require Admin Approval Before Erasure', default: true, order: 20),
					new SettingsField(key: 'publicIntakeEnabled', type: 'bool', label: 'Enable Public Email-Verified DSAR Intake', default: false, order: 30),
					new SettingsField(key: 'selfServiceEnabled', type: 'bool', label: 'Enable Authenticated User Self-Service DSAR', default: true, order: 40),
					new SettingsField(key: 'slaDays', type: 'int', label: 'Statutory DSAR SLA (Days)', default: 30, min: 1, max: 90, order: 50),
					new SettingsField(key: 'exportTtlDays', type: 'int', label: 'Admin/Self-Service Export Expiry (Days)', default: 7, min: 1, max: 30, order: 60),
					new SettingsField(key: 'publicExportTtlHours', type: 'int', label: 'Public Export Download Expiry (Hours)', default: 48, min: 1, max: 168, order: 65),
					new SettingsField(key: 'maxExportDownloads', type: 'int', label: 'Max Admin/Self-Service Export Downloads', default: 5, min: 1, max: 20, order: 70),
					new SettingsField(key: 'publicMaxExportDownloads', type: 'int', label: 'Max Public Export Downloads', default: 2, min: 1, max: 5, order: 75),
					new SettingsField(key: 'includeAttachmentsInExport', type: 'bool', label: 'Include Form Attachments in Export ZIP', default: true, order: 80),
					new SettingsField(key: 'maxExportZipBytes', type: 'int', label: 'Max Export ZIP Size (Bytes)', default: 104857600, min: 1048576, max: 268435456, order: 85),
					new SettingsField(key: 'verificationTtlHours', type: 'int', label: 'Public Verification Token TTL (Hours)', default: 24, min: 1, max: 72, order: 90),
					new SettingsField(key: 'scrubRequestEmailAfterDays', type: 'int', label: 'Scrub Encrypted Subject Email After Completion (Days)', default: 30, min: 0, max: 365, order: 95),
					new SettingsField(key: 'autoRetentionScheduleEnabled', type: 'bool', label: 'Enable Daily Automated Retention Pruning', default: false, order: 100),
				],
				pluginSlug: PrivacyDsarSettings::PLUGIN_SLUG,
				description: 'GDPR / Privacy DSAR workflow, public intake, export expiry, and automated retention schedule settings.',
			),
		];
	}
}
