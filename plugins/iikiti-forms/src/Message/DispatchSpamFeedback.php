<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Message;

final readonly class DispatchSpamFeedback
{
	public const TYPE_SPAM = 'spam';
	public const TYPE_HAM = 'ham';

	/**
	 * @param 'spam'|'ham' $feedbackType
	 */
	public function __construct(
		public int $siteId,
		public int $submissionId,
		public string $feedbackType,
	) {
	}
}
