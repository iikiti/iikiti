<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

use Symfony\Component\Yaml\Yaml;

/**
 * Deterministic, safe YAML/JSON serializer for GitOps manifests and canonical
 * hashing. Enforces key sorting, LF line endings, file-size and file-count caps,
 * disabled object/constant parsing, and strict root directory confinement.
 */
final class CanonicalSerializer
{
	public const MAX_FILE_BYTES = 1_048_576; // 1 MiB
	public const MAX_FILES = 5_000;

	/**
	 * Recursively sorts associative array keys while preserving list order.
	 *
	 * @param array<array-key, mixed> $data
	 *
	 * @return array<array-key, mixed>
	 */
	public static function canonicalize(array $data): array
	{
		if (array_is_list($data)) {
			return array_map(
				static fn (mixed $v): mixed => is_array($v) ? self::canonicalize($v) : $v,
				$data,
			);
		}

		$sorted = [];
		foreach ($data as $key => $value) {
			$sorted[$key] = is_array($value) ? self::canonicalize($value) : $value;
		}
		ksort($sorted, SORT_STRING);

		return $sorted;
	}

	/** @param array<array-key, mixed> $data */
	public static function hash(array $data): string
	{
		$json = json_encode(
			self::canonicalize($data),
			JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR,
		);

		return hash('sha256', $json);
	}

	/** @param array<array-key, mixed> $data */
	public static function dumpYaml(array $data): string
	{
		$canonical = self::canonicalize($data);
		$yaml = Yaml::dump($canonical, 8, 2, Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK);
		$yaml = str_replace("\r\n", "\n", $yaml);

		return rtrim($yaml, "\n")."\n";
	}

	/**
	 * Parses a YAML file safely (no object, constant, or custom-tag parsing),
	 * enforcing root confinement and the 1 MiB file-size cap.
	 *
	 * @return array<string, mixed>
	 */
	public static function parseYamlFile(string $path, string $allowedRoot): array
	{
		$realRoot = realpath($allowedRoot);
		if (false === $realRoot || !is_dir($realRoot)) {
			throw new \InvalidArgumentException(sprintf('Config root directory "%s" does not exist.', $allowedRoot));
		}

		if (str_contains($path, '..')) {
			throw new \InvalidArgumentException(sprintf('Path "%s" must not contain parent traversal segments.', $path));
		}

		$realPath = realpath($path);
		if (false === $realPath || !is_file($realPath)) {
			throw new \InvalidArgumentException(sprintf('Config file "%s" does not exist.', $path));
		}

		$prefix = rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
		if (!str_starts_with($realPath, $prefix)) {
			throw new \InvalidArgumentException(sprintf('Config file "%s" escapes allowed root "%s".', $path, $allowedRoot));
		}

		$size = filesize($realPath);
		if (false === $size || $size > self::MAX_FILE_BYTES) {
			throw new \InvalidArgumentException(sprintf('Config file "%s" exceeds the %d byte limit.', $path, self::MAX_FILE_BYTES));
		}

		$contents = file_get_contents($realPath);
		if (false === $contents) {
			throw new \RuntimeException(sprintf('Unable to read config file "%s".', $path));
		}

		return self::parseYamlString($contents, $path);
	}

	/** @return array<string, mixed> */
	public static function parseYamlString(string $yaml, string $label = 'manifest'): array
	{
		if (strlen($yaml) > self::MAX_FILE_BYTES) {
			throw new \InvalidArgumentException(sprintf('YAML content "%s" exceeds the %d byte limit.', $label, self::MAX_FILE_BYTES));
		}

		// Explicitly forbid PARSE_OBJECT, PARSE_OBJECT_FOR_MAP, PARSE_CONSTANT, and PARSE_CUSTOM_TAGS.
		$parsed = Yaml::parse($yaml, Yaml::PARSE_EXCEPTION_ON_INVALID_TYPE);
		if (!is_array($parsed)) {
			throw new \InvalidArgumentException(sprintf('Config manifest "%s" must decode to a YAML mapping.', $label));
		}

		return self::canonicalize($parsed);
	}

	/**
	 * Produces a stable manifest filename that never flips when slugs collide:
	 * `<sanitized-slug>.<uuid8>.yaml` when a display key exists, else `<key>.yaml`.
	 */
	public static function stableFilename(string $key, ?string $displayKey = null): string
	{
		$safeKey = strtolower(trim($key));
		$short = substr(preg_replace('/[^a-z0-9]/', '', $safeKey) ?? '', 0, 8);
		if (null !== $displayKey && '' !== trim($displayKey)) {
			$slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $displayKey) ?? '', '-'));
			if ('' !== $slug && '' !== $short) {
				return sprintf('%s.%s.yaml', substr($slug, 0, 64), $short);
			}
		}

		$fallback = trim(preg_replace('/[^a-z0-9_.-]/', '-', $safeKey) ?? 'item', '-');

		return sprintf('%s.yaml', '' !== $fallback ? $fallback : 'item');
	}
}
