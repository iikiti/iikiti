<?php

declare(strict_types=1);

namespace iikiti\Extension\Comments\Mail;

use iikiti\CMS\Mail\EmailCategory;
use iikiti\CMS\Mail\EmailSenderDescriptor;
use iikiti\CMS\Mail\EmailSenderProviderInterface;

final class CommentsEmailSenderProvider implements EmailSenderProviderInterface
{
	public const string NOTIFICATION = 'comments.notification';

	public function getEmailSenders(): array
	{
		return [
			new EmailSenderDescriptor(
				key: self::NOTIFICATION,
				label: 'Comment Notification',
				ownerPlugin: 'iikiti-comments',
				category: EmailCategory::Transactional,
				critical: false,
				variables: [
					'subject' => ['type' => 'string', 'label' => 'Subject', 'required' => true],
					'bodyText' => ['type' => 'string', 'label' => 'Message Body', 'required' => true],
				],
				defaultSubject: '{{ subject }}',
				defaultTextTemplate: 'mail/comments/notification.txt.twig',
				sampleContext: [
					'subject' => 'New comment awaiting moderation',
					'bodyText' => 'A new comment was posted on your article.',
				],
			),
		];
	}
}
