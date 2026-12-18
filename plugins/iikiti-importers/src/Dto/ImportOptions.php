<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Dto;

final readonly class ImportOptions
{
	public const string BODY_MODE_BLOCKS = 'blocks';
	public const string BODY_MODE_SINGLE_TEXT = 'single_text';

	public const string CONFLICT_CREATE = 'create';
	public const string CONFLICT_UPSERT = 'upsert';

	public const string STATUS_DRAFT = 'draft';
	public const string STATUS_PUBLISHED = 'published';
	public const string STATUS_SOURCE = 'source';

	public const int DEFAULT_MAX_ITEMS = 5000;
	public const int MAX_ALLOWED_ITEMS = 25000;

	public function __construct(
		public string $bodyMode = self::BODY_MODE_BLOCKS,
		public bool $downloadRemoteMedia = false,
		public bool $createRedirects = true,
		public string $conflictMode = self::CONFLICT_UPSERT,
		public string $defaultStatus = self::STATUS_DRAFT,
		public int $maxItems = self::DEFAULT_MAX_ITEMS,
		public string $csvDelimiter = ',',
		public string $taxonomyDelimiter = ',',
		public bool $csvBodyIsMarkdown = false,
	) {
	}

	/** @param array<string, mixed> $raw */
	public static function fromArray(array $raw): self
	{
		$bodyMode = is_string($raw['bodyMode'] ?? null) ? $raw['bodyMode'] : self::BODY_MODE_BLOCKS;
		if (!in_array($bodyMode, [self::BODY_MODE_BLOCKS, self::BODY_MODE_SINGLE_TEXT], true)) {
			$bodyMode = self::BODY_MODE_BLOCKS;
		}

		$conflictMode = is_string($raw['conflictMode'] ?? null) ? $raw['conflictMode'] : self::CONFLICT_UPSERT;
		if (!in_array($conflictMode, [self::CONFLICT_CREATE, self::CONFLICT_UPSERT], true)) {
			$conflictMode = self::CONFLICT_UPSERT;
		}

		$defaultStatus = is_string($raw['defaultStatus'] ?? null) ? $raw['defaultStatus'] : self::STATUS_DRAFT;
		if (!in_array($defaultStatus, [self::STATUS_DRAFT, self::STATUS_PUBLISHED, self::STATUS_SOURCE], true)) {
			$defaultStatus = self::STATUS_DRAFT;
		}

		$maxItems = is_numeric($raw['maxItems'] ?? null) ? (int) $raw['maxItems'] : self::DEFAULT_MAX_ITEMS;
		$maxItems = max(1, min(self::MAX_ALLOWED_ITEMS, $maxItems));

		$csvDelimiter = is_string($raw['csvDelimiter'] ?? null) && '' !== $raw['csvDelimiter'] ? $raw['csvDelimiter'] : ',';
		if ('\\t' === $csvDelimiter || 'tab' === strtolower($csvDelimiter)) {
			$csvDelimiter = "\t";
		} else {
			$csvDelimiter = substr($csvDelimiter, 0, 1);
		}

		$taxDelimiter = is_string($raw['taxonomyDelimiter'] ?? null) && '' !== $raw['taxonomyDelimiter'] ? substr($raw['taxonomyDelimiter'], 0, 1) : ',';

		return new self(
			bodyMode: $bodyMode,
			downloadRemoteMedia: (bool) ($raw['downloadRemoteMedia'] ?? false),
			createRedirects: array_key_exists('createRedirects', $raw) ? (bool) $raw['createRedirects'] : true,
			conflictMode: $conflictMode,
			defaultStatus: $defaultStatus,
			maxItems: $maxItems,
			csvDelimiter: $csvDelimiter,
			taxonomyDelimiter: $taxDelimiter,
			csvBodyIsMarkdown: (bool) ($raw['csvBodyIsMarkdown'] ?? false),
		);
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'bodyMode' => $this->bodyMode,
			'downloadRemoteMedia' => $this->downloadRemoteMedia,
			'createRedirects' => $this->createRedirects,
			'conflictMode' => $this->conflictMode,
			'defaultStatus' => $this->defaultStatus,
			'maxItems' => $this->maxItems,
			'csvDelimiter' => $this->csvDelimiter,
			'taxonomyDelimiter' => $this->taxonomyDelimiter,
			'csvBodyIsMarkdown' => $this->csvBodyIsMarkdown,
		];
	}
}
