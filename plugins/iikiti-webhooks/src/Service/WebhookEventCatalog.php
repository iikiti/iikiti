<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\Service;

use iikiti\CMS\Webhook\WebhookEventDescriptor;
use iikiti\CMS\Webhook\WebhookEventProviderInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates built-in and plugin-contributed webhook event descriptors and
 * evaluates wildcard subscription matching.
 */
final readonly class WebhookEventCatalog
{
	/**
	 * @param iterable<WebhookEventProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.webhook.event_provider')]
		private iterable $providers,
	) {
	}

	/**
	 * @return list<WebhookEventDescriptor>
	 */
	public function all(): array
	{
		$byKey = [];
		foreach ($this->providers as $provider) {
			foreach ($provider->getWebhookEvents() as $descriptor) {
				$byKey[$descriptor->eventKey] = $descriptor;
			}
		}

		return array_values($byKey);
	}

	/**
	 * @return array<string,list<array<string,mixed>>>
	 */
	public function groupedByCategory(): array
	{
		$grouped = [];
		foreach ($this->all() as $descriptor) {
			$grouped[$descriptor->category][] = $descriptor->toArray();
		}
		ksort($grouped);

		return $grouped;
	}

	/**
	 * Validates a list of event type patterns (exact keys, `<category>.*`, or `*`).
	 *
	 * @param array<mixed> $patterns
	 *
	 * @return list<string>
	 */
	public function validatePatterns(array $patterns): array
	{
		if ([] === $patterns) {
			throw new \InvalidArgumentException('At least one event type or wildcard pattern is required.');
		}

		$knownKeys = [];
		$knownCategories = [];
		foreach ($this->all() as $descriptor) {
			$knownKeys[$descriptor->eventKey] = true;
			$knownCategories[$descriptor->category] = true;
		}

		$normalized = [];
		foreach ($patterns as $pattern) {
			if (!is_string($pattern)) {
				throw new \InvalidArgumentException('Event type patterns must be strings.');
			}
			$trimmed = trim($pattern);
			if ('' === $trimmed || strlen($trimmed) > 128) {
				throw new \InvalidArgumentException('Invalid event type pattern.');
			}
			if ('*' === $trimmed) {
				$normalized[] = '*';
				continue;
			}
			if (str_ends_with($trimmed, '.*')) {
				$prefix = substr($trimmed, 0, -2);
				if (isset($knownCategories[$prefix]) || 1 === preg_match('/^[a-z][a-z0-9_]{0,63}$/', $prefix)) {
					$normalized[] = $trimmed;
					continue;
				}
				throw new \InvalidArgumentException(sprintf('Unknown event category wildcard "%s".', $trimmed));
			}
			if (!isset($knownKeys[$trimmed]) && 1 !== preg_match('/^[a-z][a-z0-9_.-]{1,126}$/', $trimmed)) {
				throw new \InvalidArgumentException(sprintf('Invalid webhook event type "%s".', $trimmed));
			}
			$normalized[] = $trimmed;
		}

		return array_values(array_unique($normalized));
	}

	/**
	 * Checks whether a subscription's event patterns match a concrete event key.
	 * High-volume unauthenticated events (`firewall.security_event`) are excluded
	 * from the global `*` wildcard and require explicit opt-in (`firewall.security_event`
	 * or `firewall.*`).
	 *
	 * @param list<string> $patterns
	 */
	public function matches(array $patterns, string $eventType): bool
	{
		foreach ($patterns as $pattern) {
			if ($pattern === $eventType) {
				return true;
			}
			if ('*' === $pattern) {
				if (!in_array($eventType, ['firewall.security_event', 'form.submission.marked_spam', 'form.submission.partial_abandoned', 'delivery.permanently_failed'], true)) {
					return true;
				}
				continue;
			}
			if (str_ends_with($pattern, '.*')) {
				$prefix = substr($pattern, 0, -1); // includes trailing '.'
				if (str_starts_with($eventType, $prefix)) {
					return true;
				}
			}
		}

		return false;
	}
}
