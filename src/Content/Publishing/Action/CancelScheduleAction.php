<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing\Action;

final readonly class CancelScheduleAction extends AbstractContentPublishingAction
{
	#[\Override]
	public function getKey(): string
	{
		return 'core.content_publishing.cancel_schedule';
	}
}
