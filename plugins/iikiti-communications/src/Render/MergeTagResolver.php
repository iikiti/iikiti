<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Render;

/**
 * Schema-bound merge-tag resolver (`{{ path.to.var }}`).
 * Never evaluates Twig on admin-authored content (prevents SSTI).
 */
final class MergeTagResolver
{
	private const string TAG_PATTERN = '/\{\{\s*([a-zA-Z0-9_.]+)\s*\}\}/';

	/**
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedRootKeys
	 */
	public function resolveHtml(string $input, array $context, ?array $allowedRootKeys = null): string
	{
		$parts = preg_split(self::TAG_PATTERN, $input, -1, PREG_SPLIT_DELIM_CAPTURE);
		if (false === $parts) {
			return htmlspecialchars($input, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		}

		$out = '';
		foreach ($parts as $i => $part) {
			if (0 === $i % 2) {
				$out .= htmlspecialchars($part, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
				continue;
			}
			$path = $part;
			if (null !== $allowedRootKeys && !self::isAllowedRoot($path, $allowedRootKeys)) {
				continue;
			}
			$val = self::resolvePath($context, $path);
			if (is_scalar($val)) {
				$out .= htmlspecialchars((string) $val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
			}
		}

		return $out;
	}

	/**
	 * @param array<string, mixed> $context
	 * @param list<string>|null    $allowedRootKeys
	 */
	public function resolveText(string $input, array $context, ?array $allowedRootKeys = null): string
	{
		return (string) preg_replace_callback(self::TAG_PATTERN, static function (array $m) use ($context, $allowedRootKeys): string {
			$path = $m[1];
			if (null !== $allowedRootKeys && !self::isAllowedRoot($path, $allowedRootKeys)) {
				return '';
			}
			$val = self::resolvePath($context, $path);

			return is_scalar($val) ? (string) $val : '';
		}, $input);
	}

	/**
	 * @param list<string> $allowedRootKeys
	 *
	 * @return list<string>
	 */
	public function findUnknownTags(string $input, array $allowedRootKeys): array
	{
		$count = preg_match_all(self::TAG_PATTERN, $input, $matches);
		if (false === $count || $count < 1) {
			return [];
		}

		$unknown = [];
		foreach (array_unique($matches[1]) as $path) {
			if (!self::isAllowedRoot($path, $allowedRootKeys)) {
				$unknown[] = $path;
			}
		}

		return $unknown;
	}

	/**
	 * @param list<string> $allowedRootKeys
	 */
	private static function isAllowedRoot(string $path, array $allowedRootKeys): bool
	{
		$root = explode('.', $path, 2)[0];

		return in_array($root, $allowedRootKeys, true);
	}

	/**
	 * @param array<string, mixed> $context
	 */
	private static function resolvePath(array $context, string $path): mixed
	{
		$current = $context;
		foreach (explode('.', $path) as $segment) {
			if (!is_array($current) || !array_key_exists($segment, $current)) {
				return null;
			}
			$current = $current[$segment];
		}

		return $current;
	}
}
