<?php

declare(strict_types=1);

namespace iikiti\CMS\Settings\Schema;

final readonly class SettingsSection
{
	public function __construct(
		public string $key,
		public string $label,
		public ?string $description = null,
		public int $order = 100,
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'description' => $this->description,
			'order' => $this->order,
		];
	}

	/**
	 * @param array<string,mixed> $raw
	 */
	public static function fromArray(array $raw): self
	{
		$key = is_string($raw['key'] ?? null) ? trim($raw['key']) : 'general';
		$label = is_string($raw['label'] ?? null) && '' !== trim($raw['label']) ? trim($raw['label']) : ucfirst($key);

		return new self(
			key: $key,
			label: $label,
			description: is_string($raw['description'] ?? null) ? $raw['description'] : null,
			order: is_int($raw['order'] ?? null) ? $raw['order'] : 100,
		);
	}
}
