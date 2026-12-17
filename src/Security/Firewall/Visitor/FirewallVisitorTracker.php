<?php

declare(strict_types=1);

namespace iikiti\CMS\Security\Firewall\Visitor;

use iikiti\CMS\Entity\FirewallVisitor;
use iikiti\CMS\Message\ResolveFirewallVisitorHostnameMessage;
use iikiti\CMS\Repository\FirewallVisitorRepository;
use iikiti\CMS\Security\Firewall\Ip\IpCidrNormalizer;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Tracks visitor IP addresses and schedules non-blocking background PTR hostname resolution.
 *
 * Uses `cache.firewall_ratelimit` (never cleared by `FirewallIpRuleStore::invalidateAll()`)
 * for PTR result caching, in-flight DNS dedupe, and DB write-coalescing so high-frequency
 * traffic or blocked-IP floods cannot amplify into DB lock contention or DNS queue storms.
 */
final readonly class FirewallVisitorTracker
{
	public const string PTR_CACHE_PREFIX = 'fw_ptr_v1_';
	public const string PTR_QUEUE_PREFIX = 'fw_ptr_q_v1_';
	private const string WRITE_COALESCE_PREFIX = 'fw_vis_w_v1_';

	public const int PTR_RESOLVED_TTL = 21600;   // 6 hours
	public const int PTR_UNRESOLVED_TTL = 3600;  // 1 hour
	private const int PTR_QUEUE_TTL = 300;       // 5 minutes
	private const int WRITE_COALESCE_TTL = 30;   // 30 seconds
	private const int WRITE_STATE_TTL = 600;     // 10 minutes
	private const int WRITE_FLUSH_BATCH = 50;
	private const int DNS_BUDGET_WINDOW = 60;    // 1 minute
	private const int DNS_SUBNET_LIMIT = 5;
	private const int DNS_GLOBAL_LIMIT = 100;
	private const string DNS_SUBNET_PREFIX = 'fw_ptr_sub_v1_';
	private const string DNS_GLOBAL_KEY = 'fw_ptr_global_v1';
	private const int MAX_IP_CHAIN = 8;

	public function __construct(
		private FirewallVisitorRepository $visitors,
		private MessageBusInterface $messageBus,
		#[Autowire(service: 'cache.firewall_ratelimit')]
		private CacheItemPoolInterface $cache,
		private LoggerInterface $logger,
		#[Autowire('%application_role%')]
		private string $applicationRole = 'api',
	) {
	}

	/**
	 * Extracts canonical client IP and bounded forwarded IP chain (up to 8 entries).
	 *
	 * @return array{clientIp: ?string, ipChain: list<string>}
	 */
	public function extractIpChain(Request $request): array
	{
		$primary = IpCidrNormalizer::normalizeIp((string) $request->getClientIp());
		$chain = [];
		foreach ($request->getClientIps() as $candidate) {
			if (!is_string($candidate)) {
				continue;
			}
			$normalized = IpCidrNormalizer::normalizeIp($candidate);
			if (null !== $normalized && !in_array($normalized, $chain, true)) {
				$chain[] = $normalized;
				if (count($chain) >= self::MAX_IP_CHAIN) {
					break;
				}
			}
		}

		if (null !== $primary && !in_array($primary, $chain, true)) {
			array_unshift($chain, $primary);
			$chain = array_slice($chain, 0, self::MAX_IP_CHAIN);
		}

		return ['clientIp' => $primary, 'ipChain' => $chain];
	}

	/**
	 * Fast cache-only lookup of a previously resolved PTR hostname. Never performs DNS or DB I/O.
	 *
	 * @return array{hostname: ?string, verified: bool, status: string}|null
	 */
	public function getCachedHostname(string $clientIp): ?array
	{
		$normalized = IpCidrNormalizer::normalizeIp($clientIp);
		if (null === $normalized) {
			return null;
		}

		try {
			$item = $this->cache->getItem(self::ptrCacheKey($normalized));
			if (!$item->isHit()) {
				return null;
			}
			$value = $item->get();
			if (!is_array($value) || !isset($value['status']) || !is_string($value['status'])) {
				return null;
			}

			return [
				'hostname' => isset($value['hostname']) && is_string($value['hostname']) ? $value['hostname'] : null,
				'verified' => (bool) ($value['verified'] ?? false),
				'status' => $value['status'],
			];
		} catch (\Throwable) {
			return null;
		}
	}

	public function cacheHostnameResult(string $clientIp, ?string $hostname, bool $verified, string $status): void
	{
		$normalized = IpCidrNormalizer::normalizeIp($clientIp);
		if (null === $normalized) {
			return;
		}

		try {
			$item = $this->cache->getItem(self::ptrCacheKey($normalized));
			$item->set([
				'hostname' => $hostname,
				'verified' => $verified,
				'status' => $status,
			]);
			$item->expiresAfter(FirewallVisitor::STATUS_RESOLVED === $status ? self::PTR_RESOLVED_TTL : self::PTR_UNRESOLVED_TTL);
			$this->cache->save($item);
		} catch (\Throwable) {
			// Cache failures are non-fatal.
		}
	}

	public static function isPublicIp(string $ip): bool
	{
		return false !== filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
	}

	/**
	 * Persists visitor telemetry (with 30s write-coalescing) and schedules background DNS resolution
	 * when no fresh PTR result is cached and no lookup is already in-flight.
	 *
	 * Intended to run in `kernel.terminate` after the HTTP response has been sent.
	 *
	 * @param list<string> $ipChain
	 */
	public function recordAndScheduleResolution(
		string $clientIp,
		array $ipChain,
		int $siteId,
		string $method,
		string $path,
		string $action,
	): void {
		if ('consumer' === $this->applicationRole) {
			return;
		}

		$normalized = IpCidrNormalizer::normalizeIp($clientIp);
		if (null === $normalized) {
			return;
		}

		$publicIp = self::isPublicIp($normalized);
		$initialStatus = $publicIp ? FirewallVisitor::STATUS_PENDING : FirewallVisitor::STATUS_UNRESOLVED;

		$this->persistWithCoalescing($normalized, $ipChain, $siteId, $method, $path, $action, $initialStatus);

		if (!$publicIp || in_array($action, ['ip_block', 'dos', 'throttle'], true)) {
			return;
		}

		$this->scheduleDnsResolutionIfNeeded($normalized, $siteId);
	}

	/**
	 * Fixed-window write coalescing: flushes immediately on first-seen, then at most once per
	 * 30s window (or when pending hits reach 50, or at most one action-flip flush per window).
	 *
	 * @param list<string> $ipChain
	 */
	private function persistWithCoalescing(
		string $ip,
		array $ipChain,
		int $siteId,
		string $method,
		string $path,
		string $action,
		string $initialStatus,
	): void {
		$coalesceKey = self::WRITE_COALESCE_PREFIX.hash('sha256', $siteId.'|'.$ip);
		$now = time();
		$hitDelta = 1;
		$actionFlipped = false;

		try {
			$item = $this->cache->getItem($coalesceKey);
			if ($item->isHit()) {
				$state = $item->get();
				$lastAction = is_array($state) && is_string($state['action'] ?? null) ? $state['action'] : null;
				$pendingHits = is_array($state) && is_int($state['pending'] ?? null) ? $state['pending'] : 0;
				$flushedAt = is_array($state) && is_int($state['flushedAt'] ?? null) ? $state['flushedAt'] : $now;
				$alreadyFlipped = is_array($state) && is_bool($state['actionFlipped'] ?? null) ? $state['actionFlipped'] : false;

				$windowElapsed = ($now - $flushedAt) >= self::WRITE_COALESCE_TTL;
				$allowFlipFlush = $lastAction !== $action && !$alreadyFlipped;
				$batchReady = $pendingHits + 1 >= self::WRITE_FLUSH_BATCH;

				if (!$windowElapsed && !$allowFlipFlush && !$batchReady) {
					if ('ip_block' !== $action) {
						$item->set([
							'action' => $action,
							'pending' => min(10000, $pendingHits + 1),
							'flushedAt' => $flushedAt,
							'actionFlipped' => $alreadyFlipped,
						]);
						$item->expiresAfter(self::WRITE_STATE_TTL);
						$this->cache->save($item);
					}

					return;
				}

				$hitDelta = 1 + $pendingHits;
				$actionFlipped = !$windowElapsed && $allowFlipFlush;
			}

			$this->visitors->recordVisit(
				siteId: $siteId,
				ipAddress: $ip,
				ipChain: count($ipChain) > 1 ? $ipChain : null,
				method: $method,
				path: $path,
				action: $action,
				hitDelta: $hitDelta,
				initialHostnameStatus: $initialStatus,
			);

			$item->set([
				'action' => $action,
				'pending' => 0,
				'flushedAt' => $now,
				'actionFlipped' => $actionFlipped,
			]);
			$item->expiresAfter(self::WRITE_STATE_TTL);
			$this->cache->save($item);
		} catch (\Throwable $exception) {
			$this->logger->warning('Firewall visitor persistence failed.', [
				'site_id' => $siteId,
				'ip' => $ip,
				'exception' => $exception,
			]);
		}
	}

	private function scheduleDnsResolutionIfNeeded(string $ip, int $siteId): void
	{
		if (null !== $this->getCachedHostname($ip)) {
			return;
		}

		$queueKey = self::PTR_QUEUE_PREFIX.hash('sha256', $ip);
		try {
			$queueItem = $this->cache->getItem($queueKey);
			if ($queueItem->isHit()) {
				return;
			}

			if (!$this->claimDnsBudget($ip)) {
				return;
			}

			$queueItem->set(true);
			$queueItem->expiresAfter(self::PTR_QUEUE_TTL);
			$this->cache->save($queueItem);

			$this->messageBus->dispatch(new ResolveFirewallVisitorHostnameMessage(
				ipAddress: $ip,
				siteId: $siteId,
				requestedAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
			));
		} catch (\Throwable $exception) {
			$this->logger->warning('Could not schedule firewall visitor hostname resolution.', [
				'site_id' => $siteId,
				'ip' => $ip,
				'exception' => $exception,
			]);
		}
	}

	private function claimDnsBudget(string $ip): bool
	{
		$bucket = (int) floor(time() / self::DNS_BUDGET_WINDOW);
		$globalKey = self::DNS_GLOBAL_KEY.'_'.$bucket;
		$globalItem = $this->cache->getItem($globalKey);
		$globalCount = $globalItem->isHit() && is_int($globalItem->get()) ? $globalItem->get() : 0;
		if ($globalCount >= self::DNS_GLOBAL_LIMIT) {
			return false;
		}

		$subnet = IpCidrNormalizer::subnetKey($ip);
		$subnetItem = null;
		$subnetCount = 0;
		if (null !== $subnet) {
			$subnetKey = self::DNS_SUBNET_PREFIX.hash('sha256', $subnet.'|'.$bucket);
			$subnetItem = $this->cache->getItem($subnetKey);
			$subnetCount = $subnetItem->isHit() && is_int($subnetItem->get()) ? $subnetItem->get() : 0;
			if ($subnetCount >= self::DNS_SUBNET_LIMIT) {
				return false;
			}
		}

		$globalItem->set($globalCount + 1);
		$globalItem->expiresAfter(self::DNS_BUDGET_WINDOW + 10);
		$this->cache->save($globalItem);

		if (null !== $subnetItem) {
			$subnetItem->set($subnetCount + 1);
			$subnetItem->expiresAfter(self::DNS_BUDGET_WINDOW + 10);
			$this->cache->save($subnetItem);
		}

		return true;
	}

	public static function ptrCacheKey(string $normalizedIp): string
	{
		return self::PTR_CACHE_PREFIX.hash('sha256', $normalizedIp);
	}
}
