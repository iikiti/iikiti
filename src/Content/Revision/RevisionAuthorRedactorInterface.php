<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Revision;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Implemented by core and plugin revision stores to redact author PII
 * (`author_id`, `author_label`) in the same transaction when a User is removed.
 */
#[AutoconfigureTag('iikiti.cms.revision_author_redactor')]
interface RevisionAuthorRedactorInterface
{
	public function redactAuthor(int|string $userId): int;
}
