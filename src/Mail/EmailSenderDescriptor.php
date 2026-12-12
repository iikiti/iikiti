<?php

declare(strict_types=1);

namespace iikiti\CMS\Mail;

final readonly class EmailSenderDescriptor
{
	public const string KEY_PATTERN = '/^[a-z][a-z0-9_.]{2,63}$/';

	/**
	 * @param array<string, array{type: string, label?: string, required?: bool, itemFields?: array<string, string>}> $variables
	 * @param array<string, mixed>                                                                                    $sampleContext
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $ownerPlugin,
		public EmailCategory $category,
		public bool $critical,
		public array $variables,
		public string $defaultSubject,
		public string $defaultTextTemplate,
		public ?string $defaultHtmlTemplate = null,
		public array $sampleContext = [],
	) {
		if (1 !== preg_match(self::KEY_PATTERN, $key)) {
			throw new \InvalidArgumentException(sprintf('Invalid email sender key "%s". Must match %s.', $key, self::KEY_PATTERN));
		}
		if ('' === trim($label)) {
			throw new \InvalidArgumentException(sprintf('Email sender "%s" must have a non-empty label.', $key));
		}
		if ('' === trim($defaultTextTemplate)) {
			throw new \InvalidArgumentException(sprintf('Email sender "%s" must declare a defaultTextTemplate.', $key));
		}
	}
}
