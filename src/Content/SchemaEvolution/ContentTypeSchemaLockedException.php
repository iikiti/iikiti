<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Thrown when a write targets a CustomContentEntry whose ContentTypeDefinition
 * currently has an active schema migration lock.
 */
final class ContentTypeSchemaLockedException extends HttpException
{
	public function __construct(
		public readonly string $contentTypeSlug,
		public readonly int $activeRunId,
		?\Throwable $previous = null,
	) {
		parent::__construct(
			Response::HTTP_LOCKED,
			sprintf('Content type "%s" is currently locked by schema migration #%d.', $contentTypeSlug, $activeRunId),
			$previous,
		);
	}
}
