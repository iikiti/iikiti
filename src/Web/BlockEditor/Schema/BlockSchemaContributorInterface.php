<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Schema;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extension point allowing plugins (e.g. `iikiti-content-optimization`) to
 * validate block-level structured data settings, emit HTML Microdata attributes
 * on block wrappers, and contribute JSON-LD `@graph` nodes during a pre-render
 * block-tree pass.
 */
#[AutoconfigureTag('iikiti.cms.block_schema_contributor')]
interface BlockSchemaContributorInterface
{
	/**
	 * Extract JSON-LD `@graph` nodes for a single block node during the
	 * pre-render block-tree pass (independent of fragment cache hits).
	 *
	 * @param array<string, mixed> $node
	 *
	 * @return list<array<string, mixed>>
	 */
	public function extractJsonLdNodes(array $node, ?Site $site, ?DbObject $object): array;

	/**
	 * Resolve HTML Microdata attributes (`itemscope`, `itemtype`, `itemprop`,
	 * etc.) to attach to the block's rendered root element.
	 *
	 * @param array<string, mixed> $node
	 *
	 * @return array<string, string>
	 */
	public function resolveMicrodataAttributes(array $node, ?Site $site, ?DbObject $object): array;

	/**
	 * Validate block-level structured data settings on save.
	 *
	 * @param array<string, mixed> $node
	 *
	 * @return list<string> Human-readable validation error messages (empty when valid)
	 */
	public function validateBlockSchema(array $node, ?Site $site): array;
}
