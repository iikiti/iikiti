<?php

declare(strict_types=1);

namespace iikiti\Extension\Feeds\Audit;

use iikiti\CMS\Audit\AuditActionProviderInterface;

final class FeedsAuditActionProvider implements AuditActionProviderInterface
{
	public function getAuditActions(): array
	{
		return [
			'feed_created',
			'feed_updated',
			'feed_deleted',
			'podcast_created',
			'podcast_updated',
			'podcast_deleted',
		];
	}
}
