<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Service;

use iikiti\Extension\Forms\Entity\FormDraft;

final readonly class FormDraftSaveResult
{
	public function __construct(
		public FormDraft $draft,
		public string $rawToken,
	) {
	}
}
