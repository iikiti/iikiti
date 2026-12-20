<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class NotificationCategoryRegistry
{
	/** @var array<string, NotificationCategoryDefinition> */
	private array $categories = [];

	/**
	 * @param iterable<NotificationCategoryProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.notification.category_provider')]
		iterable $providers = [],
	) {
		foreach ($providers as $provider) {
			foreach ($provider->getNotificationCategories() as $category) {
				$this->categories[$category->key] = $category;
			}
		}
	}

	public function get(string $key): ?NotificationCategoryDefinition
	{
		return $this->categories[$key] ?? null;
	}

	public function has(string $key): bool
	{
		return isset($this->categories[$key]);
	}

	/**
	 * @return list<NotificationCategoryDefinition>
	 */
	public function all(): array
	{
		return array_values($this->categories);
	}
}
