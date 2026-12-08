<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

final readonly class SettingsField
{
	/** @var list<string> */
	public const ALLOWED_TYPES = [
		'string',
		'text',
		'int',
		'float',
		'bool',
		'select',
		'multiselect',
		'list',
		'json',
		'secret',
		'media',
		'email',
		'url',
	];

	public bool $sensitive;

	/**
	 * @param list<array{value:string,label:string}>|null $options
	 * @param array<string,mixed>|null                    $visibleWhen
	 */
	public function __construct(
		public string $key,
		public string $type,
		public string $label,
		public ?string $description = null,
		public mixed $default = null,
		public bool $required = false,
		bool $sensitive = false,
		public int|float|null $min = null,
		public int|float|null $max = null,
		public ?array $options = null,
		public string $section = 'general',
		public int $order = 100,
		public bool $readOnly = false,
		public ?array $visibleWhen = null,
	) {
		$this->sensitive = $sensitive || 'secret' === $type;
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'type' => $this->type,
			'label' => $this->label,
			'description' => $this->description,
			'default' => $this->sensitive ? null : $this->default,
			'required' => $this->required,
			'sensitive' => $this->sensitive,
			'min' => $this->min,
			'max' => $this->max,
			'options' => $this->options,
			'section' => $this->section,
			'order' => $this->order,
			'readOnly' => $this->readOnly,
			'visibleWhen' => $this->visibleWhen,
		];
	}

	/**
	 * @param array<string,mixed> $raw
	 */
	public static function fromArray(array $raw): self
	{
		$key = is_string($raw['key'] ?? null) ? trim($raw['key']) : '';
		$type = is_string($raw['type'] ?? null) && in_array($raw['type'], self::ALLOWED_TYPES, true) ? $raw['type'] : 'string';
		$label = is_string($raw['label'] ?? null) && '' !== trim($raw['label']) ? trim($raw['label']) : $key;

		$options = null;
		if (is_array($raw['options'] ?? null)) {
			$options = [];
			foreach ($raw['options'] as $opt) {
				if (is_array($opt) && isset($opt['value'])) {
					$options[] = [
						'value' => (string) $opt['value'],
						'label' => is_string($opt['label'] ?? null) ? $opt['label'] : (string) $opt['value'],
					];
				} elseif (is_string($opt)) {
					$options[] = ['value' => $opt, 'label' => $opt];
				}
			}
		}

		return new self(
			key: $key,
			type: $type,
			label: $label,
			description: is_string($raw['description'] ?? null) ? $raw['description'] : null,
			default: $raw['default'] ?? null,
			required: (bool) ($raw['required'] ?? false),
			sensitive: (bool) ($raw['sensitive'] ?? false),
			min: is_int($raw['min'] ?? null) || is_float($raw['min'] ?? null) ? $raw['min'] : null,
			max: is_int($raw['max'] ?? null) || is_float($raw['max'] ?? null) ? $raw['max'] : null,
			options: $options,
			section: is_string($raw['section'] ?? null) && '' !== trim($raw['section']) ? trim($raw['section']) : 'general',
			order: is_int($raw['order'] ?? null) ? $raw['order'] : 100,
			readOnly: (bool) ($raw['readOnly'] ?? false),
			visibleWhen: is_array($raw['visibleWhen'] ?? null) ? $raw['visibleWhen'] : null,
		);
	}
}
