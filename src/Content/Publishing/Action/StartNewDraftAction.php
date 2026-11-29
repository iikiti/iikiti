<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Action;

final readonly class StartNewDraftAction extends AbstractContentPublishingAction
{
	#[\Override]
	public function getKey(): string
	{
		return 'core.content_publishing.start_new_draft';
	}
}
