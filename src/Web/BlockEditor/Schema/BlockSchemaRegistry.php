<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Schema;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Coordinates registered {@see BlockSchemaContributorInterface} implementations
 * across pre-render JSON-LD collection, Microdata attribute resolution, and
 * save-time validation.
 */
final class BlockSchemaRegistry
{
	/** @var list<string> */
	private const ALLOWED_MICRODATA_ATTRS = ['itemscope', 'itemtype', 'itemprop', 'itemid', 'itemref'];

	/** @var list<BlockSchemaContributorInterface> */
	private array $contributors = [];

	/**
	 * @param iterable<BlockSchemaContributorInterface> $contributors
	 */
	public function __construct(
		#[AutowireIterator('iikiti.cms.block_schema_contributor')]
		iterable $contributors = [],
	) {
		foreach ($contributors as $contributor) {
			$this->contributors[] = $contributor;
		}
	}

	public function hasContributors(): bool
	{
		return [] !== $this->contributors;
	}

	/**
	 * Walk all region trees (including dynamic block children) and collect
	 * block-level JSON-LD `@graph` nodes before `<head>` contributors run.
	 *
	 * @param array<string, list<array<string, mixed>>> $regionTrees
	 * @param array<string, list<array<string, mixed>>> $dynamicBlocks
	 */
	public function collectFromRegionTrees(
		array $regionTrees,
		?Site $site,
		?DbObject $object,
		BlockStructuredDataCollector $collector,
		array $dynamicBlocks = [],
	): void {
		if ([] === $this->contributors) {
			return;
		}

		$walk = function (array $nodes) use (&$walk, $site, $object, $collector, $dynamicBlocks): void {
			foreach ($nodes as $node) {
				if (!is_array($node)) {
					continue;
				}
				foreach ($this->contributors as $contributor) {
					try {
						foreach ($contributor->extractJsonLdNodes($node, $site, $object) as $jsonLd) {
							$collector->addNode($jsonLd);
						}
					} catch (\Throwable) {
						// Fail-safe: a throwing schema contributor must not break page rendering.
					}
				}

				$children = $node['children'] ?? [];
				if (($node['type'] ?? '') === 'dynamic') {
					$dynamicId = (string) ($node['id'] ?? '');
					$children = $dynamicBlocks[$dynamicId] ?? $children;
				}
				if (is_array($children) && [] !== $children) {
					$walk($children);
				}
			}
		};

		foreach ($regionTrees as $tree) {
			$walk($tree);
		}
	}

	/**
	 * @param array<string, mixed> $node
	 *
	 * @return array<string, string>
	 */
	public function resolveMicrodataAttributes(array $node, ?Site $site, ?DbObject $object): array
	{
		if ([] === $this->contributors) {
			return [];
		}

		$merged = [];
		foreach ($this->contributors as $contributor) {
			try {
				foreach ($contributor->resolveMicrodataAttributes($node, $site, $object) as $attr => $val) {
					$lower = strtolower(trim($attr));
					if (in_array($lower, self::ALLOWED_MICRODATA_ATTRS, true)) {
						$merged[$lower] = $val;
					}
				}
			} catch (\Throwable) {
				// Fail-safe.
			}
		}

		return $merged;
	}

	/**
	 * @param array<string, mixed> $node
	 *
	 * @return list<string>
	 */
	public function validateBlockSchema(array $node, ?Site $site): array
	{
		$errors = [];
		foreach ($this->contributors as $contributor) {
			foreach ($contributor->validateBlockSchema($node, $site) as $error) {
				$errors[] = $error;
			}
		}

		return $errors;
	}
}
