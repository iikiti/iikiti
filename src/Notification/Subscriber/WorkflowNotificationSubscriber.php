<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification\Subscriber;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Notification\NotificationDispatcher;
use iikiti\CMS\Notification\NotificationMessage;
use iikiti\CMS\Notification\NotificationSeverity;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Workflow\Event\WorkflowTaskAssignedEvent;
use iikiti\CMS\Workflow\Notification\WorkflowAlertRecipientResolver;
use iikiti\CMS\Workflow\Notification\WorkflowAlertRecipientTarget;
use iikiti\CMS\Workflow\WorkflowEvent;
use iikiti\CMS\Workflow\WorkflowEvents;
use iikiti\CMS\Workflow\WorkflowStepEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Unified workflow notification subscriber routing both durable workflow task
 * assignments (`WorkflowTaskAssignedEvent`) and legacy in-memory workflow
 * events (`WorkflowEvents::STEP_NEXT`, `WorkflowEvents::WORKFLOW_COMPLETED`)
 * through {@see NotificationDispatcher}.
 */
final readonly class WorkflowNotificationSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private NotificationDispatcher $dispatcher,
		private ?WorkflowAlertRecipientResolver $recipientResolver = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			WorkflowTaskAssignedEvent::class => 'onTaskAssigned',
			WorkflowEvents::STEP_NEXT => 'onStepNext',
			WorkflowEvents::WORKFLOW_COMPLETED => 'onCompleted',
		];
	}

	public function onTaskAssigned(WorkflowTaskAssignedEvent $event): void
	{
		$task = $event->task;
		$sourceKey = $task->getSourceKey();
		if (null !== $sourceKey && str_starts_with($sourceKey, 'editorial_comment:')) {
			return;
		}

		$recipientUserIds = [];
		$recipientRoleKeys = [];

		$assigneeUser = $task->getAssigneeUser();
		if (null !== $assigneeUser && null !== $assigneeUser->getId()) {
			$recipientUserIds[] = (int) $assigneeUser->getId();
		}

		$assigneeRole = $task->getAssigneeRole();
		if (null !== $assigneeRole && '' !== $assigneeRole->getValue()) {
			$recipientRoleKeys[] = $assigneeRole->getValue();
		}

		if ([] === $recipientUserIds && [] === $recipientRoleKeys) {
			return;
		}

		$workflowKey = $event->workflowKey ?? $task->getInstance()->getDefinitionVersion()->getDefinition()->getKey();
		$category = match ($workflowKey) {
			'content-staleness-review' => 'content_health.staleness',
			'dam-enrichment-review' => 'dam.enrichment_review',
			default => 'workflow.task_assigned',
		};

		$site = $task->getSite();
		$siteId = null !== $site && null !== $site->getId() ? (int) $site->getId() : 0;
		$taskId = $task->getId();
		$instanceId = $task->getInstance()->getId();

		$dedupeKey = null !== $taskId ?
			'wf_task_'.$taskId :
			(null !== $instanceId ? 'wf_inst_'.$instanceId.'_'.$task->getPlaceKey().'_'.$task->getTokenIndex() : null);

		$this->dispatcher->dispatch(new NotificationMessage(
			category: $category,
			title: $task->getLabel(),
			body: sprintf('You have a workflow task to review: %s.', $task->getLabel()),
			recipientUserIds: $recipientUserIds,
			recipientRoleKeys: $recipientRoleKeys,
			siteId: $siteId,
			severity: NotificationSeverity::Info,
			actionUrl: '/admin/#/workflows/tasks',
			entityType: 'workflow_task',
			entityId: null !== $taskId ? (int) $taskId : null,
			actorUserId: $event->actorUserId,
			payload: [
				'workflowKey' => $workflowKey,
				'placeKey' => $task->getPlaceKey(),
			],
			dedupeKey: $dedupeKey,
		));
	}

	public function onStepNext(WorkflowStepEvent $event): void
	{
		if (null === $this->recipientResolver) {
			return;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return;
		}

		$workflow = $event->getWorkflow();
		$data = $workflow->getContext();
		$targets = $this->extractTargets($data['notificationTargets'] ?? null);
		if ([] === $targets) {
			return;
		}

		$stepName = $event->getStep()?->getName() ?? 'unknown';
		$siteId = (int) $site->getId();
		$resolved = $this->recipientResolver->resolve($site, $targets);
		if ($resolved->truncated) {
			$this->auditRecorder?->record(
				summary: sprintf('Workflow step alert recipients truncated (%d matched, %d notified).', $resolved->totalMatched, count($resolved->addresses)),
				action: 'updated',
				objectType: 'Workflow',
				siteId: $siteId,
				actorType: 'system',
				details: ['workflow' => $workflow->getName(), 'step' => $stepName],
			);
		}

		if ([] === $resolved->userIds) {
			return;
		}

		$instanceId = is_int($data['instanceId'] ?? null) ? $data['instanceId'] : 0;
		$this->dispatcher->dispatch(new NotificationMessage(
			category: 'workflow.task_assigned',
			title: sprintf('Workflow step: %s', $stepName),
			body: sprintf('Workflow "%s" moved to step "%s".', $workflow->getName(), $stepName),
			recipientUserIds: $resolved->userIds,
			siteId: $siteId,
			severity: NotificationSeverity::Info,
			actionUrl: '/admin/#/workflows/tasks',
			entityType: 'workflow',
			entityId: $instanceId > 0 ? $instanceId : null,
			payload: [
				'workflowName' => $workflow->getName(),
				'stepLabel' => $stepName,
				'instanceId' => $instanceId,
			],
			allowSelf: true,
		));
	}

	public function onCompleted(object $event): void
	{
		if (!$event instanceof WorkflowEvent || null === $this->recipientResolver) {
			return;
		}
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (!$site instanceof Site || null === $site->getId()) {
			return;
		}

		$workflow = $event->getWorkflow();
		$data = $workflow->getContext();
		$targets = $this->extractTargets($data['completionNotificationTargets'] ?? $data['notificationTargets'] ?? null);
		if ([] === $targets) {
			return;
		}

		$siteId = (int) $site->getId();
		$resolved = $this->recipientResolver->resolve($site, $targets);
		if ([] === $resolved->userIds) {
			return;
		}

		$instanceId = is_int($data['instanceId'] ?? null) ? $data['instanceId'] : 0;
		$this->dispatcher->dispatch(new NotificationMessage(
			category: 'workflow.completed',
			title: sprintf('Workflow completed: %s', $workflow->getName()),
			body: sprintf('Workflow "%s" has completed.', $workflow->getName()),
			recipientUserIds: $resolved->userIds,
			siteId: $siteId,
			severity: NotificationSeverity::Success,
			actionUrl: '/admin/#/workflows/tasks',
			entityType: 'workflow',
			entityId: $instanceId > 0 ? $instanceId : null,
			payload: [
				'workflowName' => $workflow->getName(),
				'instanceId' => $instanceId,
			],
			allowSelf: true,
		));
	}

	/**
	 * @return list<WorkflowAlertRecipientTarget>
	 */
	private function extractTargets(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}

		$targets = [];
		foreach ($raw as $item) {
			if ($item instanceof WorkflowAlertRecipientTarget) {
				$targets[] = $item;
				continue;
			}
			if (is_array($item) && is_string($item['type'] ?? null) && (is_int($item['value'] ?? null) || is_string($item['value'] ?? null))) {
				try {
					$targets[] = new WorkflowAlertRecipientTarget($item['type'], $item['value']);
				} catch (\InvalidArgumentException) {
					continue;
				}
			}
		}

		return $targets;
	}
}
