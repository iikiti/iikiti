<?php

declare(strict_types=1);

namespace iikiti\Extension\Pwa\EventSubscriber;

use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\Pwa\Cache\PendingPwaCacheInvalidationQueue;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;

/**
 * Drains queued PWA cache generation bumps strictly post-commit across HTTP
 * requests, console commands, and Messenger workers (including pipeline actions).
 */
final readonly class PwaCacheInvalidationDrainSubscriber
{
	public function __construct(
		private PendingPwaCacheInvalidationQueue $queue,
		private DatabaseCacheManager $cacheManager,
		private LoggerInterface $logger,
	) {
	}

	#[AsEventListener(event: KernelEvents::TERMINATE)]
	public function onKernelTerminate(): void
	{
		$this->flush();
	}

	#[AsEventListener(event: ConsoleEvents::TERMINATE)]
	public function onConsoleTerminate(): void
	{
		$this->flush();
	}

	#[AsEventListener(event: WorkerMessageHandledEvent::class)]
	public function onWorkerMessageHandled(): void
	{
		$this->flush();
	}

	private function flush(): void
	{
		foreach ($this->queue->drain() as $siteId) {
			try {
				$this->cacheManager->bumpGeneration('pwa_site_'.$siteId);
			} catch (\Throwable $e) {
				$this->logger->error('Failed to bump PWA cache generation.', [
					'siteId' => $siteId,
					'exception' => $e,
				]);
			}
		}
	}
}
