<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;

final readonly class ContentHeuristicSpamLayer implements FormSpamLayerInterface
{
	#[\Override]
	public function getKey(): string
	{
		return 'content_heuristics';
	}

	#[\Override]
	public function getPriority(): int
	{
		return 40;
	}

	#[\Override]
	public function evaluate(FormSpamContext $context): FormSpamLayerResult
	{
		if (false === ($context->formSpamConfig['contentHeuristicsEnabled'] ?? true)) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$flatText = $this->flattenValues($context->normalizedPayload);
		if ('' === $flatText) {
			return FormSpamLayerResult::pass($this->getKey());
		}

		$score = 0;
		$reasons = [];

		if (false !== ($context->formSpamConfig['linkCheckEnabled'] ?? true)) {
			$maxLinks = is_numeric($context->formSpamConfig['maxLinks'] ?? null) ? (int) $context->formSpamConfig['maxLinks'] : 3;
			$linkCount = (int) preg_match_all('~https?://[^\s]+~i', $flatText);
			if ($linkCount > $maxLinks) {
				$score += 35;
				$reasons[] = sprintf('excessive_links(%d)', $linkCount);
			}
		}

		if (false !== ($context->formSpamConfig['keywordCheckEnabled'] ?? true)) {
			$blocklist = is_array($context->formSpamConfig['blockedKeywords'] ?? null) ? $context->formSpamConfig['blockedKeywords'] : [];
			$lower = mb_strtolower($flatText);
			foreach ($blocklist as $kw) {
				if (is_string($kw) && '' !== trim($kw) && str_contains($lower, mb_strtolower(trim($kw)))) {
					$score += 50;
					$reasons[] = 'blocked_keyword';
					break;
				}
			}
		}

		if ($score > 0) {
			return new FormSpamLayerResult(
				layer: $this->getKey(),
				action: FormSpamLayerResult::ACTION_FLAG_SPAM,
				score: $score,
				code: 'content_heuristic',
				detail: implode(', ', $reasons),
				firewallStrikeWeight: $score >= 50 ? 1 : 0,
			);
		}

		return FormSpamLayerResult::pass($this->getKey());
	}

	/** @param array<mixed> $data */
	private function flattenValues(array $data): string
	{
		$parts = [];
		foreach ($data as $val) {
			if (is_string($val)) {
				$parts[] = $val;
			} elseif (is_array($val)) {
				$parts[] = $this->flattenValues($val);
			}
		}

		return implode(' ', $parts);
	}
}
