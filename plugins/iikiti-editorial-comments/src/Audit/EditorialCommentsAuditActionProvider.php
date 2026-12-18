<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class EditorialCommentsAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'editorial_comment_created',
			'editorial_comment_edited',
			'editorial_comment_deleted',
			'editorial_thread_resolved',
			'editorial_thread_reopened',
		];
	}
}
