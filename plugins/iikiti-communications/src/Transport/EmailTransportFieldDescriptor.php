<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

/**
 * Describes a single configuration or secret field rendered dynamically in the Transports Admin UI.
 */
final readonly class EmailTransportFieldDescriptor
{
	/**
	 * @param list<array{value: string, label: string}> $options
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $type = 'text',
		public bool $required = false,
		public string|int|bool|null $default = null,
		public string $help = '',
		public array $options = [],
		public bool $secret = false,
		public ?string $connectedAccountProvider = null,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toArray(): array
	{
		return [
			'key' => $this->key,
			'label' => $this->label,
			'type' => $this->type,
			'required' => $this->required,
			'default' => $this->default,
			'help' => $this->help,
			'options' => $this->options,
			'secret' => $this->secret,
			'connectedAccountProvider' => $this->connectedAccountProvider,
		];
	}
}
