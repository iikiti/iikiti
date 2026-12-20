<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

/**
 * Metadata and default per-channel cadences for a notification category.
 */
final readonly class NotificationCategoryDefinition
{
	/**
	 * @param array<string, NotificationCadence> $defaultChannels
	 */
	public function __construct(
		public string $key,
		public string $label,
		public string $description,
		public string $group = 'General',
		public array $defaultChannels = [
			'in_app' => NotificationCadence::Instant,
			'email' => NotificationCadence::Instant,
			'web_push' => NotificationCadence::Off,
		],
	) {
	}

	public function defaultCadenceForChannel(string $channel): NotificationCadence
	{
		return $this->defaultChannels[$channel] ?? NotificationCadence::Off;
	}

	/** @return array<string, mixed> */
	public function toArray(): array
	{
		$defaults = [];
		foreach ($this->defaultChannels as $ch => $cadence) {
			$defaults[$ch] = $cadence->value;
		}

		return [
			'key' => $this->key,
			'label' => $this->label,
			'description' => $this->description,
			'group' => $this->group,
			'defaultChannels' => $defaults,
		];
	}
}
