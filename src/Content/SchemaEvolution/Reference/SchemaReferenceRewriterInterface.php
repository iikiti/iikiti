<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;

/**
 * Optional extension for {@see SchemaReferenceProviderInterface} implementations
 * that support opt-in automatic reference rewriting on field rename/drop.
 */
interface SchemaReferenceRewriterInterface extends SchemaReferenceProviderInterface
{
	public const MODE_NONE = 'none';
	public const MODE_DRAFT_ONLY = 'draft_only';
	public const MODE_DRAFT_AND_PUBLISHED = 'draft_and_published';

	/** @var list<string> */
	public const MODES = [
		self::MODE_NONE,
		self::MODE_DRAFT_ONLY,
		self::MODE_DRAFT_AND_PUBLISHED,
	];

	/**
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return array{
	 *   rewritten: int,
	 *   skipped: int,
	 *   details: list<array<string, mixed>>
	 * }
	 */
	public function rewriteReferences(
		ContentTypeDefinition $ct,
		array $operations,
		string $mode,
		?User $actor,
		int $runId,
	): array;
}
