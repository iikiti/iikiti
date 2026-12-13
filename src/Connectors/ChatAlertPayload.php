<?php

declare(strict_types=1);

namespace iikiti\CMS\Connectors;

final readonly class ChatAlertPayload
{
	/**
	 * @param array<string,string> $fields
	 */
	public function __construct(
		public string $eventKey,
		public string $title,
		public string $summary,
		public array $fields = [],
		public ?string $actionUrl = null,
		public string $severity = 'info',
	) {
	}

	/** @return array<string,mixed> */
	public function toArray(): array
	{
		return [
			'eventKey' => $this->eventKey,
			'title' => $this->title,
			'summary' => $this->summary,
			'fields' => $this->fields,
			'actionUrl' => $this->actionUrl,
			'severity' => $this->severity,
		];
	}

	/** @param array<string,mixed> $data */
	public static function fromArray(array $data): self
	{
		$fields = [];
		foreach ((array) ($data['fields'] ?? []) as $k => $v) {
			if (is_string($k) && is_scalar($v)) {
				$fields[$k] = (string) $v;
			}
		}

		return new self(
			eventKey: is_string($data['eventKey'] ?? null) ? $data['eventKey'] : 'alert',
			title: is_string($data['title'] ?? null) ? $data['title'] : 'Notification',
			summary: is_string($data['summary'] ?? null) ? $data['summary'] : '',
			fields: $fields,
			actionUrl: is_string($data['actionUrl'] ?? null) ? $data['actionUrl'] : null,
			severity: is_string($data['severity'] ?? null) ? $data['severity'] : 'info',
		);
	}
}
