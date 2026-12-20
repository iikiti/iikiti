<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

/**
 * Thrown when a destructive action (`delete`, `unpublish`, `disable`, `archive`)
 * would impact live inbound references and `?force=1` was not supplied.
 * Intentionally extends \RuntimeException (not ConflictHttpException) so
 * controllers such as ContentPublishingController::runGuarded() preserve the
 * structured HTTP 409 payload.
 */
final class EntityImpactConflictException extends \RuntimeException
{
	public function __construct(
		public readonly ImpactReport $report,
		string $message = '',
	) {
		if ('' === $message) {
			$message = sprintf(
				'Cannot %s %s #%s because %d live reference(s) depend on it.',
				$report->action,
				$report->targetType,
				$report->targetId,
				$report->liveCount,
			);
		}
		parent::__construct($message, 409);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function toResponsePayload(): array
	{
		return [
			'error' => $this->getMessage(),
			'code' => 'entity_in_use',
			'action' => $this->report->action,
			'target' => [
				'type' => $this->report->targetType,
				'id' => $this->report->targetId,
			],
			'impact' => $this->report->toArray(),
		];
	}
}
