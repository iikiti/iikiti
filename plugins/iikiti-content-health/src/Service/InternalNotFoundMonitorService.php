<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\ContentHealth\Entity\ContentHealthNotFoundIssue;
use Psr\Cache\CacheItemPoolInterface;

/**
 * Passive, low-priority, DoS/DDoS-hardened monitor for 404 hits whose Referer
 * is on the same site domain AND resolves in-process to a valid non-404 route.
 *
 * Never creates workflow tasks, never sends notifications, never writes per-hit
 * audit logs, and never makes outbound HTTP requests.
 */
final readonly class InternalNotFoundMonitorService
{
	private const SURGE_COOLDOWN_SECONDS = 300;
	private const PAIR_DEDUP_SECONDS = 60;
	private const REFERRER_CACHE_SECONDS = 300;

	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private SiteRepository $sites,
		private ContentHealthSettings $settings,
		private InternalLinkChecker $internalChecker,
		private AuditRecorder $audit,
		private ?CacheItemPoolInterface $cache = null,
	) {
	}

	/**
	 * Records a same-domain-referrer 404 if it passes all DoS/DDoS rate limits,
	 * surge circuit-breaker, deduplication cooldown, and in-process referrer-not-404 checks.
	 *
	 * @return bool True if recorded/incremented in DB, false if shed/ignored
	 */
	public function recordIfValid(int $siteId, string $normalizedPath, string $normalizedReferrerPath, string $clientIpHash): bool
	{
		if ($siteId <= 0 || $normalizedPath === $normalizedReferrerPath) {
			return false;
		}

		// Fail closed if cache is unavailable or site surge circuit breaker is open (before any DB hit)
		if (null === $this->cache || $this->isCircuitOpen($siteId)) {
			return false;
		}

		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			return false;
		}
		$cfg = $this->settings->forSite($site);
		if (!$cfg['not_found_monitor_enabled']) {
			return false;
		}

		// Layer 1 & 2: Per-IP rate limit & per-site surge circuit breaker
		if (!$this->consumeIpQuota($siteId, $clientIpHash, $cfg['not_found_rate_limit_per_ip_per_min'])) {
			return false;
		}
		if (!$this->consumeSiteSurgeQuota($siteId, $cfg['not_found_site_surge_limit_per_min'])) {
			return false;
		}

		// Truncate before hashing to match ContentHealthNotFoundIssue::__construct()
		$truncatedPath = substr($normalizedPath, 0, 512);
		$truncatedRefPath = substr($normalizedReferrerPath, 0, 512);

		// Layer 3: 60s deduplication cooldown per (site, referrer, path)
		$pathHash = hash('sha256', $truncatedPath);
		$refHash = hash('sha256', $truncatedRefPath);
		if (!$this->acquirePairCooldown($siteId, $refHash, $pathHash)) {
			return false;
		}

		// Layer 4: In-process referrer-is-not-404 check (zero self-HTTP calls, 5-min cache)
		$referrerCheck = $this->verifyReferrerNot404($siteId, $truncatedRefPath, $refHash);
		if (!$referrerCheck['valid']) {
			return false;
		}

		$conn = $this->entityManager->getConnection();
		$inserted = $conn->fetchOne(
			$this->tableNames->qualifySql(
				'INSERT INTO content_health_not_found_issues '.
				'(site_id, path, path_hash, referrer_path, referrer_path_hash, referrer_object_id, priority, status, hit_count, first_seen_at, last_seen_at) '.
				'VALUES (:siteId, :path, :pathHash, :refPath, :refHash, :refObjId, \'low\', \'open\', 1, NOW(), NOW()) '.
				'ON CONFLICT (site_id, referrer_path_hash, path_hash) DO UPDATE SET '.
				'hit_count = content_health_not_found_issues.hit_count + 1, '.
				'last_seen_at = NOW(), '.
				'status = CASE WHEN content_health_not_found_issues.status = \'resolved\' THEN \'open\' ELSE content_health_not_found_issues.status END, '.
				'resolved_at = CASE WHEN content_health_not_found_issues.status = \'resolved\' THEN NULL ELSE content_health_not_found_issues.resolved_at END, '.
				'referrer_object_id = COALESCE(EXCLUDED.referrer_object_id, content_health_not_found_issues.referrer_object_id) '.
				'RETURNING (xmax = 0) AS inserted',
			),
			[
				'siteId' => $siteId,
				'path' => $truncatedPath,
				'pathHash' => $pathHash,
				'refPath' => $truncatedRefPath,
				'refHash' => $refHash,
				'refObjId' => $referrerCheck['objectId'],
			],
		);

		$wasInserted = true === $inserted || 't' === $inserted || 1 === $inserted || '1' === $inserted;
		if ($wasInserted) {
			$this->enforceRowCap($siteId, $cfg['not_found_max_entries']);
		}

		return true;
	}

	public function pruneExpired(?int $siteId = null): int
	{
		$conn = $this->entityManager->getConnection();
		$targets = null !== $siteId ?
			array_filter([$this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false])]) :
			$this->sites->findAll();

		$deleted = 0;
		foreach ($targets as $site) {
			if (null === $site->getId()) {
				continue;
			}
			$sid = (int) $site->getId();
			$days = $this->settings->forSite($site)['not_found_retention_days'];
			$cutoff = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->modify(sprintf('-%d days', max(1, $days)));
			$deleted += (int) $conn->executeStatement(
				$this->tableNames->qualifySql('DELETE FROM content_health_not_found_issues WHERE site_id = :siteId AND last_seen_at < :cutoff'),
				['siteId' => $sid, 'cutoff' => $cutoff->format('Y-m-d H:i:sP')],
			);
		}

		return $deleted;
	}

	public function clearForSite(int $siteId, ?string $status = null): int
	{
		$sql = 'DELETE FROM content_health_not_found_issues WHERE site_id = :siteId';
		$params = ['siteId' => $siteId];
		if (null !== $status && in_array($status, [ContentHealthNotFoundIssue::STATUS_OPEN, ContentHealthNotFoundIssue::STATUS_IGNORED, ContentHealthNotFoundIssue::STATUS_RESOLVED], true)) {
			$sql .= ' AND status = :status';
			$params['status'] = $status;
		}
		$deleted = (int) $this->entityManager->getConnection()->executeStatement($this->tableNames->qualifySql($sql), $params);
		if ($deleted > 0) {
			$this->audit->record(
				action: 'health_404_clear',
				summary: sprintf('Cleared %d passive visitor 404 issue(s)', $deleted),
				objectType: 'ContentHealthNotFoundIssue',
				details: ['status' => $status, 'deleted' => $deleted],
				siteId: $siteId,
			);
		}

		return $deleted;
	}

	private function isCircuitOpen(int $siteId): bool
	{
		if (null === $this->cache) {
			return false;
		}
		$item = $this->cache->getItem(sprintf('ch_404_cb_%d', $siteId));

		return $item->isHit();
	}

	private function consumeIpQuota(int $siteId, string $ipHash, int $limitPerMin): bool
	{
		if (null === $this->cache) {
			return true;
		}
		$bucket = gmdate('YmdHi');
		$item = $this->cache->getItem(sprintf('ch_404_ip_%d_%s_%s', $siteId, substr($ipHash, 0, 16), $bucket));
		$count = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		if ($count >= $limitPerMin) {
			return false;
		}
		$item->set($count + 1)->expiresAfter(65);
		$this->cache->save($item);

		return true;
	}

	private function consumeSiteSurgeQuota(int $siteId, int $limitPerMin): bool
	{
		if (null === $this->cache) {
			return true;
		}
		$bucket = gmdate('YmdHi');
		$item = $this->cache->getItem(sprintf('ch_404_site_%d_%s', $siteId, $bucket));
		$count = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		if ($count >= $limitPerMin) {
			$cb = $this->cache->getItem(sprintf('ch_404_cb_%d', $siteId));
			$cb->set(true)->expiresAfter(self::SURGE_COOLDOWN_SECONDS);
			$this->cache->save($cb);

			return false;
		}
		$item->set($count + 1)->expiresAfter(65);
		$this->cache->save($item);

		return true;
	}

	private function acquirePairCooldown(int $siteId, string $refHash, string $pathHash): bool
	{
		if (null === $this->cache) {
			return true;
		}
		$item = $this->cache->getItem(sprintf('ch_404_pair_%d_%s_%s', $siteId, substr($refHash, 0, 16), substr($pathHash, 0, 16)));
		if ($item->isHit()) {
			return false;
		}
		$item->set(true)->expiresAfter(self::PAIR_DEDUP_SECONDS);
		$this->cache->save($item);

		return true;
	}

	/**
	 * @return array{valid: bool, objectId: ?int}
	 */
	private function verifyReferrerNot404(int $siteId, string $normalizedReferrerPath, string $refHash): array
	{
		if (null !== $this->cache) {
			$item = $this->cache->getItem(sprintf('ch_404_ref_%d_%s', $siteId, substr($refHash, 0, 24)));
			if ($item->isHit() && is_array($item->get())) {
				$cached = $item->get();

				return [
					'valid' => (bool) ($cached['valid'] ?? false),
					'objectId' => isset($cached['objectId']) && is_int($cached['objectId']) ? $cached['objectId'] : null,
				];
			}
		}

		$result = $this->internalChecker->checkSinglePath($siteId, $normalizedReferrerPath);
		$payload = ['valid' => $result->ok, 'objectId' => $result->resolvedObjectId];

		if (null !== $this->cache) {
			$item = $this->cache->getItem(sprintf('ch_404_ref_%d_%s', $siteId, substr($refHash, 0, 24)));
			$item->set($payload)->expiresAfter(self::REFERRER_CACHE_SECONDS);
			$this->cache->save($item);
		}

		return $payload;
	}

	private function enforceRowCap(int $siteId, int $maxEntries): void
	{
		$conn = $this->entityManager->getConnection();
		$count = (int) $conn->fetchOne(
			$this->tableNames->qualifySql('SELECT COUNT(*) FROM content_health_not_found_issues WHERE site_id = :siteId AND status = \'open\''),
			['siteId' => $siteId],
		);
		$excess = $count - $maxEntries;
		if ($excess <= 0) {
			return;
		}

		$conn->executeStatement(
			$this->tableNames->qualifySql(
				'DELETE FROM content_health_not_found_issues WHERE id IN ('.
				'SELECT id FROM content_health_not_found_issues WHERE site_id = :siteId AND status = \'open\' ORDER BY last_seen_at ASC LIMIT :excess'.
				')',
			),
			['siteId' => $siteId, 'excess' => $excess],
			['excess' => \Doctrine\DBAL\ParameterType::INTEGER],
		);
	}
}
