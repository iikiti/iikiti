<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\BlockType;

use iikiti\CMS\Web\BlockEditor\BlockType\BlockType;
use iikiti\CMS\Web\BlockEditor\BlockType\BlockTypeInterface;
use iikiti\Extension\Comments\CommentsBundle;

final readonly class CommentBlockTypeProvider implements BlockTypeInterface
{
	#[\Override]
	public function getBlockTypes(): array
	{
		return [
			new BlockType(
				type: 'comment_section',
				label: 'Comment Section',
				category: 'interactive',
				contentFields: [],
				styleFields: [],
				renderTemplate: '@Comments/blocks/comment_section.twig',
				source: CommentsBundle::PLUGIN_SLUG,
				wrapperTag: 'section',
			),
		];
	}
}
