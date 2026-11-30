<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Indexing;

use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;

/**
 * Splits normalized document text into overlapping chunks along natural
 * boundaries and computes deterministic content hashes for idempotent indexing.
 */
final class TextChunker
{
	public function computeContentHash(string $text, SemanticSearchConfig $config): string
	{
		return hash('sha256', implode('|', [
			(string) $config->chunkMaxChars,
			(string) $config->chunkOverlapChars,
			(string) $config->maxChunksPerObject,
			$text,
		]));
	}

	/**
	 * @return list<array{index:int,text:string,excerpt:string}>
	 */
	public function chunk(string $text, int $maxChars = 1500, int $overlapChars = 200, int $maxChunks = 32): array
	{
		$normalized = $this->normalize($text);
		if ('' === $normalized) {
			return [];
		}

		$maxChars = max(100, $maxChars);
		$overlapChars = max(0, min($overlapChars, (int) floor($maxChars / 2)));
		$maxChunks = max(1, $maxChunks);

		$length = mb_strlen($normalized, 'UTF-8');
		if ($length <= $maxChars) {
			return [[
				'index' => 0,
				'text' => $normalized,
				'excerpt' => $this->buildExcerpt($normalized),
			]];
		}

		$chunks = [];
		$offset = 0;
		$chunkIndex = 0;

		while ($offset < $length && $chunkIndex < $maxChunks) {
			$remaining = $length - $offset;
			if ($remaining <= $maxChars) {
				$slice = trim(mb_substr($normalized, $offset, $remaining, 'UTF-8'));
				if ('' !== $slice) {
					$chunks[] = [
						'index' => $chunkIndex,
						'text' => $slice,
						'excerpt' => $this->buildExcerpt($slice),
					];
				}
				break;
			}

			$window = mb_substr($normalized, $offset, $maxChars, 'UTF-8');
			$splitPos = $this->findSplitBoundary($window, $maxChars, $overlapChars);
			$slice = trim(mb_substr($window, 0, $splitPos, 'UTF-8'));
			if ('' === $slice) {
				$splitPos = $maxChars;
				$slice = trim($window);
			}

			if ('' !== $slice) {
				$chunks[] = [
					'index' => $chunkIndex,
					'text' => $slice,
					'excerpt' => $this->buildExcerpt($slice),
				];
				++$chunkIndex;
			}

			$advance = max(1, $splitPos - $overlapChars);
			$offset += $advance;
		}

		return $chunks;
	}

	public function normalize(string $text): string
	{
		$utf8 = mb_scrub($text, 'UTF-8');
		$clean = preg_replace('/\r\n?/', "\n", $utf8) ?? $utf8;
		$clean = preg_replace('/[ \t]+/u', ' ', $clean) ?? $clean;
		$clean = preg_replace('/\n{3,}/', "\n\n", $clean) ?? $clean;

		return trim($clean);
	}

	private function findSplitBoundary(string $window, int $maxChars, int $overlapChars): int
	{
		$minPos = max(
			(int) floor($maxChars * 0.5),
			$overlapChars + max(1, (int) floor($maxChars * 0.25)),
		);
		$minPos = min($minPos, $maxChars);

		$paragraphPos = mb_strrpos($window, "\n\n", 0, 'UTF-8');
		if (false !== $paragraphPos && $paragraphPos >= $minPos) {
			return $paragraphPos;
		}

		$dotPos = mb_strrpos($window, '. ', 0, 'UTF-8');
		$questionPos = mb_strrpos($window, '? ', 0, 'UTF-8');
		$bangPos = mb_strrpos($window, '! ', 0, 'UTF-8');
		$newlinePos = mb_strrpos($window, "\n", 0, 'UTF-8');
		$sentencePos = max(
			false !== $dotPos ? $dotPos : 0,
			false !== $questionPos ? $questionPos : 0,
			false !== $bangPos ? $bangPos : 0,
			false !== $newlinePos ? $newlinePos : 0,
		);
		if ($sentencePos >= $minPos) {
			return $sentencePos + 1;
		}

		$spacePos = mb_strrpos($window, ' ', 0, 'UTF-8');
		if (false !== $spacePos && $spacePos >= $minPos) {
			return $spacePos;
		}

		return $maxChars;
	}

	private function buildExcerpt(string $text): string
	{
		$flat = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
		if (mb_strlen($flat, 'UTF-8') <= 280) {
			return $flat;
		}

		return mb_substr($flat, 0, 277, 'UTF-8').'...';
	}
}
