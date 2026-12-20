<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Message;

/**
 * Async message to generate a bounded, content-hashed per-page exact glyph
 * WOFF2 subset for a `subset_mode: page_exact` font variant.
 *
 * Routed to the `asset_processing` transport in `config/packages/messenger.yaml`.
 */
final readonly class GeneratePageFontSubsetMessage
{
	/**
	 * @param list<int> $codepoints Sorted, deduplicated Unicode scalar values
	 */
	public function __construct(
		public int $siteId,
		public int $familyId,
		public string $variantId,
		public string $variantSha256,
		public string $token,
		public string $codepointsHash,
		public array $codepoints,
	) {
	}
}
