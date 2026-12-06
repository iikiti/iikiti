<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Entity;

use iikiti\CMS\Plugin\DbObjectSubtypeProviderInterface;

final readonly class CommentDbObjectSubtypeProvider implements DbObjectSubtypeProviderInterface
{
	#[\Override]
	public function getDbObjectSubtypes(): array
	{
		return [
			'comment' => Comment::class,
		];
	}
}
