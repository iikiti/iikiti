<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;
use iikiti\Extension\Forms\Service\FormSubmissionTokenService;

final readonly class SignedTimeTrapSpamLayer implements FormSpamLayerInterface
{
	public function __construct(
		private FormSubmissionTokenService $tokens,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'signed_time_trap';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 95;
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (false === ($context->formSpamConfig['timeTrapEnabled'] ?? true)) {
			return FormSpamLayerResult::pass($this->getKey());
		}
		$rawToken = trim($context->rawSubmissionToken ?? '');
		if ('' === $rawToken) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 60,
				code: 'missing_submission_token',
				detail: 'Missing or expired form session token. Please reload and try again.',
				firewallStrikeWeight: 1,
				httpStatus: 400,
			);
		}

		$claims = $this->tokens->verifyToken($context->siteId, $context->formSlug, $rawToken, 'submit', consumeReplay: true);
		if (null === $claims) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_REJECT,
				score: 80,
				code: 'invalid_or_replayed_token',
				detail: 'Invalid, expired, or already-used submission token.',
				firewallStrikeWeight: 2,
				httpStatus: 400,
			);
		}

		$minSeconds = is_numeric($context->formSpamConfig['minSubmitSeconds'] ?? null) ? (int) $context->formSpamConfig['minSubmitSeconds'] : 2;
		$elapsed = time() - (int) ($claims['iat'] ?? 0);
		if ($minSeconds > 0 && $elapsed < $minSeconds) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_FLAG_SPAM,
				score: 50,
				code: 'submitted_too_fast',
				detail: sprintf('Submitted in %ds (minimum %ds).', $elapsed, $minSeconds),
				firewallStrikeWeight: 1,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}
}
