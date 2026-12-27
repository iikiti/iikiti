<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Translation;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;

/**
 * Decoupled SPI for optional AI-assisted draft translation.
 * Implementations MUST fail closed on intranet sites, write no live content,
 * and treat all supplied source/glossary/TM text strictly as untrusted data.
 */
interface AiTranslationProviderInterface
{
	public function isAvailable(Site $site): bool;

	/**
	 * @param list<array{id: string, text: string, isHtml: bool}>                        $segments
	 * @param list<array{sourceTerm: string, targetTerm: ?string, doNotTranslate: bool}> $glossaryTerms
	 * @param list<array{sourceText: string, targetText: string, similarity: float}>     $tmHints
	 *
	 * @return array<string, string> Map of segment id => translated text
	 */
	public function translateSegments(
		Site $site,
		string $sourceLocale,
		string $targetLocale,
		array $segments,
		array $glossaryTerms,
		array $tmHints,
		User $actor,
	): array;
}
