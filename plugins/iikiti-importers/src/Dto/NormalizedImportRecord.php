<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Dto;

final readonly class NormalizedImportRecord
{
	public const string KIND_TAXONOMY = 'taxonomy';
	public const string KIND_TAXONOMY_TERM = 'taxonomy_term';
	public const string KIND_MEDIA = 'media';
	public const string KIND_CONTENT = 'content';
	public const string KIND_REDIRECT = 'redirect';

	/**
	 * @param list<string>         $dependsOnKeys
	 * @param array<string, mixed> $data
	 */
	public function __construct(
		public string $kind,
		public string $sourceId,
		public string $messageKey,
		public string $summary,
		public array $data,
		public array $dependsOnKeys = [],
	) {
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		return [
			'kind' => $this->kind,
			'sourceId' => $this->sourceId,
			'messageKey' => $this->messageKey,
			'summary' => mb_substr(trim($this->summary), 0, 255),
			'data' => $this->data,
			'dependsOnKeys' => array_values(array_unique($this->dependsOnKeys)),
		];
	}

	/** @param array<string, mixed> $raw */
	public static function fromArray(array $raw): self
	{
		$depends = [];
		foreach (is_array($raw['dependsOnKeys'] ?? null) ? $raw['dependsOnKeys'] : [] as $dep) {
			if (is_string($dep) && '' !== $dep) {
				$depends[] = $dep;
			}
		}

		return new self(
			kind: (string) ($raw['kind'] ?? ''),
			sourceId: (string) ($raw['sourceId'] ?? ''),
			messageKey: (string) ($raw['messageKey'] ?? ''),
			summary: (string) ($raw['summary'] ?? 'Import item'),
			data: is_array($raw['data'] ?? null) ? $raw['data'] : [],
			dependsOnKeys: $depends,
		);
	}
}
