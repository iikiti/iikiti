<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\Embedding;

final class EmbeddingProviderException extends \RuntimeException
{
	public function __construct(
		string $message,
		public readonly bool $retryable = false,
		int $code = 0,
		?\Throwable $previous = null,
	) {
		parent::__construct($message, $code, $previous);
	}
}
