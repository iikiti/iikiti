<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\MeterProviderFactory;
use iikiti\Extension\Telemetry\TelemetryGate;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;
use Symfony\Component\Messenger\Event\WorkerStoppedEvent;

/**
 * Flushes OTel delta metrics post-response (priority -2048, after audit -256)
 * and on CLI worker ticks/shutdown. Never flushes on worker events inside HTTP/FPM.
 */
final class TelemetryFlushListener
{
	private int $lastWorkerFlushAt = 0;
	private int $lastWarningAt = 0;

	public function __construct(
		private readonly TelemetryGate $gate,
		private readonly MeterProviderFactory $providerFactory,
		private readonly TelemetryConfig $config,
		private readonly LoggerInterface $logger = new NullLogger(),
	) {
	}

	#[AsEventListener(event: KernelEvents::TERMINATE, priority: -2048)]
	public function onKernelTerminate(TerminateEvent $event): void
	{
		if ($event->isMainRequest()) {
			$this->flush();
		}
	}

	#[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -2048)]
	public function onConsoleTerminate(ConsoleTerminateEvent $event): void
	{
		$this->flush();
	}

	#[AsEventListener(event: WorkerRunningEvent::class)]
	public function onWorkerRunning(WorkerRunningEvent $event): void
	{
		if ('cli' !== \PHP_SAPI) {
			return;
		}

		$now = time();
		if (($now - $this->lastWorkerFlushAt) < $this->config->workerFlushIntervalSeconds) {
			return;
		}

		$this->lastWorkerFlushAt = $now;
		$this->flush();
	}

	#[AsEventListener(event: WorkerStoppedEvent::class)]
	public function onWorkerStopped(WorkerStoppedEvent $event): void
	{
		if ('cli' !== \PHP_SAPI) {
			return;
		}

		$this->flush();
	}

	public function flush(): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		try {
			$ok = $this->providerFactory->forceFlush();
			if (!$ok) {
				$this->logRateLimited('OpenTelemetry metrics export returned false.');
			}
		} catch (\Throwable $exception) {
			$this->logRateLimited('OpenTelemetry metrics export failed: '.$exception->getMessage());
		}
	}

	private function logRateLimited(string $message): void
	{
		$now = time();
		if (($now - $this->lastWarningAt) < 60) {
			return;
		}

		$this->lastWarningAt = $now;
		$this->logger->warning($message);
	}
}
