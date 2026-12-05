<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Listener;

use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\TelemetryGate;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerMessageReceivedEvent;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Records Messenger message handling throughput and duration.
 */
final class MessengerMetricsListener implements ResetInterface
{
	/** @var array<int,int> */
	private array $startedAtNs = [];

	public function __construct(
		private readonly TelemetryGate $gate,
		private readonly Instruments $instruments,
	) {
	}

	#[AsEventListener(event: WorkerMessageReceivedEvent::class)]
	public function onReceived(WorkerMessageReceivedEvent $event): void
	{
		if (!$this->gate->isEnabled()) {
			return;
		}

		$this->startedAtNs[spl_object_id($event->getEnvelope())] = hrtime(true);
	}

	#[AsEventListener(event: WorkerMessageHandledEvent::class)]
	public function onHandled(WorkerMessageHandledEvent $event): void
	{
		$this->record($event->getReceiverName(), spl_object_id($event->getEnvelope()), 'handled');
	}

	#[AsEventListener(event: WorkerMessageFailedEvent::class)]
	public function onFailed(WorkerMessageFailedEvent $event): void
	{
		$this->record($event->getReceiverName(), spl_object_id($event->getEnvelope()), 'failed');
	}

	public function reset(): void
	{
		$this->startedAtNs = [];
	}

	private function record(string $receiverName, int $envelopeId, string $outcome): void
	{
		$started = $this->startedAtNs[$envelopeId] ?? null;
		unset($this->startedAtNs[$envelopeId]);

		if (!$this->gate->isEnabled()) {
			return;
		}

		$attrs = [
			'messaging.destination.name' => $receiverName,
			'outcome' => $outcome,
		];

		$this->instruments->messengerMessages()->add(1, $attrs);
		if (null !== $started) {
			$this->instruments->messengerHandlingDuration()->record(
				max(0.0, (hrtime(true) - $started) / 1_000_000_000),
				$attrs,
			);
		}
	}
}
