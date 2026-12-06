<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Spam;

use iikiti\CMS\Forms\Spam\FormSpamContext;
use iikiti\CMS\Forms\Spam\FormSpamLayerDescriptorInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerInterface;
use iikiti\CMS\Forms\Spam\FormSpamLayerResult;

final readonly class ContentHeuristicSpamLayer implements FormSpamLayerInterface, FormSpamLayerDescriptorInterface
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
	public function getLabel(): string
	{
		return 'Content Heuristics & Phrases';
	}

	#[\Override]
	public function getDescription(): string
	{
		return 'Detects excessive links, curated common spam phrases, and custom blocked keywords.';
	}

	#[\Override]
	public function isRemote(): bool
	{
		return false;
	}

	#[\Override]
	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	#[\Override]
	public function isConfiguredForSite(int $siteId): bool
	{
		return true;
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

		$normalizedText = preg_replace('/\s+/u', ' ', mb_strtolower($flatText)) ?? mb_strtolower($flatText);
		$exceptions = $this->extractAllowedPhrases($context->formSpamConfig);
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

		if (false !== ($context->formSpamConfig['defaultPhrasesEnabled'] ?? true)) {
			$defaultScore = is_numeric($context->formSpamConfig['defaultPhraseScore'] ?? null) ? max(1, (int) $context->formSpamConfig['defaultPhraseScore']) : 50;
			foreach (DefaultSpamPhrases::PHRASES as $phrase) {
				if ($this->isExcepted($phrase, $exceptions)) {
					continue;
				}
				if (str_contains($normalizedText, $phrase)) {
					$score += $defaultScore;
					$reasons[] = 'common_spam_phrase';
					break;
				}
			}
		}

		if (false !== ($context->formSpamConfig['keywordCheckEnabled'] ?? true)) {
			$blocklist = is_array($context->formSpamConfig['blockedKeywords'] ?? null) ? $context->formSpamConfig['blockedKeywords'] : [];
			foreach ($blocklist as $kw) {
				if (!is_string($kw)) {
					continue;
				}
				$needle = preg_replace('/\s+/u', ' ', mb_strtolower(trim($kw))) ?? '';
				if ('' === $needle || $this->isExcepted($needle, $exceptions)) {
					continue;
				}
				if (str_contains($normalizedText, $needle)) {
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

	/**
	 * @param array<string,mixed> $config
	 *
	 * @return list<string>
	 */
	private function extractAllowedPhrases(array $config): array
	{
		$raw = [];
		if (is_array($config['allowedKeywords'] ?? null)) {
			$raw = array_merge($raw, $config['allowedKeywords']);
		}
		if (is_array($config['phraseExceptions'] ?? null)) {
			$raw = array_merge($raw, $config['phraseExceptions']);
		}

		$out = [];
		foreach ($raw as $item) {
			if (!is_string($item)) {
				continue;
			}
			$normalized = preg_replace('/\s+/u', ' ', mb_strtolower(trim($item))) ?? '';
			if ('' !== $normalized) {
				$out[] = $normalized;
			}
		}

		return array_values(array_unique($out));
	}

	/** @param list<string> $exceptions */
	private function isExcepted(string $phrase, array $exceptions): bool
	{
		return in_array($phrase, $exceptions, true);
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
