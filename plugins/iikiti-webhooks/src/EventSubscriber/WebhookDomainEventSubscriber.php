<?php

declare(strict_types=1);

namespace iikiti\Extension\Webhooks\EventSubscriber;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvent;
use iikiti\CMS\Content\Publishing\Event\ContentPublishingEvents;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Event\DigitalAssetEvent;
use iikiti\CMS\Event\DigitalAssetEvents;
use iikiti\CMS\Event\PagePathsChangedEvent;
use iikiti\CMS\Event\WorkflowInstanceResumedEvent;
use iikiti\CMS\Plugin\Lifecycle\PluginEvent;
use iikiti\CMS\Plugin\Lifecycle\PluginEvents;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Event\IndexLifecycleEvent;
use iikiti\CMS\Search\Event\SearchEvents;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use iikiti\CMS\Webhook\OutboundWebhookEvent;
use iikiti\CMS\Workflow\WorkflowEvent;
use iikiti\CMS\Workflow\WorkflowEvents;
use iikiti\CMS\Workflow\WorkflowStepEvent;
use iikiti\Extension\Webhooks\Service\WebhookDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Listens to CMS domain events, checks site-level `iikiti-webhooks` plugin
 * activation, normalizes sanitized payloads, and enqueues deliveries safely.
 */
final class WebhookDomainEventSubscriber implements EventSubscriberInterface
{
	public const PLUGIN_SLUG = 'iikiti-webhooks';
	private const FIREWALL_RATE_LIMIT_MAX = 20;
	private const FIREWALL_RATE_LIMIT_WINDOW_SECONDS = 60;

	/** @var array<int,array{windowStart:int,count:int}> */
	private array $firewallRateCounters = [];

	public function __construct(
		private readonly WebhookDispatcher $dispatcher,
		private readonly PluginActivationChecker $activationChecker,
		private readonly EntityManagerInterface $entityManager,
		private readonly ?LoggerInterface $logger = null,
	) {
	}

	#[\Override]
	public static function getSubscribedEvents(): array
	{
		return [
			ContentPublishingEvents::PUBLISHED => 'onContentPublished',
			ContentPublishingEvents::UNPUBLISHED => 'onContentUnpublished',
			ContentPublishingEvents::ARCHIVED => 'onContentArchived',
			ContentPublishingEvents::SCHEDULED => 'onContentScheduled',
			PagePathsChangedEvent::class => 'onPagePathsChanged',

			DigitalAssetEvents::CREATED => 'onDigitalAssetCreated',
			DigitalAssetEvents::UPDATED => 'onDigitalAssetUpdated',
			DigitalAssetEvents::DELETED => 'onDigitalAssetDeleted',
			DigitalAssetEvents::REPLACED => 'onDigitalAssetReplaced',
			DigitalAssetEvents::EXPIRED => 'onDigitalAssetExpired',
			DigitalAssetEvents::PROCESSING_STARTED => 'onDigitalAssetProcessingStarted',
			DigitalAssetEvents::PROCESSING_COMPLETED => 'onDigitalAssetProcessingCompleted',
			DigitalAssetEvents::PROCESSING_FAILED => 'onDigitalAssetProcessingFailed',

			SearchEvents::INDEX_CREATED => 'onSearchIndexCreated',
			SearchEvents::INDEX_DROPPED => 'onSearchIndexDropped',
			SearchEvents::INDEX_REBUILT => 'onSearchIndexRebuilt',

			WorkflowEvents::WORKFLOW_INITIALIZED => 'onWorkflowInitialized',
			WorkflowEvents::WORKFLOW_COMPLETED => 'onWorkflowCompleted',
			WorkflowEvents::STEP_NEXT => 'onWorkflowStepNext',
			WorkflowEvents::STEP_VALIDATION_FAILED => 'onWorkflowStepValidationFailed',
			WorkflowInstanceResumedEvent::class => 'onWorkflowInstanceResumed',

			FirewallSecurityEvent::NAME => 'onFirewallSecurityEvent',

			PluginEvents::INSTALL => 'onPluginInstall',
			PluginEvents::ACTIVATE => 'onPluginActivate',
			PluginEvents::DEACTIVATE => 'onPluginDeactivate',
			PluginEvents::UPDATE => 'onPluginUpdate',
			PluginEvents::UNINSTALL => 'onPluginUninstall',

			OutboundWebhookEvent::class => 'onOutboundWebhookEvent',
		];
	}

	public function onContentPublished(ContentPublishingEvent $event): void
	{
		$this->dispatchContentEvent('content.published', $event);
	}

	public function onContentUnpublished(ContentPublishingEvent $event): void
	{
		$this->dispatchContentEvent('content.unpublished', $event);
	}

	public function onContentArchived(ContentPublishingEvent $event): void
	{
		$this->dispatchContentEvent('content.archived', $event);
	}

	public function onContentScheduled(ContentPublishingEvent $event): void
	{
		$this->dispatchContentEvent('content.scheduled', $event);
	}

	public function onPagePathsChanged(PagePathsChangedEvent $event): void
	{
		$this->safeDispatch($event->siteId, 'page.paths_changed', [
			'site_id' => $event->siteId,
			'changes' => $event->changes,
		]);
	}

	public function onDigitalAssetCreated(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.created', $event);
	}

	public function onDigitalAssetUpdated(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.updated', $event);
	}

	public function onDigitalAssetDeleted(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.deleted', $event);
	}

	public function onDigitalAssetReplaced(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.replaced', $event);
	}

	public function onDigitalAssetExpired(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.expired', $event);
	}

	public function onDigitalAssetProcessingStarted(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.processing_started', $event);
	}

	public function onDigitalAssetProcessingCompleted(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.processing_completed', $event);
	}

	public function onDigitalAssetProcessingFailed(DigitalAssetEvent $event): void
	{
		$this->dispatchAssetEvent('digital_asset.processing_failed', $event);
	}

	public function onSearchIndexCreated(IndexLifecycleEvent $event): void
	{
		$this->dispatchSearchIndexEvent('search.index_created', $event);
	}

	public function onSearchIndexDropped(IndexLifecycleEvent $event): void
	{
		$this->dispatchSearchIndexEvent('search.index_dropped', $event);
	}

	public function onSearchIndexRebuilt(IndexLifecycleEvent $event): void
	{
		$this->dispatchSearchIndexEvent('search.index_rebuilt', $event);
	}

	public function onWorkflowInitialized(WorkflowEvent $event): void
	{
		$this->dispatchWorkflowEvent('workflow.initialized', $event);
	}

	public function onWorkflowCompleted(object $event): void
	{
		// Symfony's workflow component also dispatches CompletedEvent under 'workflow.completed'.
		if (!$event instanceof WorkflowEvent) {
			return;
		}

		$this->dispatchWorkflowEvent('workflow.completed', $event);
	}

	public function onWorkflowStepNext(WorkflowStepEvent $event): void
	{
		$this->dispatchWorkflowStepEvent('workflow.step.next', $event);
	}

	public function onWorkflowStepValidationFailed(WorkflowStepEvent $event): void
	{
		$this->dispatchWorkflowStepEvent('workflow.step.validation_failed', $event);
	}

	public function onWorkflowInstanceResumed(WorkflowInstanceResumedEvent $event): void
	{
		$instance = $event->instance;
		$siteId = $instance->getSite()?->getId();
		if (null === $siteId || (int) $siteId <= 0) {
			return;
		}
		$this->safeDispatch((int) $siteId, 'workflow.instance.resumed', [
			'instance_id' => $instance->getId(),
			'subject_type' => $instance->getSubjectType(),
			'subject_id' => $instance->getSubjectId(),
			'execution_state' => $instance->getExecutionState(),
		]);
	}

	public function onFirewallSecurityEvent(FirewallSecurityEvent $event): void
	{
		$rawSiteId = $event->requestSummary['siteId'] ?? null;
		if (!is_numeric($rawSiteId) || (int) $rawSiteId <= 0) {
			return;
		}
		$siteId = (int) $rawSiteId;
		if (!$this->allowFirewallDispatch($siteId)) {
			return;
		}

		$this->safeDispatch($siteId, 'firewall.security_event', [
			'action' => $event->action->value,
			'finding_count' => count($event->findings),
			'method' => $event->requestSummary['method'],
			'path' => $event->requestSummary['path'],
		]);
	}

	private function allowFirewallDispatch(int $siteId): bool
	{
		$now = time();
		$bucket = $this->firewallRateCounters[$siteId] ?? null;
		if (null === $bucket || ($now - $bucket['windowStart']) >= self::FIREWALL_RATE_LIMIT_WINDOW_SECONDS) {
			$this->firewallRateCounters[$siteId] = ['windowStart' => $now, 'count' => 1];

			return true;
		}
		if ($bucket['count'] >= self::FIREWALL_RATE_LIMIT_MAX) {
			return false;
		}
		$this->firewallRateCounters[$siteId]['count'] = $bucket['count'] + 1;

		return true;
	}

	public function onPluginInstall(PluginEvent $event): void
	{
		$this->dispatchPluginEvent('plugin.installed', $event);
	}

	public function onPluginActivate(PluginEvent $event): void
	{
		$this->dispatchPluginEvent('plugin.activated', $event);
	}

	public function onPluginDeactivate(PluginEvent $event): void
	{
		$this->dispatchPluginEvent('plugin.deactivated', $event);
	}

	public function onPluginUpdate(PluginEvent $event): void
	{
		$this->dispatchPluginEvent('plugin.updated', $event);
	}

	public function onPluginUninstall(PluginEvent $event): void
	{
		$this->dispatchPluginEvent('plugin.uninstalled', $event);
	}

	private function dispatchContentEvent(string $eventType, ContentPublishingEvent $event): void
	{
		$this->safeDispatch($event->siteId, $eventType, [
			'object_type' => $event->objectType,
			'object_id' => $event->objectId,
			'lifecycle_state' => $event->lifecycleState,
			'slug' => $event->slug,
			'title' => $event->title,
			'revision_number' => $event->revisionNumber,
			'scheduled_at' => $event->scheduledAt?->format(\DateTimeInterface::ATOM),
			'actor_id' => $event->actorId,
			'was_scheduled' => $event->wasScheduled,
		]);
	}

	private function dispatchAssetEvent(string $eventType, DigitalAssetEvent $event): void
	{
		$asset = $event->getAsset();
		$siteId = (int) $asset->getSiteId();
		if ($siteId <= 0) {
			return;
		}

		$this->safeDispatch($siteId, $eventType, [
			'asset_id' => $asset->getId(),
			'title' => $asset->getTitle(),
			'mime_type' => $asset->getMimeType(),
			'visibility' => $asset->getVisibility(),
			'status' => $asset->getProcessingStatus(),
		]);
	}

	private function dispatchSearchIndexEvent(string $eventType, IndexLifecycleEvent $event): void
	{
		$index = $event->getIndex();
		$siteId = $index->getSiteId();
		if (null !== $siteId && (int) $siteId > 0) {
			$this->safeDispatch((int) $siteId, $eventType, [
				'index_slug' => $index->getSlug(),
				'index_name' => $index->getName(),
			]);
		}
	}

	private function dispatchWorkflowEvent(string $eventType, WorkflowEvent $event): void
	{
		$workflow = $event->getWorkflow();
		$siteId = $workflow->getContext()['site_id'] ?? null;
		if (!is_numeric($siteId) || (int) $siteId <= 0) {
			return;
		}
		$this->safeDispatch((int) $siteId, $eventType, [
			'workflow_name' => $workflow->getName(),
		]);
	}

	private function dispatchWorkflowStepEvent(string $eventType, WorkflowStepEvent $event): void
	{
		$workflow = $event->getWorkflow();
		$siteId = $workflow->getContext()['site_id'] ?? null;
		if (!is_numeric($siteId) || (int) $siteId <= 0) {
			return;
		}
		$this->safeDispatch((int) $siteId, $eventType, [
			'workflow_name' => $workflow->getName(),
			'step' => $event->getStep()?->getName(),
		]);
	}

	private function dispatchPluginEvent(string $eventType, PluginEvent $event): void
	{
		$context = $event->getContext();
		$siteId = $context->siteId;
		if (null === $siteId || !is_numeric($siteId) || (int) $siteId <= 0) {
			return;
		}
		$this->safeDispatch((int) $siteId, $eventType, [
			'plugin_slug' => $context->slug,
			'version' => $context->version,
			'from_version' => $event->getFromVersion(),
		]);
	}

	public function onOutboundWebhookEvent(OutboundWebhookEvent $event): void
	{
		$this->safeDispatch(
			$event->siteId,
			$event->eventType,
			$event->data,
			$event->idempotencyKey,
			$event->filterAttributes,
			$event->targetSubscriptionId,
			$event->excludeSubscriptionIds,
		);
	}

	/**
	 * @param array<string,mixed>  $data
	 * @param array<string,string> $filterAttributes
	 * @param list<int>            $excludeSubscriptionIds
	 */
	private function safeDispatch(
		int $siteId,
		string $eventType,
		array $data,
		?string $idempotencyKey = null,
		array $filterAttributes = [],
		?int $targetSubscriptionId = null,
		array $excludeSubscriptionIds = [],
	): void {
		if ($siteId <= 0) {
			return;
		}

		try {
			$site = $this->entityManager->find(Site::class, $siteId);
			if (!$site instanceof Site) {
				return;
			}
			if (!$this->activationChecker->isActiveForSite(self::PLUGIN_SLUG, $site)) {
				return;
			}

			$this->dispatcher->dispatchEvent(
				$siteId,
				$eventType,
				$data,
				$idempotencyKey,
				$filterAttributes,
				$targetSubscriptionId,
				$excludeSubscriptionIds,
			);
		} catch (\Throwable $exception) {
			$this->logger?->error('Failed to enqueue outbound webhook delivery.', [
				'siteId' => $siteId,
				'eventType' => $eventType,
				'error' => $exception->getMessage(),
			]);
		}
	}
}
