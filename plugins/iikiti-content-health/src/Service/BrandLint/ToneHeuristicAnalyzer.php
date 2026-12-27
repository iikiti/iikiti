<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service\BrandLint;

use iikiti\CMS\Content\Compliance\ContentTextSegment;
use iikiti\Extension\ContentHealth\Dto\BrandLintFinding;
use iikiti\Extension\ContentHealth\Entity\ContentHealthStyleGuide;

/**
 * Deterministic inline tone & readability heuristics (zero LLM cost, full
 * intranet compatibility).
 */
final readonly class ToneHeuristicAnalyzer
{
	private const PASSIVE_PATTERN = '/\b(?:am|is|are|was|were|be|been|being)\s+(?:\w+ed|built|done|made|seen|taken|given|found|known|written|chosen|shown|kept|held|sent|paid|sold|told|left|brought|caught|taught|thought)\b/i';

	/**
	 * @param list<ContentTextSegment> $segments
	 * @param list<string>             $allowedAcronyms
	 *
	 * @return list<BrandLintFinding>
	 */
	public function analyze(array $segments, ?ContentHealthStyleGuide $guide, array $allowedAcronyms = []): array
	{
		if (null === $guide || !$guide->isEnabled() || [] === $segments) {
			return [];
		}

		$findings = [];
		$acronymSet = [];
		foreach ($allowedAcronyms as $acronym) {
			$acronymSet[strtoupper(trim($acronym))] = true;
		}

		$totalWords = 0;
		$totalSentences = 0;
		$totalSyllables = 0;
		$totalExclamations = 0;
		$totalPassiveMatches = 0;

		foreach ($segments as $segment) {
			$text = trim($segment->text);
			if ('' === $text) {
				continue;
			}

			$words = $this->extractWords($text);
			$wordCount = count($words);
			$totalWords += $wordCount;
			$totalExclamations += substr_count($text, '!');

			foreach ($words as $w) {
				$totalSyllables += $this->countSyllables($w);
			}

			$sentences = $this->splitSentences($text);
			$totalSentences += count($sentences);

			if (null !== $guide->getMaxSentenceWords()) {
				$maxWords = $guide->getMaxSentenceWords();
				foreach ($sentences as $sentence) {
					$sw = count($this->extractWords($sentence));
					if ($sw > $maxWords) {
						$findings[] = new BrandLintFinding(
							code: 'tone_long_sentence',
							category: BrandLintFinding::CATEGORY_TONE,
							severity: BrandLintFinding::SEVERITY_WARNING,
							message: sprintf('Sentence has %d words (target max: %d). Consider splitting for clarity.', $sw, $maxWords),
							blockId: $segment->blockId,
							field: $segment->field,
							criterion: 'Sentence Length',
						);
					}
				}
			}

			if ($guide->isDisallowAllCaps()) {
				if (preg_match_all('/\b[A-Z]{4,}\b/', $text, $capsMatches) > 0) {
					foreach ($capsMatches[0] as $capsWord) {
						if (isset($acronymSet[$capsWord])) {
							continue;
						}
						$findings[] = new BrandLintFinding(
							code: 'tone_all_caps',
							category: BrandLintFinding::CATEGORY_TONE,
							severity: BrandLintFinding::SEVERITY_WARNING,
							message: sprintf('Avoid ALL-CAPS emphasis ("%s").', $capsWord),
							blockId: $segment->blockId,
							field: $segment->field,
							matchedText: $capsWord,
							suggestion: ucfirst(strtolower($capsWord)),
							criterion: 'Formatting',
						);
						break;
					}
				}
			}

			$passiveCount = preg_match_all(self::PASSIVE_PATTERN, $text);
			if (is_int($passiveCount)) {
				$totalPassiveMatches += $passiveCount;
			}
		}

		// Document-level Flesch-Kincaid Grade Level check
		$targetGrade = $guide->getReadingLevelTarget();
		if (null !== $targetGrade && $totalWords >= 30 && $totalSentences > 0) {
			$fkGrade = 0.39 * ($totalWords / $totalSentences) + 11.8 * ($totalSyllables / $totalWords) - 15.59;
			if ($fkGrade > $targetGrade + 2.0) {
				$findings[] = new BrandLintFinding(
					code: 'tone_reading_level',
					category: BrandLintFinding::CATEGORY_TONE,
					severity: BrandLintFinding::SEVERITY_WARNING,
					message: sprintf('Estimated reading level is Grade %.1f (target: Grade %d). Simplify vocabulary or shorten sentences.', $fkGrade, $targetGrade),
					blockId: null,
					field: 'document',
					criterion: 'Readability',
				);
			}
		}

		// Document-level exclamation density
		$maxExcl = $guide->getMaxExclamationPer100Words();
		if (null !== $maxExcl && $totalWords >= 20) {
			$density = ($totalExclamations / $totalWords) * 100;
			if ($density > $maxExcl) {
				$findings[] = new BrandLintFinding(
					code: 'tone_exclamation_density',
					category: BrandLintFinding::CATEGORY_TONE,
					severity: BrandLintFinding::SEVERITY_WARNING,
					message: sprintf('Exclamation density is %.1f per 100 words (target max: %d).', $density, $maxExcl),
					blockId: null,
					field: 'document',
					criterion: 'Punctuation',
				);
			}
		}

		// Document-level passive voice ratio
		$maxPassivePct = $guide->getPassiveVoiceMaxPct();
		if (null !== $maxPassivePct && $totalSentences >= 3) {
			$pct = ($totalPassiveMatches / $totalSentences) * 100;
			if ($pct > $maxPassivePct) {
				$findings[] = new BrandLintFinding(
					code: 'tone_passive_voice',
					category: BrandLintFinding::CATEGORY_TONE,
					severity: BrandLintFinding::SEVERITY_WARNING,
					message: sprintf('Passive-voice ratio is approximately %.0f%% (target max: %d%%). Prefer active voice.', $pct, $maxPassivePct),
					blockId: null,
					field: 'document',
					criterion: 'Active Voice',
				);
			}
		}

		return $findings;
	}

	/**
	 * @return list<string>
	 */
	private function extractWords(string $text): array
	{
		if (preg_match_all('/[\p{L}\p{N}\']+/u', $text, $matches) > 0) {
			return $matches[0];
		}

		return [];
	}

	/**
	 * @return list<string>
	 */
	private function splitSentences(string $text): array
	{
		$parts = preg_split('/(?<=[.!?])\s+/u', trim($text));
		if (!is_array($parts)) {
			return [];
		}

		return array_values(array_filter(array_map('trim', $parts), static fn (string $s): bool => '' !== $s));
	}

	private function countSyllables(string $word): int
	{
		$clean = strtolower(preg_replace('/[^a-z]/i', '', $word) ?? '');
		if ('' === $clean) {
			return 0;
		}
		if (strlen($clean) <= 3) {
			return 1;
		}
		$clean = (string) preg_replace('/(?:[^laeiouy]es|ed|[^laeiouy]e)$/', '', $clean);
		$clean = (string) preg_replace('/^y/', '', $clean);
		$count = preg_match_all('/[aeiouy]{1,2}/', $clean);

		return max(1, is_int($count) ? $count : 1);
	}
}
