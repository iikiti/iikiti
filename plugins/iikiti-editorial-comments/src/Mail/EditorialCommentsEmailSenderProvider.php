<?php

declare(strict_types=1);

namespace iikiti\Extension\EditorialComments\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;
use iikiti\Extension\EditorialComments\EditorialCommentsBundle;

final class EditorialCommentsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string MENTION = 'editorial_comments.mention';
	public const string REPLY = 'editorial_comments.reply';

	#[\Override]
	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::MENTION,
				label: 'Editorial Review Mention',
				ownerPlugin: EditorialCommentsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'authorName' => ['type' => 'string', 'label' => 'Author Name', 'required' => true],
					'excerpt' => ['type' => 'string', 'label' => 'Comment Excerpt', 'required' => true],
					'anchorLabel' => ['type' => 'string', 'label' => 'Block Label', 'required' => false],
					'reviewUrl' => ['type' => 'string', 'label' => 'Editor Link', 'required' => false],
				],
				defaultSubject: '{{ authorName }} mentioned you in an editorial review comment',
				defaultTextTemplate: 'mail/editorial_comments/mention.txt.twig',
				sampleContext: [
					'authorName' => 'Alice Editor',
					'excerpt' => 'Can you verify this statistic before we publish?',
					'anchorLabel' => 'Heading: Quarterly Highlights',
					'reviewUrl' => 'https://example.com/page?edit=1&panel=editorial-comments',
				],
			),
			new EmailSenderDescriptor(
				key: self::REPLY,
				label: 'Editorial Review Reply',
				ownerPlugin: EditorialCommentsBundle::PLUGIN_SLUG,
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'authorName' => ['type' => 'string', 'label' => 'Author Name', 'required' => true],
					'excerpt' => ['type' => 'string', 'label' => 'Reply Excerpt', 'required' => true],
					'anchorLabel' => ['type' => 'string', 'label' => 'Block Label', 'required' => false],
					'reviewUrl' => ['type' => 'string', 'label' => 'Editor Link', 'required' => false],
				],
				defaultSubject: '{{ authorName }} replied to an editorial review thread',
				defaultTextTemplate: 'mail/editorial_comments/reply.txt.twig',
				sampleContext: [
					'authorName' => 'Bob Reviewer',
					'excerpt' => 'Updated the number from the Q4 report.',
					'anchorLabel' => 'Heading: Quarterly Highlights',
					'reviewUrl' => 'https://example.com/page?edit=1&panel=editorial-comments',
				],
			),
		];
	}
}
