<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Message;

final readonly class EmbedSearchObject
{
	public function __construct(
		public string $indexSlug,
		public string $objectType,
		public int|string $objectId,
		public bool $force = false,
	) {
	}
}
