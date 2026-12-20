<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extensible contract implemented by core and plugins to contribute outgoing
 * cross-entity dependency edges to the unified `entity_references` index.
 */
#[AutoconfigureTag('iikiti.content.reference_contributor')]
interface ReferenceContributorInterface
{
	public function getKey(): string;

	/**
	 * Plugin slug for activation gating, or null for core contributors.
	 */
	public function getPluginSlug(): ?string;

	/**
	 * Canonical source entity types emitted by this contributor.
	 *
	 * @return list<string>
	 */
	public function getSupportedSourceTypes(): array;

	/**
	 * Doctrine entity classes observed by `EntityReferenceSyncSubscriber`.
	 * Keeping this on the contributor prevents core from hardcoding optional plugin classes.
	 *
	 * @return list<class-string>
	 */
	public function getSourceEntityClasses(): array;

	/**
	 * Maps a Doctrine entity instance (including child entities such as
	 * `NavigationMenuItem` -> `navigation_menu` or `PipelineVersion` -> `pipeline`)
	 * to the owning source tuple, or null if not owned by this contributor.
	 *
	 * @return ?array{sourceType: string, sourceId: string, siteId: int}
	 */
	public function resolveEntitySource(object $entity): ?array;

	/**
	 * Extracts all outgoing dependency edges for a single source entity.
	 *
	 * @return list<ExtractedReference>
	 */
	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array;

	/**
	 * Yields keyset-paginated source tuples for `iikiti:references:rebuild`.
	 *
	 * @return iterable<array{sourceType: string, sourceId: string, siteId: int}>
	 */
	public function iterateSourceIds(?int $siteId = null): iterable;
}
