<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Diagnostics;

use iikiti\CMS\Maintenance\Dlq\MessengerDlqService;
use iikiti\CMS\Maintenance\Health\HealthProbeService;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Profiler\ProfilerTimer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Aggregates subsystem readiness, maintenance state, DLQ count, partition coverage,
 * and all registered OpsHealthAlertProviderInterface providers for the Admin Ops Console.
 */
final readonly class OpsHealthAggregator
{
	/**
	 * @param iterable<OpsHealthAlertProviderInterface> $alertProviders
	 */
	public function __construct(
		private HealthProbeService $probes,
		private MaintenanceStateStore $maintenanceStore,
		private MessengerDlqService $dlq,
		private PartitionCoverageInspector $partitions,
		#[AutowireIterator('iikiti.ops.health_alert_provider')]
		private iterable $alertProviders = [],
		private ?ProfilerTimer $timer = null,
		private ?LoggerInterface $logger = null,
	) {
	}

	/**
	 * @return array<string,mixed>
	 */
	public function aggregate(int $windowDays = 30, ?\DateTimeImmutable $now = null): array
	{
		$clampedWindow = max(1, min(365, $windowDays));
		$now ??= new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$run = fn (): array => $this->doAggregate($clampedWindow, $now);

		return null !== $this->timer ?
			$this->timer->measure('iikiti.ops.health_aggregate', $run, 'ops') :
			$run();
	}

	/**
	 * @return array<string,mixed>
	 */
	private function doAggregate(int $windowDays, \DateTimeImmutable $now): array
	{
		$readiness = $this->probes->readiness(verbose: true);
		$globalPolicy = $this->maintenanceStore->getGlobalPolicy();
		$dlqCount = $this->dlq->count();
		$partitionReport = $this->partitions->inspect($now);

		$alerts = [];
		foreach ($this->alertProviders as $provider) {
			try {
				foreach ($provider->collect($windowDays, $now) as $alert) {
					$alerts[] = $alert->toArray();
				}
			} catch (\Throwable $exception) {
				$this->logger?->error('Ops health alert provider "{provider}" failed: {error}', [
					'provider' => $provider->getProviderKey(),
					'error' => $exception->getMessage(),
				]);
				$alerts[] = new OpsHealthAlert(
					id: 'provider_error:'.$provider->getProviderKey(),
					category: 'system',
					severity: OpsHealthAlert::SEVERITY_CRITICAL,
					title: sprintf('Health provider "%s" failed', $provider->getProviderKey()),
					summary: 'Alert collection failed; inspect application logs for details.',
					resourceType: 'health_provider',
					resourceId: $provider->getProviderKey(),
				)->toArray();
			}
		}

		// Sort alerts: critical first, then warning, then info; then earliest expiresAt.
		$severityRank = [
			OpsHealthAlert::SEVERITY_CRITICAL => 0,
			OpsHealthAlert::SEVERITY_WARNING => 1,
			OpsHealthAlert::SEVERITY_INFO => 2,
		];
		usort($alerts, static function (array $a, array $b) use ($severityRank): int {
			$ra = $severityRank[$a['severity']] ?? 3;
			$rb = $severityRank[$b['severity']] ?? 3;
			if ($ra !== $rb) {
				return $ra <=> $rb;
			}

			return strcmp((string) ($a['expiresAt'] ?? '9999'), (string) ($b['expiresAt'] ?? '9999'));
		});

		$counts = ['critical' => 0, 'warning' => 0, 'info' => 0];
		foreach ($alerts as $alert) {
			$sev = (string) ($alert['severity'] ?? 'info');
			if (isset($counts[$sev])) {
				++$counts[$sev];
			}
		}

		return [
			'generatedAt' => $now->format(\DateTimeInterface::ATOM),
			'windowDays' => $windowDays,
			'readiness' => [
				'healthy' => $readiness['healthy'],
				'status' => $readiness['payload']['status'],
				'checks' => $readiness['payload']['checks'] ?? [],
			],
			'maintenance' => [
				'globalMode' => $globalPolicy->mode->value,
				'globalPolicy' => $globalPolicy->toArray(),
			],
			'dlq' => [
				'count' => $dlqCount,
			],
			'partitions' => $partitionReport,
			'alerts' => $alerts,
			'alertCounts' => $counts,
		];
	}
}
