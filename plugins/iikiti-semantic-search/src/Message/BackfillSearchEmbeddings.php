<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Message;

final readonly class BackfillSearchEmbeddings
{
	public function __construct(
		public string $indexSlug,
		public int|string $lastObjectId = 0,
		public int $batchSize = 25,
		public bool $force = false,
		public string $lastObjectType = '',
	) {
	}
}
