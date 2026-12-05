<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Webhook;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;

final readonly class FormWebhookEventProvider implements WebhookEventProviderInterface
{
	public const SUBMISSION_CREATED = 'form.submission.created';
	public const SUBMISSION_MARKED_SPAM = 'form.submission.marked_spam';
	public const SUBMISSION_STATUS_CHANGED = 'form.submission.status_changed';
	public const PARTIAL_ABANDONED = 'form.submission.partial_abandoned';

	#[\Override]
	public function getWebhookEvents(): array
	{
		return [
			new WebhookEventDescriptor(
				eventKey: self::SUBMISSION_CREATED,
				category: 'form',
				label: 'Form Submission Created',
				description: 'Fired when a clean form submission is accepted.',
				defaultEnabled: true,
			),
			new WebhookEventDescriptor(
				eventKey: self::SUBMISSION_MARKED_SPAM,
				category: 'form',
				label: 'Form Submission Marked Spam',
				description: 'Fired when a submission is flagged as spam (excluded from global * wildcard).',
				defaultEnabled: false,
			),
			new WebhookEventDescriptor(
				eventKey: self::SUBMISSION_STATUS_CHANGED,
				category: 'form',
				label: 'Form Submission Status Changed',
				description: 'Fired when an editor changes a submission status in the Inbox.',
				defaultEnabled: true,
			),
			new WebhookEventDescriptor(
				eventKey: self::PARTIAL_ABANDONED,
				category: 'form',
				label: 'Partial Form Abandoned',
				description: 'Fired by iikiti-forms-partial when an incomplete form with required fields times out (excluded from global * wildcard).',
				defaultEnabled: false,
			),
		];
	}
}
