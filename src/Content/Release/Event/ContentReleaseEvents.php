<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release\Event;

final class ContentReleaseEvents
{
	public const PUBLISHED = 'iikiti.content_release.published';
	public const ROLLED_BACK = 'iikiti.content_release.rolled_back';
}
