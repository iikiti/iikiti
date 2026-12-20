<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

/**
 * Immutable payload describing a notification to be routed to one or more
 * recipients across their configured channels and cadences.
 */
final readonly class NotificationMessage
{
	/**
	 * @param list<int>            $recipientUserIds
	 * @param list<string>         $recipientRoleKeys
	 * @param array<string, mixed> $payload
	 */
	public function __construct(
		public string $category,
		public string $title,
		public string $body,
		public array $recipientUserIds = [],
		public array $recipientRoleKeys = [],
		public int $siteId = 0,
		public NotificationSeverity $severity = NotificationSeverity::Info,
		public ?string $actionUrl = null,
		public ?string $entityType = null,
		public ?int $entityId = null,
		public ?int $actorUserId = null,
		public array $payload = [],
		public ?string $dedupeKey = null,
		public bool $allowSelf = false,
	) {
	}

	/**
	 * Returns a copy with a sanitized action URL.
	 */
	public function withActionUrl(?string $actionUrl): self
	{
		return new self(
			category: $this->category,
			title: $this->title,
			body: $this->body,
			recipientUserIds: $this->recipientUserIds,
			recipientRoleKeys: $this->recipientRoleKeys,
			siteId: $this->siteId,
			severity: $this->severity,
			actionUrl: $actionUrl,
			entityType: $this->entityType,
			entityId: $this->entityId,
			actorUserId: $this->actorUserId,
			payload: $this->payload,
			dedupeKey: $this->dedupeKey,
			allowSelf: $this->allowSelf,
		);
	}
}
