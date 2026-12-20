<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Resolves entity IDs and secondary keys (slugs / internal paths) into
 * canonical {@see EntityRef} descriptors in batches to avoid N+1 queries.
 */
#[AutoconfigureTag('iikiti.content.entity_descriptor_resolver')]
interface EntityDescriptorResolverInterface
{
	public function getPluginSlug(): ?string;

	/**
	 * @return list<string>
	 */
	public function getSupportedTypes(): array;

	/**
	 * Batch-loads descriptors for the given IDs without published filtering
	 * so draft targets are distinguished from deleted/missing targets.
	 *
	 * @param list<string> $ids
	 *
	 * @return array<int|string, EntityRef> keyed by entity ID
	 */
	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array;

	/**
	 * Resolves a secondary lookup key (e.g. slug or internal URL path) for a site.
	 */
	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef;
}
