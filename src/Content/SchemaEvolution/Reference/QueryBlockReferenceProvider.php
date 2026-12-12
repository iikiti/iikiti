<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Reference;

use iikiti\CMS\Content\SchemaEvolution\QueryBlockReferenceScanner;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;

final readonly class QueryBlockReferenceProvider implements SchemaReferenceRewriterInterface
{
	public function __construct(
		private QueryBlockReferenceScanner $scanner,
		private BlockReferenceRewriter $rewriter,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'query_blocks';
	}

	#[\Override]
	public function findReferences(ContentTypeDefinition $ct, array $affectedFields = []): array
	{
		return $this->scanner->scan($ct, $affectedFields);
	}

	#[\Override]
	public function rewriteReferences(ContentTypeDefinition $ct, array $operations, string $mode, ?User $actor, int $runId): array
	{
		return $this->rewriter->rewrite($ct, $operations, $mode, $actor, $runId);
	}
}
