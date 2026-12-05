<?php

declare(strict_types=1);

namespace iikiti\CMS\Forms\Template;

final readonly class FormEmailTemplateDescriptor
{
	public function __construct(
		public string $key,
		public string $label,
		public string $description,
		public ?string $htmlTemplate = null,
		public ?string $textTemplate = null,
		public string $defaultSubject = 'New submission: {{ form_title }}',
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'description' => $this->description,
			'supportsHtml' => null !== $this->htmlTemplate,
			'supportsText' => null !== $this->textTemplate,
			'defaultSubject' => $this->defaultSubject,
		];
	}
}
