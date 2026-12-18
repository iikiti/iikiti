<?php

declare(strict_types=1);

namespace iikiti\Extension\Importers\Service;

use Symfony\Component\Yaml\Yaml;

/**
 * Extracts YAML frontmatter delimited by `---` lines from Markdown documents.
 * Uses strict YAML parsing (no PHP object unserialization).
 */
final readonly class FrontmatterParser
{
	/**
	 * @return array{meta: array<string, mixed>, body: string}
	 */
	public function parse(string $raw): array
	{
		$normalized = str_replace(["\r\n", "\r"], "\n", $raw);
		if (str_starts_with($normalized, "\xEF\xBB\xBF")) {
			$normalized = substr($normalized, 3);
		}
		if (!str_starts_with($normalized, "---\n")) {
			return ['meta' => [], 'body' => $normalized];
		}

		$endPos = strpos($normalized, "\n---", 4);
		if (false === $endPos) {
			return ['meta' => [], 'body' => $normalized];
		}

		$afterMarker = substr($normalized, $endPos + 4);
		if ('' !== $afterMarker && !str_starts_with($afterMarker, "\n")) {
			return ['meta' => [], 'body' => $normalized];
		}

		$yamlBlock = substr($normalized, 4, $endPos - 4);
		$body = ltrim($afterMarker, "\n");

		$parsed = Yaml::parse($yamlBlock, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
		if (!is_array($parsed)) {
			return ['meta' => [], 'body' => $body];
		}

		/** @var array<string, mixed> $meta */
		$meta = [];
		foreach ($parsed as $key => $value) {
			if (is_string($key)) {
				$meta[$key] = $value;
			}
		}

		return ['meta' => $meta, 'body' => $body];
	}
}
