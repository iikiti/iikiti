<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class FormAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'form_created',
			'form_updated',
			'form_deleted',
			'form_submission_status_changed',
			'form_submission_deleted',
			'form_submission_exported',
			'form_submission_anonymized',
			'form_notification_resent',
			'form_confirmation_created',
			'form_confirmation_deleted',
			'form_integration_resent',
			'form_package_exported',
			'form_package_imported',
			'form_submission_imported',
			'form_spam_settings_updated',
			'form_spam_identifier_added',
			'form_spam_identifier_removed',
			'form_revision_checkpoint',
			'form_revision_restored',
			'form_revisions_pruned',
			'form_lock_takeover',
			'form_editing_mode_updated',
		];
	}
}
