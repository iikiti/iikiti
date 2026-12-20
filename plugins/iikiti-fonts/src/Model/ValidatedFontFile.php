<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Model;

/**
 * Validated single font binary extracted from a direct upload or ZIP pack.
 */
final readonly class ValidatedFontFile
{
	public function __construct(
		public string $originalFilename,
		public string $format, // 'woff2' | 'ttf' | 'otf' | 'woff'
		public string $bytes,
		public string $sha256,
	) {
	}
}
