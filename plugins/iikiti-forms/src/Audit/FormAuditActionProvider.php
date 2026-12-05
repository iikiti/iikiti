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
		];
	}
}
