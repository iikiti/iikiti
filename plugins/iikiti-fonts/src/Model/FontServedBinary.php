<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Model;

/**
 * Immutable descriptor returned when resolving a served WOFF2 token for a Site.
 */
final readonly class FontServedBinary
{
	public function __construct(
		public string $token,
		public string $storageKey,
		public int $bytes,
		public int $familyId,
		public string $familyName,
		public string $variantId,
		public string $kind, // 'full' | 'subset' | 'page_subset'
	) {
	}
}
