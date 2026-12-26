<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Contract;

/**
 * Viewer-independent candidate returned by providers and stored in RelatedCandidateCache.
 */
final readonly class RelatedCandidate
{
	public function __construct(
		public int $objectId,
		public string $objectType,
		public string $source,
		public ?float $score = null,
	) {
	}

	/**
	 * @return array{id: int, type: string, source: string, score: ?float}
	 */
	public function toCacheArray(): array
	{
		return [
			'id' => $this->objectId,
			'type' => strtolower($this->objectType),
			'source' => $this->source,
			'score' => $this->score,
		];
	}

	public static function fromCacheArray(mixed $data): ?self
	{
		if (!is_array($data)) {
			return null;
		}
		$id = $data['id'] ?? null;
		$type = $data['type'] ?? null;
		$source = $data['source'] ?? null;
		$score = $data['score'] ?? null;

		if (!is_int($id) || $id <= 0 || !is_string($type) || '' === trim($type) || !is_string($source) || '' === trim($source)) {
			return null;
		}
		if (null !== $score && !is_float($score) && !is_int($score)) {
			return null;
		}

		return new self(
			objectId: $id,
			objectType: strtolower(trim($type)),
			source: trim($source),
			score: null !== $score ? (float) $score : null,
		);
	}
}
