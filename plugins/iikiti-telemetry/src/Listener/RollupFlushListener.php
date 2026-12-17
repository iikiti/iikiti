<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use iikiti\CMS\Security\Firewall\FirewallAction;
use iikiti\CMS\Security\Firewall\FirewallSecurityEvent;
use iikiti\Extension\Telemetry\Query\QueryPatternFlusher;
use iikiti\Extension\Telemetry\Rollup\RollupBuffer;
use Symfony\Component\Console\ConsoleEvents;
use Symfony\Component\Console\Event\ConsoleTerminateEvent;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Captures HTTP/WAF/Messenger counts into RollupBuffer and flushes before services_resetter.
 */
final class RollupFlushListener implements ResetInterface
{
	private ?int $requestStartedAtNs = null;

	public function __construct(
		private readonly RollupBuffer $buffer,
		private readonly ?QueryPatternFlusher $queryPatternFlusher = null,
	) {
	}

	#[AsEventListener(event: KernelEvents::REQUEST, priority: 4096)]
	public function onRequest(RequestEvent $event): void
	{
		if ($event->isMainRequest()) {
			$this->requestStartedAtNs = hrtime(true);
		}
	}

	#[AsEventListener(event: FirewallSecurityEvent::NAME)]
	public function onFirewall(FirewallSecurityEvent $event): void
	{
		if (FirewallAction::Deny === $event->action) {
			$this->buffer->increment('firewall_deny');
		} elseif ([] === $event->findings) {
			$this->buffer->increment('firewall_pass');
		} else {
			$this->buffer->increment('firewall_report');
		}
	}

	#[AsEventListener(event: WorkerMessageHandledEvent::class)]
	public function onWorkerHandled(WorkerMessageHandledEvent $event): void
	{
		$this->buffer->increment('messenger_handled');
		$this->buffer->flush();
		$this->queryPatternFlusher?->flush();
	}

	#[AsEventListener(event: WorkerMessageFailedEvent::class)]
	public function onWorkerFailed(WorkerMessageFailedEvent $event): void
	{
		$this->buffer->increment('messenger_failed');
		$this->buffer->flush();
		$this->queryPatternFlusher?->flush();
	}

	#[AsEventListener(event: KernelEvents::TERMINATE, priority: -2048)]
	public function onKernelTerminate(TerminateEvent $event): void
	{
		if (!$event->isMainRequest()) {
			return;
		}

		if (null !== $this->requestStartedAtNs) {
			$durationMs = max(0.0, (hrtime(true) - $this->requestStartedAtNs) / 1_000_000);
			$this->requestStartedAtNs = null;
			$this->buffer->increment('http_requests', $durationMs);
		}

		$this->buffer->flush();
		$this->queryPatternFlusher?->flush();
	}

	#[AsEventListener(event: ConsoleEvents::TERMINATE, priority: -2048)]
	public function onConsoleTerminate(ConsoleTerminateEvent $event): void
	{
		$this->buffer->flush();
		$this->queryPatternFlusher?->flush();
	}

	public function reset(): void
	{
		$this->requestStartedAtNs = null;
	}
}
