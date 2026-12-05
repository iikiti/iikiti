<?php

declare(strict_types=1);

namespace iikiti\Extension\Telemetry\Queue;

use iikiti\Extension\Telemetry\Config\TelemetryConfig;
use iikiti\Extension\Telemetry\Otel\Instruments;
use iikiti\Extension\Telemetry\TelemetryGate;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Transport\Receiver\MessageCountAwareInterface;
use Symfony\Contracts\Service\ServiceProviderInterface;

/**
 * Samples Messenger transport queue depth on non-consumer nodes, throttled per host
 * via Symfony Lock + cache.app timestamp.
 */
final readonly class QueueDepthSampler
{
	private const string CACHE_KEY = 'iikiti_telemetry.queue_depth_last_sample';
	private const string LOCK_KEY = 'iikiti_telemetry.queue_depth_sample';

	/**
	 * @param ServiceProviderInterface<object> $receivers
	 */
	public function __construct(
		private TelemetryGate $gate,
		private TelemetryConfig $config,
		private Instruments $instruments,
		#[Autowire('%application_role%')]
		private string $applicationRole,
		#[AutowireLocator('messenger.receiver', indexAttribute: 'alias')]
		private ?ServiceProviderInterface $receivers = null,
		#[Autowire(service: 'cache.app')]
		private ?CacheItemPoolInterface $cache = null,
		private ?LockFactory $lockFactory = null,
		private ClockInterface $clock = new NativeClock(),
	) {
	}

	#[AsEventListener(event: KernelEvents::TERMINATE, priority: -1536)]
	public function onTerminate(TerminateEvent $event): void
	{
		if ($event->isMainRequest()) {
			$this->sampleIfDue();
		}
	}

	public function sampleIfDue(): void
	{
		if ('consumer' === $this->applicationRole || !$this->gate->isEnabled() || null === $this->receivers) {
			return;
		}

		$now = $this->clock->now()->getTimestamp();
		if (!$this->isDue($now)) {
			return;
		}

		$lock = $this->lockFactory?->createLock(self::LOCK_KEY, 10.0);
		if (null !== $lock && !$lock->acquire()) {
			return;
		}

		try {
			$this->markSampled($now);

			foreach ($this->receivers->getProvidedServices() as $name => $_type) {
				$receiver = $this->receivers->get($name);
				if ($receiver instanceof MessageCountAwareInterface) {
					$this->instruments->queueDepth()->record(
						$receiver->getMessageCount(),
						['messaging.destination.name' => $name],
					);
				}
			}
		} finally {
			$lock?->release();
		}
	}

	private function isDue(int $now): bool
	{
		if (null === $this->cache) {
			return true;
		}

		$item = $this->cache->getItem(self::CACHE_KEY);
		if (!$item->isHit()) {
			return true;
		}

		$last = $item->get();

		return !is_int($last) || ($now - $last) >= $this->config->queueSampleIntervalSeconds;
	}

	private function markSampled(int $now): void
	{
		if (null === $this->cache) {
			return;
		}

		$item = $this->cache->getItem(self::CACHE_KEY);
		$item->set($now);
		$item->expiresAfter($this->config->queueSampleIntervalSeconds + 60);
		$this->cache->save($item);
	}
}
