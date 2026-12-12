<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentOptimization\StructuredData\Vocabulary;

/**
 * Lazy-loaded, OPcache-friendly registry of all Schema.org types, sub-types,
 * properties, enumerations, and Google Search Structured Data extensions.
 */
final class SchemaVocabularyRegistry
{
	/** @var array<string, mixed>|null */
	private ?array $meta = null;

	/** @var array<string, array{parents:list<string>,subTypes:list<string>,label:string,comment:string,supersededBy:?string}>|null */
	private ?array $types = null;

	/** @var array<string, array{domains:list<string>,ranges:list<string>,label:string,comment:string,supersededBy:?string,formatHint:?string}>|null */
	private ?array $properties = null;

	/** @var array<string, list<string>>|null */
	private ?array $enumerations = null;

	/** @var array<string, list<string>>|null */
	private ?array $domainPropertyIndex = null;

	public function __construct(
		private readonly string $schemaResourceDir = __DIR__.'/../../../resources/schema',
	) {
	}

	/** @return array<string, mixed> */
	public function metadata(): array
	{
		if (null === $this->meta) {
			$this->meta = $this->loadShard('meta.php');
		}

		return $this->meta;
	}

	public function hasType(string $type): bool
	{
		$google = GoogleSchemaExtensions::all();
		if (isset($google[$type])) {
			return true;
		}
		$types = $this->types();

		return isset($types[$type]);
	}

	public function resolveBaseType(string $type): string
	{
		$google = GoogleSchemaExtensions::all();

		return $google[$type]['baseType'] ?? $type;
	}

	/** @return array{parents:list<string>,subTypes:list<string>,label:string,comment:string,supersededBy:?string}|null */
	public function getType(string $type): ?array
	{
		$base = $this->resolveBaseType($type);
		$types = $this->types();

		return $types[$base] ?? null;
	}

	/**
	 * Returns the type itself plus all ancestor types via BFS (cycle-safe).
	 *
	 * @return list<string>
	 */
	public function getAncestors(string $type): array
	{
		$base = $this->resolveBaseType($type);
		$types = $this->types();
		if (!isset($types[$base])) {
			return [];
		}

		$visited = [$base => true];
		$queue = [$base];
		$result = [];

		while ([] !== $queue) {
			$current = array_shift($queue);
			$result[] = $current;
			foreach ($types[$current]['parents'] ?? [] as $parent) {
				if (!isset($visited[$parent]) && isset($types[$parent])) {
					$visited[$parent] = true;
					$queue[] = $parent;
				}
			}
		}

		return $result;
	}

	/**
	 * Returns all direct + inherited properties for a Schema.org or Google type,
	 * annotated with `googleRequired` and `googleRecommended` flags.
	 *
	 * @return array<string, array{
	 *     name: string,
	 *     label: string,
	 *     comment: string,
	 *     ranges: list<string>,
	 *     formatHint: ?string,
	 *     supersededBy: ?string,
	 *     googleRequired: bool,
	 *     googleRecommended: bool
	 * }>
	 */
	public function getPropertiesForType(string $type): array
	{
		$google = GoogleSchemaExtensions::all()[$type] ?? null;
		$requiredSet = array_flip($google['required'] ?? []);
		$recommendedSet = array_flip($google['recommended'] ?? []);

		$ancestors = $this->getAncestors($type);
		$index = $this->domainPropertyIndex();
		$allProps = $this->properties();

		$collected = [];
		foreach ($ancestors as $ancestor) {
			foreach ($index[$ancestor] ?? [] as $propName) {
				if (isset($collected[$propName]) || !isset($allProps[$propName])) {
					continue;
				}
				$p = $allProps[$propName];
				$collected[$propName] = [
					'name' => $propName,
					'label' => $p['label'],
					'comment' => $p['comment'],
					'ranges' => $p['ranges'],
					'formatHint' => $p['formatHint'],
					'supersededBy' => $p['supersededBy'],
					'googleRequired' => isset($requiredSet[$propName]),
					'googleRecommended' => isset($recommendedSet[$propName]),
				];
			}
		}

		uasort($collected, static function (array $a, array $b): int {
			$aScore = ($a['googleRequired'] ? 2 : 0) + ($a['googleRecommended'] ? 1 : 0);
			$bScore = ($b['googleRequired'] ? 2 : 0) + ($b['googleRecommended'] ? 1 : 0);
			if ($aScore !== $bScore) {
				return $bScore <=> $aScore;
			}

			return strcmp($a['name'], $b['name']);
		});

		return $collected;
	}

	/**
	 * @return list<array{type:string,label:string,comment:string,isGoogleExtension:bool}>
	 */
	public function searchTypes(string $query, int $limit = 40): array
	{
		$q = strtolower(trim($query));
		$results = [];
		$seen = [];

		foreach (GoogleSchemaExtensions::all() as $gType => $meta) {
			if ('' === $q || str_contains(strtolower($gType), $q) || str_contains(strtolower($meta['label']), $q)) {
				$results[] = [
					'type' => $gType,
					'label' => $meta['label'],
					'comment' => $meta['description'],
					'isGoogleExtension' => true,
				];
				$seen[$gType] = true;
			}
		}

		foreach ($this->types() as $typeName => $meta) {
			if (isset($seen[$typeName])) {
				continue;
			}
			if ('' === $q || str_contains(strtolower($typeName), $q) || str_contains(strtolower($meta['label']), $q)) {
				$results[] = [
					'type' => $typeName,
					'label' => $meta['label'],
					'comment' => $meta['comment'],
					'isGoogleExtension' => false,
				];
				if (count($results) >= $limit) {
					break;
				}
			}
		}

		return array_slice($results, 0, max(1, $limit));
	}

	/** @return list<string> */
	public function getEnumerationValues(string $enumType): array
	{
		if (null === $this->enumerations) {
			/** @var array<string, list<string>> $loaded */
			$loaded = $this->loadShard('enumerations.php');
			$this->enumerations = $loaded;
		}

		return $this->enumerations[$enumType] ?? [];
	}

	/** @return array<string, array{parents:list<string>,subTypes:list<string>,label:string,comment:string,supersededBy:?string}> */
	private function types(): array
	{
		if (null === $this->types) {
			/** @var array<string, array{parents:list<string>,subTypes:list<string>,label:string,comment:string,supersededBy:?string}> $loaded */
			$loaded = $this->loadShard('types.php');
			$this->types = $loaded;
		}

		return $this->types;
	}

	/** @return array<string, array{domains:list<string>,ranges:list<string>,label:string,comment:string,supersededBy:?string,formatHint:?string}> */
	private function properties(): array
	{
		if (null === $this->properties) {
			/** @var array<string, array{domains:list<string>,ranges:list<string>,label:string,comment:string,supersededBy:?string,formatHint:?string}> $loaded */
			$loaded = $this->loadShard('properties.php');
			$this->properties = $loaded;
		}

		return $this->properties;
	}

	/** @return array<string, list<string>> */
	private function domainPropertyIndex(): array
	{
		if (null === $this->domainPropertyIndex) {
			$index = [];
			foreach ($this->properties() as $propName => $meta) {
				foreach ($meta['domains'] as $domain) {
					$index[$domain][] = $propName;
				}
			}
			$this->domainPropertyIndex = $index;
		}

		return $this->domainPropertyIndex;
	}

	/** @return array<string, mixed> */
	private function loadShard(string $filename): array
	{
		$path = $this->schemaResourceDir.'/'.$filename;
		if (!is_file($path)) {
			return [];
		}
		$data = require $path;

		return is_array($data) ? $data : [];
	}
}
