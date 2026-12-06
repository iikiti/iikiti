<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class CommentAuditActionProvider implements AuditActionProviderInterface
{
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'comment_created',
			'comment_approved',
			'comment_rejected',
			'comment_marked_spam',
			'comment_restored',
			'comment_edited',
			'comment_deleted',
			'comment_bulk_moderated',
			'comment_settings_updated',
			'comment_notif_rule_saved',
			'comment_notif_rule_deleted',
			'comment_integ_rule_saved',
			'comment_integ_rule_deleted',
		];
	}
}
