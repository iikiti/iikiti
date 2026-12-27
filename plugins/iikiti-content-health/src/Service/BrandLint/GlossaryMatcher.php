<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Entity\ContentHealthGlossaryTerm;

/**
 * Unicode-aware literal phrase matcher (always uses preg_quote, never raw user
 * regexes — completely immune to ReDoS).
 */
final readonly class GlossaryMatcher
{
	/**
	 * @param list<ContentTextSegment>        $segments
	 * @param list<ContentHealthGlossaryTerm> $terms
	 *
	 * @return list<BrandLintFinding>
	 */
	public function analyze(array $segments, array $terms): array
	{
		if ([] === $terms || [] === $segments) {
			return [];
		}

		$findings = [];
		foreach ($terms as $term) {
			if (!$term->isEnabled()) {
				continue;
			}
			$phrase = $term->getPhrase();
			if ('' === $phrase) {
				continue;
			}

			$quoted = preg_quote($phrase, '/');
			$boundaryStart = $term->isWholeWord() && 1 === preg_match('/^[\p{L}\p{N}_]/u', $phrase) ? '(?<![\p{L}\p{N}_])' : '';
			$boundaryEnd = $term->isWholeWord() && 1 === preg_match('/[\p{L}\p{N}_]$/u', $phrase) ? '(?![\p{L}\p{N}_])' : '';
			$flags = 'u';
			if (!$term->isCaseSensitive() && ContentHealthGlossaryTerm::RULE_CASE_SENSITIVE !== $term->getRuleType()) {
				$flags .= 'i';
			}
			$pattern = '/'.$boundaryStart.$quoted.$boundaryEnd.'/'.$flags;

			foreach ($segments as $segment) {
				if ('' === $segment->text) {
					continue;
				}
				if (ContentHealthGlossaryTerm::RULE_PREFERRED === $term->getRuleType()) {
					// Preferred terms are positive anchors (used in prompts & ALL-CAPS allowlist).
					continue;
				}

				$matchedSample = null;
				if (ContentHealthGlossaryTerm::RULE_CASE_SENSITIVE === $term->getRuleType()) {
					// For case_sensitive rule, flag occurrences whose casing differs from the canonical phrase.
					if (preg_match_all('/'.$boundaryStart.$quoted.$boundaryEnd.'/iu', $segment->text, $ciMatches) > 0) {
						foreach ($ciMatches[0] as $found) {
							if ($found !== $phrase) {
								$matchedSample = $found;
								break;
							}
						}
					}
					if (null === $matchedSample) {
						continue;
					}
				} else {
					if (preg_match_all($pattern, $segment->text, $matches) <= 0) {
						continue;
					}
					$matchedSample = $matches[0][0];
				}

				$replacement = $term->getPreferredReplacement();
				if (ContentHealthGlossaryTerm::RULE_CASE_SENSITIVE === $term->getRuleType()) {
					$replacement = $replacement ?? $phrase;
					$message = sprintf('Use exact casing "%s".', $phrase);
				} else {
					$message = null !== $replacement ?
						sprintf('Avoid "%s" — use "%s" instead.', $phrase, $replacement) :
						sprintf('Avoid non-approved term "%s".', $phrase);
				}
				if ('' !== $term->getRationale()) {
					$message .= ' '.$term->getRationale();
				}

				$termId = $term->getId() ?? 0;
				$findings[] = new BrandLintFinding(
					code: sprintf('glossary_%s_%d', $term->getCategory(), $termId),
					category: BrandLintFinding::CATEGORY_GLOSSARY,
					severity: $term->getSeverity(),
					message: $message,
					blockId: $segment->blockId,
					field: $segment->field,
					matchedText: $matchedSample,
					suggestion: $replacement,
					ruleId: $termId > 0 ? $termId : null,
					criterion: ucfirst($term->getCategory()),
				);
			}
		}

		return $findings;
	}
}
