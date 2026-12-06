<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Programmatic;

use iikiti\CMS\Forms\Spam\FormSpamLayerResult;

/**
 * Outcome of validating and spam-screening a programmatic form submission.
 */
final readonly class FormScreenResult
{
	/**
	 * @param array<string, mixed>        $normalizedPayload
	 * @param array<string, list<string>> $validationErrors
	 * @param 'pass'|'flag_spam'|'reject' $spamDecision
	 * @param list<array<string, mixed>>  $spamSignals
	 */
	public function __construct(
		public bool $valid,
		public array $normalizedPayload,
		public array $validationErrors,
		public string $searchText,
		public string $spamDecision,
		public int $spamScore,
		public array $spamSignals,
		public bool $silentReject = false,
		public int $httpStatus = 200,
		public string $rejectionMessage = '',
	) {
	}

	public function isRejected(): bool
	{
		return FormSpamLayerResult::ACTION_REJECT === $this->spamDecision;
	}

	public function isFlaggedSpam(): bool
	{
		return FormSpamLayerResult::ACTION_FLAG_SPAM === $this->spamDecision;
	}
}
