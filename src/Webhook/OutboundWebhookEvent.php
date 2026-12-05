<?php

declare(strict_types=1);

namespace iikiti\CMS\Webhook;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Neutral core event allowing plugins (e.g., iikiti-forms) to emit outbound
 * webhooks into `iikiti-webhooks` without coupling directly to it.
 */
final class OutboundWebhookEvent extends Event
{
	/**
	 * @param array<string,mixed>  $data
	 * @param array<string,string> $filterAttributes
	 * @param list<int>            $excludeSubscriptionIds
	 */
	public function __construct(
		public readonly int $siteId,
		public readonly string $eventType,
		public readonly array $data,
		public readonly ?string $idempotencyKey = null,
		public readonly array $filterAttributes = [],
		public readonly ?int $targetSubscriptionId = null,
		public readonly array $excludeSubscriptionIds = [],
	) {
	}
}
