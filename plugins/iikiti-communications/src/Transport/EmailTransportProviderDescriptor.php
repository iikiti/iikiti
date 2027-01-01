<?php

declare(strict_types=1);

namespace iikiti\Extension\Communications\Transport;

/**
 * UI and API metadata descriptor for an EmailTransportProviderInterface implementation.
 */
final readonly class EmailTransportProviderDescriptor
{
	/**
	 * @param list<EmailTransportFieldDescriptor> $configFields
	 * @param list<EmailTransportFieldDescriptor> $secretFields
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $description,
		public ?string $pluginSlug,
		public string $authType,
		public ?string $connectedAccountProviderKey = null,
		public bool $supportsWebhooks = false,
		public string $webhookHelp = '',
		public array $configFields = [],
		public array $secretFields = [],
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
			'description' => $this->description,
			'pluginSlug' => $this->pluginSlug,
			'authType' => $this->authType,
			'connectedAccountProviderKey' => $this->connectedAccountProviderKey,
			'supportsWebhooks' => $this->supportsWebhooks,
			'webhookHelp' => $this->webhookHelp,
			'configFields' => array_map(static fn (EmailTransportFieldDescriptor $f): array => $f->toArray(), $this->configFields),
			'secretFields' => array_map(static fn (EmailTransportFieldDescriptor $f): array => $f->toArray(), $this->secretFields),
		];
	}
}
