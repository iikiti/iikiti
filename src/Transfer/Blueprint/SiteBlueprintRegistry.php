<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Blueprint;

final class SiteBlueprintRegistry
{
	private const SLUG_REGEX = '/^[a-z0-9-]{1,64}$/D';

	/** @var array<string, SiteBlueprint>|null */
	private ?array $cache = null;

	public function __construct(
		private readonly string $blueprintsDir,
	) {
	}

	/**
	 * @return list<SiteBlueprint>
	 */
	public function all(): array
	{
		return array_values($this->loadAll());
	}

	public function has(string $slug): bool
	{
		if (1 !== preg_match(self::SLUG_REGEX, $slug)) {
			return false;
		}

		return isset($this->loadAll()[$slug]);
	}

	public function get(string $slug): SiteBlueprint
	{
		if (1 !== preg_match(self::SLUG_REGEX, $slug)) {
			throw new \InvalidArgumentException(sprintf('Invalid blueprint slug "%s".', $slug));
		}

		$all = $this->loadAll();
		if (!isset($all[$slug])) {
			throw new \InvalidArgumentException(sprintf('Unknown starter site blueprint "%s".', $slug));
		}

		return $all[$slug];
	}

	/**
	 * Parses and validates the NDJSON SiteTransfer v1 bundle for a blueprint.
	 *
	 * @return array{header: array<string,mixed>, records: list<array<string,mixed>>}
	 */
	public function readBundle(SiteBlueprint $blueprint): array
	{
		$rootReal = realpath($this->blueprintsDir);
		$bundleReal = realpath($blueprint->bundlePath);
		if (false === $rootReal || false === $bundleReal || !str_starts_with($bundleReal, $rootReal.DIRECTORY_SEPARATOR) || !is_file($bundleReal)) {
			throw new \RuntimeException(sprintf('Blueprint bundle for "%s" is missing or outside the blueprints directory.', $blueprint->slug));
		}

		$handle = fopen($bundleReal, 'rb');
		if (false === $handle) {
			throw new \RuntimeException(sprintf('Unable to open blueprint bundle for "%s".', $blueprint->slug));
		}

		$header = null;
		$records = [];
		$lineNumber = 0;
		try {
			while (false !== ($line = fgets($handle))) {
				++$lineNumber;
				$trimmed = trim($line);
				if ('' === $trimmed) {
					continue;
				}
				try {
					$decoded = json_decode($trimmed, true, 512, JSON_THROW_ON_ERROR);
				} catch (\JsonException $exception) {
					throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle contains invalid JSON on line %d.', $blueprint->slug, $lineNumber), 0, $exception);
				}
				if (!is_array($decoded)) {
					throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle line %d must be a JSON object.', $blueprint->slug, $lineNumber));
				}
				$kind = $decoded['kind'] ?? null;
				if ('manifest' === $kind) {
					if (null !== $header) {
						throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle contains duplicate manifest headers.', $blueprint->slug));
					}
					if (1 !== ($decoded['version'] ?? null) || !is_string($decoded['sourceInstanceId'] ?? null) || !is_scalar($decoded['sourceSiteId'] ?? null) || !is_array($decoded['types'] ?? null)) {
						throw new \InvalidArgumentException(sprintf('Blueprint "%s" manifest header is invalid or unsupported.', $blueprint->slug));
					}
					$header = $decoded;
					continue;
				}
				if (null === $header) {
					throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle must begin with a manifest header.', $blueprint->slug));
				}
				if ('record' !== $kind || !is_string($decoded['type'] ?? null)) {
					throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle contains an invalid record on line %d.', $blueprint->slug, $lineNumber));
				}
				$records[] = $decoded;
			}
		} finally {
			fclose($handle);
		}

		if (null === $header) {
			throw new \InvalidArgumentException(sprintf('Blueprint "%s" bundle is empty or missing a manifest header.', $blueprint->slug));
		}

		return ['header' => $header, 'records' => $records];
	}

	/**
	 * Summarizes record counts per short type name without persisting anything.
	 *
	 * @return array<string, int>
	 */
	public function summarizeCounts(SiteBlueprint $blueprint): array
	{
		$bundle = $this->readBundle($blueprint);
		$counts = [];
		foreach ($bundle['records'] as $record) {
			$type = (string) $record['type'];
			if ('iikiti\\CMS\\Entity\\Object\\Site' === $type) {
				continue;
			}
			$label = str_starts_with($type, 'table:') ?
				substr($type, 6) :
				(false !== ($pos = strrpos($type, '\\')) ? substr($type, $pos + 1) : $type);
			$counts[$label] = ($counts[$label] ?? 0) + 1;
		}
		ksort($counts);

		return $counts;
	}

	/**
	 * @return array<string, SiteBlueprint>
	 */
	private function loadAll(): array
	{
		if (null !== $this->cache) {
			return $this->cache;
		}

		$rootReal = realpath($this->blueprintsDir);
		if (false === $rootReal || !is_dir($rootReal)) {
			return $this->cache = [];
		}

		$entries = scandir($rootReal);
		if (false === $entries) {
			return $this->cache = [];
		}

		$blueprints = [];
		foreach ($entries as $entry) {
			if ('.' === $entry || '..' === $entry || 1 !== preg_match(self::SLUG_REGEX, $entry)) {
				continue;
			}
			$dir = $rootReal.DIRECTORY_SEPARATOR.$entry;
			if (!is_dir($dir)) {
				continue;
			}
			$metaPath = realpath($dir.DIRECTORY_SEPARATOR.'blueprint.json');
			$bundlePath = realpath($dir.DIRECTORY_SEPARATOR.'bundle.ndjson');
			if (
				false === $metaPath ||
				false === $bundlePath ||
				!str_starts_with($metaPath, $rootReal.DIRECTORY_SEPARATOR) ||
				!str_starts_with($bundlePath, $rootReal.DIRECTORY_SEPARATOR)
			) {
				continue;
			}
			$rawMeta = file_get_contents($metaPath);
			if (false === $rawMeta) {
				continue;
			}
			try {
				$meta = json_decode($rawMeta, true, 512, JSON_THROW_ON_ERROR);
			} catch (\JsonException) {
				continue;
			}
			if (!is_array($meta)) {
				continue;
			}
			$slug = is_string($meta['slug'] ?? null) ? $meta['slug'] : $entry;
			if ($slug !== $entry || 1 !== preg_match(self::SLUG_REGEX, $slug)) {
				continue;
			}
			$blueprints[$slug] = new SiteBlueprint(
				slug: $slug,
				name: is_string($meta['name'] ?? null) ? $meta['name'] : $slug,
				tagline: is_string($meta['tagline'] ?? null) ? $meta['tagline'] : '',
				description: is_string($meta['description'] ?? null) ? $meta['description'] : '',
				category: is_string($meta['category'] ?? null) ? $meta['category'] : 'general',
				icon: is_string($meta['icon'] ?? null) ? $meta['icon'] : 'globe',
				recommendedPlugins: self::stringList($meta['recommendedPlugins'] ?? []),
				highlights: self::stringList($meta['highlights'] ?? []),
				bundlePath: $bundlePath,
				tourStepsAdmin: self::arrayList($meta['tourStepsAdmin'] ?? []),
				tourStepsEditor: self::arrayList($meta['tourStepsEditor'] ?? []),
			);
		}

		ksort($blueprints);

		return $this->cache = $blueprints;
	}

	/**
	 * @return list<string>
	 */
	private static function stringList(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$out = [];
		foreach ($value as $item) {
			if (is_string($item) && '' !== trim($item)) {
				$out[] = trim($item);
			}
		}

		return $out;
	}

	/**
	 * @return list<array<string,mixed>>
	 */
	private static function arrayList(mixed $value): array
	{
		if (!is_array($value)) {
			return [];
		}
		$allowedPlacements = ['top', 'bottom', 'left', 'right'];
		$out = [];
		foreach ($value as $item) {
			if (!is_array($item)) {
				continue;
			}
			$target = is_string($item['target'] ?? null) ? trim($item['target']) : '';
			$title = is_string($item['title'] ?? null) ? trim($item['title']) : '';
			$content = is_string($item['content'] ?? null) ? trim($item['content']) : '';
			if ('' === $target || '' === $title) {
				continue;
			}
			$placement = is_string($item['placement'] ?? null) && in_array($item['placement'], $allowedPlacements, true) ?
				$item['placement'] :
				'bottom';
			// Strictly allowlist plain-text step fields to prevent {@html} injection in TourPopover.
			$out[] = [
				'target' => $target,
				'placement' => $placement,
				'title' => $title,
				'content' => $content,
			];
		}

		return $out;
	}
}
