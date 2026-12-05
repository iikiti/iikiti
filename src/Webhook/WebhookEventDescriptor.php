<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

/**
 * Neutral value object describing an outbound webhook event type contributed
 * by core or a plugin.
 */
final readonly class WebhookEventDescriptor
{
	/**
	 * @param array<string,mixed> $examplePayload
	 */
	public function __construct(
		public string $eventKey,
		public string $category,
		public string $label,
		public string $description,
		public array $examplePayload = [],
		public bool $defaultEnabled = true,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function toArray(): array
	{
		return [
			'eventKey' => $this->eventKey,
			'category' => $this->category,
			'label' => $this->label,
			'description' => $this->description,
			'examplePayload' => $this->examplePayload,
			'defaultEnabled' => $this->defaultEnabled,
		];
	}
}
