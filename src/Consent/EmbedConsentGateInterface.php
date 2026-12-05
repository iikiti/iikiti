<?php

declare(strict_types=1);

namespace iikiti\CMS\Consent;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\HttpFoundation\Request;

/**
 * Wraps third-party embed HTML (iframes, video players, social widgets) in a
 * deterministic, inline-style-free consent placeholder when a CMP is active.
 *
 * Implementations MUST be invoked strictly AFTER any oEmbed HTML caching layer
 * so consent state never poisons cached embed markup.
 */
interface EmbedConsentGateInterface
{
	/**
	 * @param array<string,mixed> $metadata
	 */
	public function wrapEmbedHtml(
		string $html,
		string $providerKey,
		string $sourceUrl,
		?Site $site = null,
		?Request $request = null,
		array $metadata = [],
	): string;
}
