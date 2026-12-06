<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Programmatic;

/**
 * Ephemeral, code-defined form specification that uses the iikiti-forms
 * validation, token, spam-screening, and rendering pipeline without
 * requiring a persisted FormDefinition row in the database.
 */
final readonly class FormSpec
{
	/**
	 * @param list<array<string, mixed>> $fieldsSchema
	 * @param array<string, mixed>       $spamConfig
	 * @param array<string, mixed>       $a11yConfig
	 */
	public function __construct(
		public int $siteId,
		public string $slug,
		public string $title,
		public array $fieldsSchema,
		public array $spamConfig = [],
		public array $a11yConfig = [],
		public bool $ajaxEnabled = true,
		public ?string $submitUrl = null,
		public ?string $bootstrapUrl = null,
	) {
	}
}
