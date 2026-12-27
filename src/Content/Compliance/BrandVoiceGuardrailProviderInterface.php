<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Compliance;

use iikiti\CMS\Entity\Object\Site;

/**
 * Decoupled SPI implemented by `iikiti-content-health` and optionally consumed
 * by `iikiti-ai-authoring` so both plugins remain independently activatable.
 */
interface BrandVoiceGuardrailProviderInterface
{
	/**
	 * Returns a bounded (<= 2,500 chars) system-prompt guardrail block covering
	 * the site's active style guide, terminology glossary, and regulatory rules,
	 * or null when disabled/unconfigured.
	 */
	public function getPromptGuardrails(Site $site, ?string $locale = null, ?string $path = null): ?string;

	/**
	 * Runs deterministic compliance checks on an AI-generated candidate block
	 * tree before apply and returns masked finding arrays (never raw PII).
	 *
	 * @param array<string, mixed> $tree
	 *
	 * @return list<array<string, mixed>>
	 */
	public function lintCandidateTree(array $tree, Site $site, ?string $locale = null, ?string $path = null): array;
}
