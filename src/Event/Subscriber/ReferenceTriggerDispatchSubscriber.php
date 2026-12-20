<?php

declare(strict_types=1);

namespace iikiti\CMS\Event\Subscriber;

use iikiti\CMS\Content\Reference\PendingReferenceTriggerQueue;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Drains queued `core.references.broken_detected` triggers on
 * `kernel.terminate` / `console.terminate` (strictly post-commit) so
 * `AsyncPipelineDispatcher::dispatch()` never runs a recursive ORM flush
 * inside Doctrine `postFlush()`.
 */
final class ReferenceTriggerDispatchSubscriber
{
	public function __construct(
		private readonly PendingReferenceTriggerQueue $queue,
		private readonly AsyncPipelineDispatcher $dispatcher,
		private readonly LoggerInterface $logger,
	) {
	}

	#[AsEventListener(event: KernelEvents::TERMINATE)]
	public function onKernelTerminate(TerminateEvent $event): void
	{
		if ($event->getResponse()->getStatusCode() >= 400) {
			$this->queue->drain();

			return;
		}
		$this->flushQueue();
	}

	#[AsEventListener(event: ConsoleEvents::TERMINATE)]
	public function onConsoleTerminate(): void
	{
		$this->flushQueue();
	}

	private function flushQueue(): void
	{
		$items = $this->queue->drain();
		foreach ($items as $item) {
			try {
				$this->dispatcher->dispatch(
					siteId: $item['siteId'],
					triggerKey: 'core.references.broken_detected',
					triggerPayload: [
						'site_id' => $item['siteId'],
						'target_type' => $item['targetType'],
						'target_id' => $item['targetId'],
						'broken_reason' => $item['brokenReason'],
						'impacted_count' => $item['impactedCount'],
					],
				);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to dispatch core.references.broken_detected pipeline trigger.', [
					'targetType' => $item['targetType'],
					'targetId' => $item['targetId'],
					'error' => $e->getMessage(),
				]);
			}
		}
	}
}
