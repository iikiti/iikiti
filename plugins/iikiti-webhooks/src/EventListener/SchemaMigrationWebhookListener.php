<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\EventListener;

use iikiti\CMS\Content\SchemaEvolution\Event\ContentTypeSchemaMigratedEvent;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Bridges core {@see ContentTypeSchemaMigratedEvent} to {@see OutboundWebhookEvent}
 * (`content_type.schema_migrated`) with metadata-only payload (no raw field values).
 */
#[AsEventListener(event: ContentTypeSchemaMigratedEvent::class)]
final readonly class SchemaMigrationWebhookListener
{
	public function __construct(
		private EventDispatcherInterface $eventDispatcher,
	) {
	}

	public function __invoke(ContentTypeSchemaMigratedEvent $event): void
	{
		$this->eventDispatcher->dispatch(new OutboundWebhookEvent(
			eventType: 'content_type.schema_migrated',
			data: $event->toWebhookPayload(),
			siteId: $event->siteId,
		));
	}
}
