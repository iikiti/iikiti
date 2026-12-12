<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Storage;

use iikiti\CMS\Storage\AssetMimeTypeDefinition;
use iikiti\CMS\Storage\AssetMimeTypeProviderInterface;

/**
 * Registers WOFF2 webfonts as a supported digital asset MIME type so
 * administrators can upload self-hosted fonts to the DAM for @font-face rules.
 */
final readonly class Woff2AssetMimeTypeProvider implements AssetMimeTypeProviderInterface
{
	public const int MAX_WOFF2_BYTES = 5_242_880; // 5 MiB

	/**
	 * @return list<AssetMimeTypeDefinition>
	 */
	#[\Override]
	public function getDefinitions(): array
	{
		return [
			new AssetMimeTypeDefinition(
				mimeType: 'font/woff2',
				extension: 'woff2',
				category: 'font',
				maxBytes: self::MAX_WOFF2_BYTES,
				inlineDelivery: true,
			),
		];
	}
}
