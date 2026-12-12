<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final readonly class DesignTokensAuditActionProvider implements AuditActionProviderInterface
{
	/**
	 * @return list<string>
	 */
	#[\Override]
	public function getAuditActions(): array
	{
		return [
			'design_tokens_updated',
			'design_tokens_deleted',
			'design_tokens_imported',
			'design_tokens_exported',
			'design_tokens_recompiled',
		];
	}
}
