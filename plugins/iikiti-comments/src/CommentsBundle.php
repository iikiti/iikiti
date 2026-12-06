<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments;

use iikiti\CMS\Enum\UserRoleEnum;
use iikiti\CMS\Plugin\PluginBundle;

final class CommentsBundle extends PluginBundle
{
	public const PLUGIN_SLUG = 'iikiti-comments';
	public const ROLE_COMMENT_MODERATOR = 'ROLE_COMMENT_MODERATOR';

	#[\Override]
	public function boot(): void
	{
		parent::boot();

		if (null === UserRoleEnum::tryFrom(self::ROLE_COMMENT_MODERATOR)) {
			UserRoleEnum::register('Comment Moderator', self::ROLE_COMMENT_MODERATOR);
		}
	}
}
