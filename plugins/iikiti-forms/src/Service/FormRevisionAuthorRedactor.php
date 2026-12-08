<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\CMS\Content\Revision\RevisionAuthorRedactorInterface;

final readonly class FormRevisionAuthorRedactor implements RevisionAuthorRedactorInterface
{
	public function __construct(
		private FormRevisionService $revisionService,
	) {
	}

	#[\Override]
	public function redactAuthor(int|string $userId): int
	{
		return $this->revisionService->redactAuthor($userId);
	}
}
