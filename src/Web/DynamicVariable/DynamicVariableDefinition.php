<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\DynamicVariable;

/**
 * Describes a single dynamic variable token (e.g. `{{business.primary.phone}}`)
 * available for insertion in block editor text/settings fields and resolved at
 * render time.
 */
final readonly class DynamicVariableDefinition
{
	/**
	 * @param list<string> $supportedFormats
	 */
	public function __construct(
		public string $namespace,
		public string $key,
		public string $label,
		public string $group = 'General',
		public string $description = '',
		public array $supportedFormats = ['plain'],
		public string $exampleValue = '',
	) {
	}

	public function fullKey(): string
	{
		return $this->namespace.'.'.$this->key;
	}

	public function token(?string $format = null): string
	{
		$normalizedFormat = null !== $format ? trim($format) : '';
		if ('' === $normalizedFormat || 'plain' === $normalizedFormat) {
			return '{{'.$this->fullKey().'}}';
		}

		return '{{'.$this->fullKey().'|'.$normalizedFormat.'}}';
	}

	/**
	 * @return array{
	 *     namespace: string,
	 *     key: string,
	 *     fullKey: string,
	 *     token: string,
	 *     label: string,
	 *     group: string,
	 *     description: string,
	 *     supportedFormats: list<string>,
	 *     exampleValue: string
	 * }
	 */
	public function toArray(): array
	{
		return [
			'namespace' => $this->namespace,
			'key' => $this->key,
			'fullKey' => $this->fullKey(),
			'token' => $this->token(),
			'label' => $this->label,
			'group' => $this->group,
			'description' => $this->description,
			'supportedFormats' => $this->supportedFormats,
			'exampleValue' => $this->exampleValue,
		];
	}
}
