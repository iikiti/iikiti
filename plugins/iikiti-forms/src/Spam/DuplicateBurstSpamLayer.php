<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Repository\FormSubmissionRepository;

final readonly class DuplicateBurstSpamLayer implements FormSpamLayerInterface
{
	public function __construct(
		private FormSubmissionRepository $submissions,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'duplicate_burst';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 80;
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (false === ($context->formSpamConfig['duplicateCheckEnabled'] ?? true) || null === $context->contentHash || '' === $context->contentHash) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$window = is_numeric($context->formSpamConfig['duplicateWindowSeconds'] ?? null) ? (int) $context->formSpamConfig['duplicateWindowSeconds'] : 600;
		$count = $this->submissions->countRecentByContentHash($context->siteId, $context->contentHash, $window);
		if ($count > 0) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_FLAG_SPAM,
				score: 40,
				code: 'duplicate_submission',
				detail: sprintf('Matched %d identical submission(s) within %ds.', $count, $window),
				firewallStrikeWeight: 1,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}
}
