<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Notification;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Mail\CoreEmailSenderProvider;
use iikiti\CMS\Mail\DeliveryMode;
use iikiti\CMS\Mail\EmailSenderInterface;
use iikiti\CMS\Mail\OutboundEmail;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Workflow\WorkflowEvent;
use iikiti\CMS\Workflow\WorkflowEvents;
use iikiti\CMS\Workflow\WorkflowStepEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

final readonly class WorkflowAlertSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private EmailSenderInterface $emailSender,
		private WorkflowAlertRecipientResolver $recipientResolver,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			WorkflowEvents::STEP_NEXT => 'onStepNext',
			WorkflowEvents::WORKFLOW_COMPLETED => 'onCompleted',
		];
	}

	public function onStepNext(WorkflowStepEvent $event): void
	{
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
		$resolved = $this->recipientResolver->resolve($site, $targets);
		if ($resolved->truncated) {
			$this->auditRecorder?->record(
				summary: sprintf('Workflow step alert recipients truncated (%d matched, %d notified).', $resolved->totalMatched, count($resolved->addresses)),
				action: 'updated',
				objectType: 'Workflow',
				siteId: (int) $site->getId(),
				actorType: 'system',
				details: ['workflow' => $workflow->getName(), 'step' => $stepName],
			);
		}

		foreach ($resolved->addresses as $address) {
			$this->emailSender->send(new OutboundEmail(
				senderKey: CoreEmailSenderProvider::WORKFLOW_STEP_ASSIGNED,
				siteId: (int) $site->getId(),
				recipients: [$address],
				context: [
					'workflowName' => $workflow->getName(),
					'stepLabel' => $stepName,
					'instanceId' => is_int($data['instanceId'] ?? null) ? $data['instanceId'] : 0,
					'recipientName' => $address->getName(),
				],
				deliveryMode: DeliveryMode::Auto,
			));
		}
	}

	public function onCompleted(object $event): void
	{
		if (!$event instanceof WorkflowEvent) {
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

		$resolved = $this->recipientResolver->resolve($site, $targets);
		foreach ($resolved->addresses as $address) {
			$this->emailSender->send(new OutboundEmail(
				senderKey: CoreEmailSenderProvider::WORKFLOW_COMPLETED,
				siteId: (int) $site->getId(),
				recipients: [$address],
				context: [
					'workflowName' => $workflow->getName(),
					'instanceId' => is_int($data['instanceId'] ?? null) ? $data['instanceId'] : 0,
					'recipientName' => $address->getName(),
				],
				deliveryMode: DeliveryMode::Auto,
			));
		}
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
