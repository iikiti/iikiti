<?php

declare(strict_types=1);

namespace iikiti\Extension\Fonts\Storage;

use iikiti\CMS\Storage\AssetMimeTypeDefinition;
use iikiti\CMS\Storage\AssetMimeTypeProviderInterface;

/**
 * Registers `font/woff2` independently of `iikiti-design-tokens` so
 * `iikiti-fonts` can store WOFF2 binaries via `AssetStorageInterface`.
 */
final readonly class Woff2AssetMimeTypeProvider implements AssetMimeTypeProviderInterface
{
	public const int MAX_WOFF2_BYTES = 10_485_760; // 10 MiB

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
