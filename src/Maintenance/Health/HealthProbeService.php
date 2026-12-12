<?php

declare(strict_types=1);

namespace iikiti\CMS\Maintenance\Health;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Maintenance\Mode\MaintenanceStateStore;
use iikiti\CMS\Security\Firewall\Ip\IpCidrNormalizer;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Request;

/**
 * Evaluates liveness (/healthz) and readiness (/readyz) probes.
 *
 * Liveness does zero DB/cache/disk I/O so orchestrators do not restart pods on
 * transient dependency blips. Active Maintenance / Read-Only mode does NOT fail
 * readiness so load balancers continue serving the branded 503 template.
 */
final readonly class HealthProbeService
{
	private const string CACHE_PROBE_KEY = 'iikiti_ops_readyz_probe';
	private const string READY_RESULT_CACHE_KEY = 'iikiti_ops_readyz_result_v1';
	private const int READY_RESULT_TTL_SECONDS = 2;

	/** @param list<string> $allowlistedCidrs */
	public function __construct(
		private Connection $connection,
		#[Autowire(service: 'cache.app')]
		private CacheItemPoolInterface $cache,
		#[Autowire('%kernel.project_dir%/var')]
		private string $varDir,
		#[Autowire('%ops_health_token%')]
		private string $healthToken = '',
		#[Autowire('%ops_health_allowlist_cidrs%')]
		private array $allowlistedCidrs = [],
		private ?MaintenanceStateStore $maintenanceStateStore = null,
	) {
	}

	/**
	 * @return array{status:string}
	 */
	public function liveness(): array
	{
		return ['status' => 'ok'];
	}

	/**
	 * @return array{healthy:bool,payload:array<string,mixed>,checks:array<string,HealthCheckResult>}
	 */
	public function readiness(bool $verbose = false, bool $bypassCache = false): array
	{
		$checks = null;
		if (!$bypassCache) {
			$checks = $this->readCachedChecks();
		}

		if (null === $checks) {
			$checks = [
				'database' => $this->checkDatabase(),
				'cache' => $this->checkCache(),
				'storage' => $this->checkStorage(),
			];
			$this->writeCachedChecks($checks);
		}

		$healthy = true;
		foreach ($checks as $check) {
			if (!$check->healthy) {
				$healthy = false;
				break;
			}
		}

		$payload = [
			'status' => $healthy ? 'ok' : 'unavailable',
		];

		if ($verbose) {
			$components = [];
			foreach ($checks as $name => $check) {
				$components[$name] = $check->toArray();
			}
			$payload['checks'] = $components;
			if (null !== $this->maintenanceStateStore) {
				try {
					$payload['maintenanceMode'] = $this->maintenanceStateStore->getGlobalPolicy()->mode->value;
				} catch (\Throwable) {
					$payload['maintenanceMode'] = 'unknown';
				}
			}
		}

		return [
			'healthy' => $healthy,
			'payload' => $payload,
			'checks' => $checks,
		];
	}

	public function isVerboseAuthorized(Request $request): bool
	{
		$token = trim($this->healthToken);
		if ('' !== $token) {
			$authHeader = $request->headers->get('Authorization', '');
			if (str_starts_with($authHeader, 'Bearer ')) {
				$presented = trim(substr($authHeader, 7));
				if ('' !== $presented && hash_equals($token, $presented)) {
					return true;
				}
			}
		}

		$clientIp = $request->getClientIp();
		if (\is_string($clientIp) && '' !== $clientIp && [] !== $this->allowlistedCidrs) {
			$normalized = [];
			foreach ($this->allowlistedCidrs as $cidr) {
				$trimmed = trim($cidr);
				if ('' === $trimmed) {
					continue;
				}
				try {
					$normalized[] = IpCidrNormalizer::normalize($trimmed)['cidr'];
				} catch (\InvalidArgumentException) {
					continue;
				}
			}
			if ([] !== $normalized && IpUtils::checkIp($clientIp, $normalized)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @return array<string,HealthCheckResult>|null
	 */
	private function readCachedChecks(): ?array
	{
		try {
			$item = $this->cache->getItem(self::READY_RESULT_CACHE_KEY);
			if (!$item->isHit()) {
				return null;
			}
			$raw = $item->get();
			if (!\is_array($raw)) {
				return null;
			}
			$checks = [];
			foreach (['database', 'cache', 'storage'] as $name) {
				if (!isset($raw[$name]) || !\is_array($raw[$name])) {
					return null;
				}
				$checks[$name] = new HealthCheckResult(
					$name,
					(bool) ($raw[$name]['healthy'] ?? false),
					(float) ($raw[$name]['latencyMs'] ?? 0.0),
				);
			}

			return $checks;
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * @param array<string,HealthCheckResult> $checks
	 */
	private function writeCachedChecks(array $checks): void
	{
		try {
			$serialized = [];
			foreach ($checks as $name => $check) {
				$serialized[$name] = [
					'healthy' => $check->healthy,
					'latencyMs' => $check->latencyMs,
				];
			}
			$item = $this->cache->getItem(self::READY_RESULT_CACHE_KEY);
			$item->set($serialized);
			$item->expiresAfter(self::READY_RESULT_TTL_SECONDS);
			$this->cache->save($item);
		} catch (\Throwable) {
			// Best-effort short-TTL cache to dampen unauthenticated /readyz floods.
		}
	}

	private function checkDatabase(): HealthCheckResult
	{
		$start = hrtime(true);
		try {
			$result = $this->connection->fetchOne('SELECT 1');
			$healthy = 1 === (int) $result;
		} catch (\Throwable) {
			$healthy = false;
		}

		return new HealthCheckResult('database', $healthy, (hrtime(true) - $start) / 1_000_000.0);
	}

	private function checkCache(): HealthCheckResult
	{
		$start = hrtime(true);
		try {
			$item = $this->cache->getItem(self::CACHE_PROBE_KEY);
			$item->set('ok');
			$item->expiresAfter(30);
			$saved = $this->cache->save($item);
			$healthy = $saved && 'ok' === $this->cache->getItem(self::CACHE_PROBE_KEY)->get();
		} catch (\Throwable) {
			$healthy = false;
		}

		return new HealthCheckResult('cache', $healthy, (hrtime(true) - $start) / 1_000_000.0);
	}

	private function checkStorage(): HealthCheckResult
	{
		$start = hrtime(true);
		$healthy = is_dir($this->varDir) && is_readable($this->varDir) && is_writable($this->varDir);

		return new HealthCheckResult('storage', $healthy, (hrtime(true) - $start) / 1_000_000.0);
	}
}
