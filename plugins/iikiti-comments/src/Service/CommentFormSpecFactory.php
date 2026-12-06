<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Service;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Forms\Programmatic\FormSpec;

final readonly class CommentFormSpecFactory
{
	public function __construct(
		private CommentSettings $settings,
	) {
	}

	public function createForTarget(Site $site, int $targetId, ?User $user = null): FormSpec
	{
		$config = $this->settings->getForSite($site);
		$fields = [];

		if (null === $user) {
			$fields[] = [
				'name' => 'author_name',
				'type' => 'text',
				'label' => 'Name',
				'required' => true,
				'placeholder' => 'Your name',
			];
			$fields[] = [
				'name' => 'author_email',
				'type' => 'email',
				'label' => 'Email',
				'required' => true,
				'placeholder' => 'you@example.com',
			];
		}

		if (true === ($config['allowAuthorUrl'] ?? false)) {
			$fields[] = [
				'name' => 'author_url',
				'type' => 'url',
				'label' => 'Website (optional)',
				'required' => false,
				'placeholder' => 'https://example.com',
			];
		}

		$fields[] = [
			'name' => 'body',
			'type' => 'richtext',
			'label' => 'Comment',
			'required' => true,
			'rows' => 4,
			'placeholder' => 'Write a comment…',
		];

		$fields[] = [
			'name' => 'parent_id',
			'type' => 'hidden',
			'label' => 'Parent Comment',
			'required' => false,
		];

		return new FormSpec(
			siteId: (int) $site->getId(),
			slug: sprintf('comments-target-%d', $targetId),
			title: 'Post a Comment',
			fieldsSchema: $fields,
			spamConfig: $this->settings->toFormSpamConfig($config),
			ajaxEnabled: true,
			submitUrl: sprintf('/comments/target/%d/submit', $targetId),
			bootstrapUrl: sprintf('/api/comments/bootstrap/%d', $targetId),
		);
	}
}
