<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\Service;

use iikiti\Extension\ContentOptimization\StructuredData\Vocabulary\SchemaPropertyValidator;

/**
 * Deterministic SEO Analyzer evaluating metadata, schema/property formatting,
 * primary & secondary keyword focusing, keyword cannibalization, and HTML
 * content structure.
 */
final readonly class SeoAnalyzerService
{
	public function __construct(
		private SchemaPropertyValidator $schemaValidator,
	) {
	}

	/**
	 * @param array{
	 *     title?: string,
	 *     seoTitle?: string,
	 *     description?: string,
	 *     path?: string,
	 *     canonicalUrl?: string,
	 *     ogImage?: string,
	 *     ogImageAlt?: string,
	 *     schemaType?: string,
	 *     schemaProperties?: array<string, mixed>,
	 *     htmlContent?: string,
	 *     focusKeyword?: string,
	 *     secondaryKeywords?: list<string>,
	 *     internalLinkCount?: int,
	 *     externalLinkCount?: int,
	 *     cannibalizingObjectIds?: list<int>
	 * } $input
	 *
	 * @return array{
	 *     score: int,
	 *     summary: array{errors:int,warnings:int,passed:int},
	 *     checks: list<array{id:string,severity:string,category:string,message:string,hint:string}>
	 * }
	 */
	public function analyze(array $input): array
	{
		$checks = [];
		$seoTitle = trim($input['seoTitle'] ?? ($input['title'] ?? ''));
		$description = trim($input['description'] ?? '');
		$path = strtolower(trim($input['path'] ?? ''));
		$html = $input['htmlContent'] ?? '';
		$focusKw = trim($input['focusKeyword'] ?? '');
		$secondaryKws = array_slice(array_values(array_filter(array_map('trim', $input['secondaryKeywords'] ?? []), static fn (string $k): bool => '' !== $k)), 0, 10);

		// 1. SEO Title checks
		$titleLen = mb_strlen($seoTitle);
		if (0 === $titleLen) {
			$checks[] = $this->check('title_missing', 'error', 'metadata', 'SEO title is missing.', 'Add a descriptive title (30–60 characters).');
		} elseif ($titleLen < 30 || $titleLen > 60) {
			$checks[] = $this->check('title_length', 'warning', 'metadata', sprintf('SEO title length is %d characters (recommended 30–60).', $titleLen), 'Adjust title length to avoid truncation in search results.');
		} else {
			$checks[] = $this->check('title_ok', 'pass', 'metadata', 'SEO title length is optimal.', '');
		}

		// 2. Meta Description checks
		$descLen = mb_strlen($description);
		if (0 === $descLen) {
			$checks[] = $this->check('description_missing', 'warning', 'metadata', 'Meta description is missing.', 'Add a compelling meta description (70–160 characters).');
		} elseif ($descLen < 70 || $descLen > 160) {
			$checks[] = $this->check('description_length', 'warning', 'metadata', sprintf('Meta description length is %d characters (recommended 70–160).', $descLen), 'Refine meta description length.');
		} else {
			$checks[] = $this->check('description_ok', 'pass', 'metadata', 'Meta description length is optimal.', '');
		}

		// 3. Social Image
		if ('' === trim($input['ogImage'] ?? '')) {
			$checks[] = $this->check('og_image_missing', 'warning', 'social', 'OpenGraph / social share image is not set.', 'Set a social image (1200×630 recommended) for rich previews.');
		} else {
			$checks[] = $this->check('og_image_ok', 'pass', 'social', 'Social share image is configured.', '');
		}

		// 4. Schema & Property Formatting
		$schemaType = trim($input['schemaType'] ?? '');
		if ('' !== $schemaType) {
			$validation = $this->schemaValidator->validate($schemaType, $input['schemaProperties'] ?? []);
			foreach ($validation['errors'] as $idx => $err) {
				$checks[] = $this->check('schema_error_'.$idx, 'error', 'schema', $err, 'Fix the malformed structured data property value.');
			}
			foreach ($validation['warnings'] as $idx => $warn) {
				$checks[] = $this->check('schema_warn_'.$idx, 'warning', 'schema', $warn, 'Add recommended Google structured data properties.');
			}
			if ([] === $validation['errors'] && [] === $validation['warnings']) {
				$checks[] = $this->check('schema_ok', 'pass', 'schema', sprintf('Structured data (%s) is valid.', $schemaType), '');
			}
		}

		// 5. HTML Content & Headings
		$plainText = trim(preg_replace('/\s+/', ' ', strip_tags($html)) ?? '');
		$splitWords = '' === $plainText ? [] : preg_split('/\s+/', $plainText);
		$words = is_array($splitWords) ? $splitWords : [];
		$wordCount = count($words);
		if ($wordCount < 150) {
			$checks[] = $this->check('thin_content', 'warning', 'content', sprintf('Content is thin (%d words; recommended 150+).', $wordCount), 'Expand body copy for stronger topical coverage.');
		} else {
			$checks[] = $this->check('word_count_ok', 'pass', 'content', sprintf('Content word count is healthy (%d words).', $wordCount), '');
		}

		preg_match_all('/<h([1-6])\b[^>]*>(.*?)<\/h\1>/is', $html, $headingMatches, PREG_SET_ORDER);
		$h1Count = 0;
		$h1Texts = [];
		$prevLevel = 0;
		$skippedHeading = false;
		foreach ($headingMatches as $hm) {
			$lvl = (int) $hm[1];
			if (1 === $lvl) {
				++$h1Count;
				$h1Texts[] = trim(strip_tags($hm[2]));
			}
			if ($prevLevel > 0 && $lvl > $prevLevel + 1) {
				$skippedHeading = true;
			}
			$prevLevel = $lvl;
		}
		if (0 === $h1Count) {
			$checks[] = $this->check('h1_missing', 'warning', 'structure', 'No H1 heading found in content.', 'Include a single H1 heading summarizing the page topic.');
		} elseif ($h1Count > 1) {
			$checks[] = $this->check('h1_multiple', 'warning', 'structure', sprintf('Multiple H1 headings found (%d).', $h1Count), 'Use a single H1 heading per page.');
		} else {
			$checks[] = $this->check('h1_ok', 'pass', 'structure', 'Single H1 heading present.', '');
		}
		if ($skippedHeading) {
			$checks[] = $this->check('heading_hierarchy', 'warning', 'structure', 'Heading hierarchy skips a level (e.g. H2 to H4).', 'Keep heading levels sequential for accessibility and SEO.');
		}

		if (($input['internalLinkCount'] ?? 0) < 1) {
			$checks[] = $this->check('internal_links_missing', 'warning', 'links', 'No internal links found.', 'Add internal links to related pages on your site.');
		} else {
			$checks[] = $this->check('internal_links_ok', 'pass', 'links', 'Internal links present.', '');
		}

		// 6. Primary & Secondary Focus Keywords
		if ('' !== $focusKw) {
			$kwLower = mb_strtolower($focusKw);
			if (!str_contains(mb_strtolower($seoTitle), $kwLower)) {
				$checks[] = $this->check('kw_in_title', 'warning', 'keywords', sprintf('Primary keyword "%s" not found in SEO title.', $focusKw), 'Include the primary focus keyword in the SEO title.');
			} else {
				$checks[] = $this->check('kw_in_title_ok', 'pass', 'keywords', 'Primary keyword appears in SEO title.', '');
			}

			if ('' !== $description && !str_contains(mb_strtolower($description), $kwLower)) {
				$checks[] = $this->check('kw_in_description', 'warning', 'keywords', sprintf('Primary keyword "%s" not found in meta description.', $focusKw), 'Include the primary focus keyword in the meta description.');
			}

			if ('' !== $path && !str_contains($path, str_replace(' ', '-', $kwLower)) && !str_contains($path, $kwLower)) {
				$checks[] = $this->check('kw_in_slug', 'warning', 'keywords', sprintf('Primary keyword "%s" not found in URL path.', $focusKw), 'Consider including the primary keyword in the page slug.');
			}

			if ([] !== $h1Texts && !str_contains(mb_strtolower(implode(' ', $h1Texts)), $kwLower)) {
				$checks[] = $this->check('kw_in_h1', 'warning', 'keywords', sprintf('Primary keyword "%s" not found in H1 heading.', $focusKw), 'Include the primary focus keyword in the H1.');
			}

			$occurrences = substr_count(mb_strtolower($plainText), $kwLower);
			$kwSplit = preg_split('/\s+/', $focusKw);
			$kwWords = max(1, is_array($kwSplit) ? count($kwSplit) : 1);
			$density = $wordCount > 0 ? ($occurrences * $kwWords / $wordCount) * 100.0 : 0.0;
			if (0 === $occurrences) {
				$checks[] = $this->check('kw_in_body', 'warning', 'keywords', sprintf('Primary keyword "%s" does not appear in body content.', $focusKw), 'Mention the primary keyword naturally in the content.');
			} elseif ($density > 3.5) {
				$checks[] = $this->check('kw_stuffing', 'warning', 'keywords', sprintf('Primary keyword density is high (%.1f%%).', $density), 'Reduce repetition to avoid keyword stuffing.');
			} else {
				$checks[] = $this->check('kw_density_ok', 'pass', 'keywords', sprintf('Primary keyword density is healthy (%.1f%%).', $density), '');
			}

			if ([] !== ($input['cannibalizingObjectIds'] ?? [])) {
				$checks[] = $this->check(
					'kw_cannibalization',
					'warning',
					'keywords',
					sprintf('Primary keyword "%s" is also targeted by %d other object(s) on this site.', $focusKw, count($input['cannibalizingObjectIds'])),
					'Differentiate focus keywords or consolidate overlapping pages.',
				);
			}
		}

		foreach ($secondaryKws as $idx => $secKw) {
			if (!str_contains(mb_strtolower($plainText), mb_strtolower($secKw))) {
				$checks[] = $this->check('secondary_kw_'.$idx, 'warning', 'keywords', sprintf('Secondary keyword "%s" not found in content.', $secKw), 'Incorporate this secondary keyword naturally into headings or body copy.');
			} else {
				$checks[] = $this->check('secondary_kw_ok_'.$idx, 'pass', 'keywords', sprintf('Secondary keyword "%s" covered in content.', $secKw), '');
			}
		}

		$errors = 0;
		$warnings = 0;
		$passed = 0;
		foreach ($checks as $c) {
			if ('error' === $c['severity']) {
				++$errors;
			} elseif ('warning' === $c['severity']) {
				++$warnings;
			} else {
				++$passed;
			}
		}

		$score = max(0, min(100, 100 - ($errors * 15) - ($warnings * 5)));

		return [
			'score' => $score,
			'summary' => ['errors' => $errors, 'warnings' => $warnings, 'passed' => $passed],
			'checks' => $checks,
		];
	}

	/**
	 * @return array{id:string,severity:string,category:string,message:string,hint:string}
	 */
	private function check(string $id, string $severity, string $category, string $message, string $hint): array
	{
		return [
			'id' => $id,
			'severity' => $severity,
			'category' => $category,
			'message' => $message,
			'hint' => $hint,
		];
	}
}
