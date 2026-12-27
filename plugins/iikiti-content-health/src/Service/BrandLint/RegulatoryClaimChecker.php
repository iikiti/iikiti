<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Entity\ContentHealthRegulatoryRule;

/**
 * Evaluates prohibited claims and required legal/regulatory disclaimers using
 * literal Unicode-safe matching (no raw regexes).
 */
final readonly class RegulatoryClaimChecker
{
	/**
	 * @param list<ContentTextSegment>          $segments
	 * @param list<ContentHealthRegulatoryRule> $rules
	 *
	 * @return list<BrandLintFinding>
	 */
	public function analyze(
		array $segments,
		array $rules,
		string $contentType = 'page',
		?string $path = null,
		string $locale = '',
	): array {
		if ([] === $rules || [] === $segments) {
			return [];
		}

		$normalizedType = strtolower(trim($contentType));
		$normalizedPath = null !== $path && '' !== trim($path) ? '/'.ltrim(trim($path), '/') : null;
		$fullDocumentLower = mb_strtolower(
			implode("\n", array_map(static fn (ContentTextSegment $s): string => $s->text, $segments)),
			'UTF-8',
		);

		$findings = [];
		foreach ($rules as $rule) {
			if (!$this->ruleApplies($rule, $normalizedType, $normalizedPath, $locale)) {
				continue;
			}

			$ruleId = $rule->getId() ?? 0;

			if (ContentHealthRegulatoryRule::KIND_PROHIBITED_CLAIM === $rule->getRuleKind()) {
				foreach ($rule->getTriggerPhrases() as $phrase) {
					$trimmedPhrase = trim($phrase);
					if ('' === $trimmedPhrase) {
						continue;
					}
					$pattern = $this->buildLiteralPattern($trimmedPhrase);
					foreach ($segments as $segment) {
						if ('' === $segment->text) {
							continue;
						}
						if (1 === preg_match($pattern, $segment->text, $match)) {
							$message = sprintf('Prohibited claim detected (%s): "%s".', $rule->getName(), $trimmedPhrase);
							if ('' !== $rule->getRationale()) {
								$message .= ' '.$rule->getRationale();
							}
							$findings[] = new BrandLintFinding(
								code: sprintf('reg_prohibited_%d', $ruleId),
								category: BrandLintFinding::CATEGORY_REGULATORY,
								severity: $rule->getSeverity(),
								message: $message,
								blockId: $segment->blockId,
								field: $segment->field,
								matchedText: $match[0],
								ruleId: $ruleId > 0 ? $ruleId : null,
								criterion: $rule->getName(),
							);
						}
					}
				}
			} elseif (ContentHealthRegulatoryRule::KIND_REQUIRED_DISCLAIMER === $rule->getRuleKind()) {
				$triggers = array_values(array_filter(array_map('trim', $rule->getTriggerPhrases()), static fn (string $t): bool => '' !== $t));
				$triggered = [] === $triggers;
				if (!$triggered) {
					foreach ($triggers as $trigger) {
						if (1 === preg_match($this->buildLiteralPattern($trigger), $fullDocumentLower)) {
							$triggered = true;
							break;
						}
					}
				}
				if (!$triggered) {
					continue;
				}

				$matchPhrases = $rule->getDisclaimerMatchPhrases();
				if ([] === $matchPhrases && null !== $rule->getRequiredDisclaimerText()) {
					$matchPhrases = [$rule->getRequiredDisclaimerText()];
				}

				$found = false;
				foreach ($matchPhrases as $candidate) {
					$needle = mb_strtolower(trim($candidate), 'UTF-8');
					if ('' !== $needle && str_contains($fullDocumentLower, $needle)) {
						$found = true;
						break;
					}
				}

				if (!$found) {
					$disclaimerText = $rule->getRequiredDisclaimerText() ?? '';
					$message = sprintf('Missing required disclaimer: %s.', $rule->getName());
					if ('' !== $rule->getRationale()) {
						$message .= ' '.$rule->getRationale();
					}
					$findings[] = new BrandLintFinding(
						code: sprintf('reg_disclaimer_missing_%d', $ruleId),
						category: BrandLintFinding::CATEGORY_REGULATORY,
						severity: $rule->getSeverity(),
						message: $message,
						blockId: null,
						field: 'document',
						suggestion: '' !== $disclaimerText ? $disclaimerText : null,
						ruleId: $ruleId > 0 ? $ruleId : null,
						criterion: $rule->getName(),
					);
				}
			}
		}

		return $findings;
	}

	private function ruleApplies(
		ContentHealthRegulatoryRule $rule,
		string $contentType,
		?string $path,
		string $locale,
	): bool {
		if (!$rule->isEnabled()) {
			return false;
		}
		if ('' !== $rule->getLocale() && $rule->getLocale() !== $locale) {
			return false;
		}
		if ('*' !== $rule->getContentType() && $rule->getContentType() !== $contentType) {
			return false;
		}
		$prefix = $rule->getPathPrefix();
		if (null !== $prefix) {
			$trimmedPrefix = rtrim($prefix, '/');
			if (null === $path || ($path !== $prefix && $path !== $trimmedPrefix && !str_starts_with($path, $trimmedPrefix.'/'))) {
				return false;
			}
		}

		return true;
	}

	private function buildLiteralPattern(string $phrase): string
	{
		$trimmed = trim($phrase);
		$quoted = preg_quote($trimmed, '/');
		$start = 1 === preg_match('/^[\p{L}\p{N}_]/u', $trimmed) ? '(?<![\p{L}\p{N}_])' : '';
		$end = 1 === preg_match('/[\p{L}\p{N}_]$/u', $trimmed) ? '(?![\p{L}\p{N}_])' : '';

		return '/'.$start.$quoted.$end.'/iu';
	}
}
