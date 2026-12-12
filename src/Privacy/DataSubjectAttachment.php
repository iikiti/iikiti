<?php

declare(strict_types=1);

namespace iikiti\CMS\Privacy;

/**
 * Reference to a binary attachment (e.g. uploaded form file) to be streamed
 * into a DSAR export ZIP package via {@see \iikiti\CMS\Storage\AssetStorageInterface}.
 */
final readonly class DataSubjectAttachment
{
	public function __construct(
		public string $filename,
		public string $storageKey,
		public string $mimeType = 'application/octet-stream',
		public int $sizeBytes = 0,
		public ?string $storageDriver = null,
	) {
	}
}
