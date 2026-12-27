<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config;

use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;

/**
 * Shared read/write helper for `config/iikiti/` GitOps YAML manifests.
 */
final class ConfigManifestRepository
{
	public const DEFAULT_DIR = 'config/iikiti';
	public const MANIFEST_FILE = 'iikiti-config.yaml';

	public function __construct(
		private readonly ConfigCodecRegistry $codecs,
		private readonly ?SiteRepository $sites = null,
	) {
	}

	/**
	 * Writes `iikiti-config.yaml`, per-item deterministic YAML files, and JSON
	 * Schemas for the selected types/sites.
	 *
	 * @param list<string>|null $types
	 *
	 * @return array{exported: int, schemas: int, dir: string}
	 */
	public function export(string $dir, ?array $types = null, ?string $siteFilter = null): array
	{
		if (!is_dir($dir) && !mkdir($dir, 0o775, true) && !is_dir($dir)) {
			throw new \RuntimeException(sprintf('Unable to create config directory "%s".', $dir));
		}

		$eligible = $this->codecs->getGitOpsEligible();
		$selectedTypes = null !== $types && [] !== $types ?
			array_values(array_intersect($types, array_keys($eligible))) :
			array_keys($eligible);

		$siteAliases = [];
		$siteObjects = $this->sites instanceof SiteRepository ? $this->sites->findAll() : [];
		foreach ($siteObjects as $site) {
			if (null === $site->getUuid()) {
				continue;
			}
			$alias = $this->siteAlias($site);
			if (null !== $siteFilter && $siteFilter !== $alias && $siteFilter !== strtolower($site->getUuid())) {
				continue;
			}
			$siteAliases[$alias] = strtolower($site->getUuid());
		}
		ksort($siteAliases, SORT_STRING);

		$rootConfig = [
			'managedTypes' => array_fill_keys($selectedTypes, 'git'),
			'sites' => $siteAliases,
			'version' => 1,
		];
		file_put_contents($dir.'/'.self::MANIFEST_FILE, CanonicalSerializer::dumpYaml($rootConfig));

		$schemaDir = $dir.'/schema';
		if (!is_dir($schemaDir) && !mkdir($schemaDir, 0o775, true) && !is_dir($schemaDir)) {
			throw new \RuntimeException(sprintf('Unable to create schema directory "%s".', $schemaDir));
		}

		$schemaCount = 0;
		$exportedCount = 0;
		$aliasByUuid = array_flip($siteAliases);

		foreach ($selectedTypes as $type) {
			$this->assertSafePathSegment($type, 'config type');
			$codec = $eligible[$type];
			$schemaJson = json_encode(
				CanonicalSerializer::canonicalize($codec->getJsonSchema()),
				JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
			)."\n";
			file_put_contents(sprintf('%s/%s.schema.json', $schemaDir, $type), $schemaJson);
			++$schemaCount;

			$globalTypeDir = $dir.'/global/'.$type;
			if (is_dir($globalTypeDir)) {
				$staleFiles = glob($globalTypeDir.'/*.yaml');
				foreach (false !== $staleFiles ? $staleFiles : [] as $staleFile) {
					@unlink($staleFile);
				}
			}

			$entities = ConfigScope::GLOBAL === $codec->getScope() ?
				$codec->list(null) :
				$this->listForSites($codec, $siteObjects, $siteFilter);

			foreach ($entities as $entity) {
				$item = $codec->normalize($entity);
				$siteSegment = ConfigRef::GLOBAL_SITE_KEY === $item->siteKey ?
					'global' :
					($aliasByUuid[$item->siteKey] ?? $item->siteKey);
				$this->assertSafePathSegment($siteSegment, 'site directory');
				$subDir = ConfigRef::GLOBAL_SITE_KEY === $item->siteKey ?
					$dir.'/global/'.$type :
					$dir.'/sites/'.$siteSegment.'/'.$type;

				if (!is_dir($subDir) && !mkdir($subDir, 0o775, true) && !is_dir($subDir)) {
					throw new \RuntimeException(sprintf('Unable to create directory "%s".', $subDir));
				}

				$filename = CanonicalSerializer::stableFilename($item->key, $item->displayKey);
				$realRoot = realpath($dir);
				$realSub = realpath($subDir);
				if (false !== $realRoot && false !== $realSub && !str_starts_with($realSub.DIRECTORY_SEPARATOR, rtrim($realRoot, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR)) {
					throw new \InvalidArgumentException(sprintf('Export directory "%s" escapes root "%s".', $subDir, $dir));
				}
				file_put_contents($subDir.'/'.$filename, CanonicalSerializer::dumpYaml($item->toManifestArray()));
				++$exportedCount;
			}
		}

		return ['exported' => $exportedCount, 'schemas' => $schemaCount, 'dir' => $dir];
	}

	/**
	 * Loads and safely parses all manifest YAML files under `$dir`.
	 *
	 * @return array{config: array<string, mixed>, items: list<ConfigItem>}
	 */
	public function load(string $dir): array
	{
		$realRoot = realpath($dir);
		if (false === $realRoot || !is_dir($realRoot)) {
			throw new \InvalidArgumentException(sprintf('Config directory "%s" does not exist.', $dir));
		}

		$manifestPath = $realRoot.'/'.self::MANIFEST_FILE;
		$config = is_file($manifestPath) ?
			CanonicalSerializer::parseYamlFile($manifestPath, $realRoot) :
			['version' => 1, 'managedTypes' => [], 'sites' => []];

		$items = [];
		$seenKeys = [];
		$fileCount = 0;

		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator($realRoot, \FilesystemIterator::SKIP_DOTS),
		);

		/** @var \SplFileInfo $file */
		foreach ($iterator as $file) {
			if (!$file->isFile() || !str_ends_with($file->getFilename(), '.yaml')) {
				continue;
			}
			if ($file->getPathname() === $manifestPath) {
				continue;
			}
			if (++$fileCount > CanonicalSerializer::MAX_FILES) {
				throw new \InvalidArgumentException(sprintf('Config directory "%s" exceeds the %d file limit.', $dir, CanonicalSerializer::MAX_FILES));
			}

			$data = CanonicalSerializer::parseYamlFile($file->getPathname(), $realRoot);
			$type = is_string($data['type'] ?? null) ? $data['type'] : '';
			$key = is_string($data['key'] ?? null) ? $data['key'] : '';
			$displayKey = is_string($data['displayKey'] ?? null) ? $data['displayKey'] : $key;
			$siteKey = is_string($data['siteKey'] ?? null) ? $data['siteKey'] : ConfigRef::GLOBAL_SITE_KEY;
			$payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];
			$secretRefs = is_array($data['secretRefs'] ?? null) ?
				array_values(array_filter($data['secretRefs'], 'is_string')) :
				[];

			if ('' === $type || '' === $key) {
				throw new \InvalidArgumentException(sprintf('Manifest "%s" is missing required "type" or "key".', $file->getPathname()));
			}

			$item = ConfigItem::fromPayload($type, $key, $displayKey, $siteKey, $payload, $secretRefs);
			if (isset($seenKeys[$item->compositeKey()])) {
				throw new \InvalidArgumentException(sprintf('Duplicate config manifest key "%s" in "%s".', $item->compositeKey(), $file->getPathname()));
			}
			$seenKeys[$item->compositeKey()] = true;
			$items[] = $item;
		}

		usort($items, static fn (ConfigItem $a, ConfigItem $b): int => $a->compositeKey() <=> $b->compositeKey());

		return ['config' => $config, 'items' => $items];
	}

	/**
	 * Loads current DB items for the specified types.
	 *
	 * @param list<string> $types
	 *
	 * @return list<ConfigItem>
	 */
	public function loadCurrentItems(array $types): array
	{
		$items = [];
		foreach ($types as $type) {
			$codec = $this->codecs->get($type);
			if (null === $codec || !$codec->isGitOpsEligible()) {
				continue;
			}
			foreach ($codec->list(null) as $entity) {
				$items[] = $codec->normalize($entity);
			}
		}

		return $items;
	}

	/** @return array<string, int> lowercase site UUID => numeric site ID */
	public function siteIdByUuid(): array
	{
		$map = [];
		if (!$this->sites instanceof SiteRepository) {
			return $map;
		}
		foreach ($this->sites->findAll() as $site) {
			if (null !== $site->getId() && null !== $site->getUuid()) {
				$map[strtolower($site->getUuid())] = (int) $site->getId();
			}
		}

		return $map;
	}

	/**
	 * @param list<Site> $sites
	 *
	 * @return list<object>
	 */
	private function listForSites(ConfigCodecInterface $codec, array $sites, ?string $siteFilter): array
	{
		$collected = [];
		foreach ($sites as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$alias = $this->siteAlias($site);
			$uuid = strtolower($site->getUuid() ?? '');
			if (null !== $siteFilter && $siteFilter !== $alias && $siteFilter !== $uuid) {
				continue;
			}
			foreach ($codec->list($site) as $entity) {
				$collected[] = $entity;
			}
		}

		return $collected;
	}

	private function siteAlias(Site $site): string
	{
		$name = $site->getProperties()->get('name')?->getValue();
		$raw = is_string($name) && '' !== trim($name) ? $name : 'site-'.$site->getId();
		$slug = strtolower(trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $raw) ?? '', '-'));

		return '' !== $slug ? $slug : 'site-'.$site->getId();
	}

	private function assertSafePathSegment(string $segment, string $label): void
	{
		if (1 !== preg_match('/^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$/', $segment) || str_contains($segment, '..')) {
			throw new \InvalidArgumentException(sprintf('Unsafe %s path segment "%s".', $label, $segment));
		}
	}
}
