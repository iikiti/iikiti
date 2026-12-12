<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution\Event;

use Symfony\Contracts\EventDispatcher\Event;

/**
 * Dispatched post-commit whenever a {@see ContentTypeDefinition} schema
 * migration completes or is restored. Carries metadata only — NEVER raw field values.
 */
final class ContentTypeSchemaMigratedEvent extends Event
{
	public const NAME = 'iikiti.content_type.schema_migrated';

	/**
	 * @param list<string> $changeKinds
	 */
	public function __construct(
		public readonly int $contentTypeId,
		public readonly int $siteId,
		public readonly string $slug,
		public readonly string $logicalType,
		public readonly int $fromVersion,
		public readonly int $toVersion,
		public readonly int $runId,
		public readonly string $eventAction,
		public readonly array $changeKinds,
		public readonly int $affectedEntries,
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toWebhookPayload(): array
	{
		return [
			'contentTypeId' => $this->contentTypeId,
			'siteId' => $this->siteId,
			'slug' => $this->slug,
			'logicalType' => $this->logicalType,
			'fromVersion' => $this->fromVersion,
			'toVersion' => $this->toVersion,
			'runId' => $this->runId,
			'action' => $this->eventAction,
			'changeKinds' => $this->changeKinds,
			'affectedEntries' => $this->affectedEntries,
		];
	}
}
