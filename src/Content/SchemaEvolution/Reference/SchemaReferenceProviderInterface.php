<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Extensible provider that discovers references to a {@see ContentTypeDefinition}
 * (`ct_<slug>`) and its fields for schema impact analysis and drift checking.
 */
#[AutoconfigureTag('iikiti.content_schema.reference_provider')]
interface SchemaReferenceProviderInterface
{
	public function getKey(): string;

	/**
	 * @param list<string> $affectedFields
	 *
	 * @return array{
	 *   references: list<array<string, mixed>>,
	 *   truncated: bool,
	 *   fieldReferenceCounts: array<string, int>
	 * }
	 */
	public function findReferences(ContentTypeDefinition $ct, array $affectedFields = []): array;
}
