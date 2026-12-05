<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Subscribable lifecycle event dispatched across all form submission, partial,
 * webhook, notification, integration, and object-mapping stages (before & after).
 */
final class FormSubmissionEvent extends Event
{
	public const PARTIAL_SUBMISSION_BEFORE = 'iikiti.forms.partial_submission.before';
	public const PARTIAL_SUBMISSION_AFTER = 'iikiti.forms.partial_submission.after';
	public const PARTIAL_ABANDONMENT_BEFORE = 'iikiti.forms.partial_abandonment.before';
	public const PARTIAL_ABANDONMENT_AFTER = 'iikiti.forms.partial_abandonment.after';

	public const SUBMISSION_BEFORE = 'iikiti.forms.submission.before';
	public const SUBMISSION_SUCCEEDED_AFTER = 'iikiti.forms.submission.succeeded.after';
	public const SUBMISSION_FAILED_BEFORE = 'iikiti.forms.submission.failed.before';
	public const SUBMISSION_FAILED_AFTER = 'iikiti.forms.submission.failed.after';

	public const WEBHOOK_BEFORE = 'iikiti.forms.webhook.before';
	public const WEBHOOK_AFTER = 'iikiti.forms.webhook.after';

	public const NOTIFICATION_BEFORE = 'iikiti.forms.notification.before';
	public const NOTIFICATION_AFTER = 'iikiti.forms.notification.after';

	public const INTEGRATION_BEFORE = 'iikiti.forms.integration.before';
	public const INTEGRATION_AFTER = 'iikiti.forms.integration.after';

	public const OBJECT_MAPPED_BEFORE = 'iikiti.forms.object_mapped.before';
	public const OBJECT_MAPPED_AFTER = 'iikiti.forms.object_mapped.after';

	private bool $cancelled = false;
	private ?string $rejectionReason = null;
	private int $rejectionStatus = 422;

	/**
	 * @param array<string,mixed> $payload
	 * @param array<string,mixed> $context
	 */
	public function __construct(
		public readonly int $siteId,
		public readonly int $formId,
		public readonly string $formSlug,
		public array $payload = [],
		public array $context = [],
		public readonly ?int $submissionId = null,
	) {
	}

	public function cancel(?string $reason = null, int $httpStatus = 422): void
	{
		$this->cancelled = true;
		$this->rejectionReason = $reason;
		$this->rejectionStatus = $httpStatus;
		$this->stopPropagation();
	}

	public function isCancelled(): bool
	{
		return $this->cancelled;
	}

	public function getRejectionReason(): ?string
	{
		return $this->rejectionReason;
	}

	public function getRejectionStatus(): int
	{
		return $this->rejectionStatus;
	}
}
