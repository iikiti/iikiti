<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Compliance;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;

/**
 * Decoupled SPI for optional on-demand LLM tone-consistency analysis.
 * Implementations MUST fail closed on intranet sites and accept only
 * server-side PII-redacted text segments.
 */
interface ToneConsistencyAnalyzerInterface
{
	public function isAvailable(Site $site): bool;

	/**
	 * @param list<ContentTextSegment> $redactedSegments
	 * @param array<string, mixed>     $styleGuideContext
	 *
	 * @return array{
	 *     aligned: bool,
	 *     score: int,
	 *     summary: string,
	 *     findings: list<array{blockId: ?string, field: string, issue: string, suggestion: string, severity: string}>
	 * }
	 */
	public function analyze(Site $site, array $redactedSegments, array $styleGuideContext, User $actor): array;
}
