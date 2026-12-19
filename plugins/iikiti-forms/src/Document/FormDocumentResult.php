<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Document;

use iikiti\Extension\Forms\Entity\FormSubmissionDocument;

final readonly class FormDocumentResult
{
	public function __construct(
		public FormSubmissionDocument $document,
		public string $bytes,
		public ?string $rawDownloadToken = null,
	) {
	}
}
