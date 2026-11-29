<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

enum EmbeddingPurpose: string
{
	case Document = 'document';
	case Query = 'query';
}
