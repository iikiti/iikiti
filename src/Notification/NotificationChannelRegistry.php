<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\Entity\Object\Site;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class NotificationChannelRegistry
{
	/** @var array<string, NotificationChannelInterface> */
	private array $channels = [];

	/**
	 * @param iterable<NotificationChannelInterface> $channels
	 */
	public function __construct(
		#[AutowireIterator('iikiti.notification.channel')]
		iterable $channels = [],
	) {
		foreach ($channels as $channel) {
			$this->channels[$channel->getKey()] = $channel;
		}
	}

	public function get(string $key): ?NotificationChannelInterface
	{
		return $this->channels[$key] ?? null;
	}

	public function has(string $key): bool
	{
		return isset($this->channels[$key]);
	}

	/**
	 * @return list<NotificationChannelInterface>
	 */
	public function all(): array
	{
		return array_values($this->channels);
	}

	/**
	 * @return list<NotificationChannelInterface>
	 */
	public function availableForSite(?Site $site): array
	{
		$available = [];
		foreach ($this->channels as $channel) {
			if ($channel->isAvailableForSite($site)) {
				$available[] = $channel;
			}
		}

		return $available;
	}
}
