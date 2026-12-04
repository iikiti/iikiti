<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\Redirects\Entity\RedirectNotFoundLog;
use iikiti\Extension\Redirects\Entity\RedirectRule;
use iikiti\Extension\Redirects\Repository\RedirectNotFoundLogRepository;

/**
 * Bounded 404 hit tracking, noise filtering, LRU eviction, retention pruning,
 * and one-click resolution into redirect rules.
 */
final readonly class NotFoundMonitorService
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private RedirectNotFoundLogRepository $logs,
		private RedirectPathNormalizer $normalizer,
		private RedirectSettings $settings,
		private RedirectManager $redirectManager,
		private SiteRepository $sites,
		private PluginActivationChecker $activationChecker,
		private DatabaseTableNameResolver $tableNames,
		private AuditRecorder $audit,
	) {
	}

	public function recordHit(int $siteId, string $rawPath, ?string $referrer, ?string $userAgent): void
	{
		if ($siteId <= 0) {
			return;
		}
		$site = $this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		if (!$site instanceof Site) {
			return;
		}
		if (!$this->activationChecker->isActiveForSite(RedirectSettings::PLUGIN_SLUG, $site)) {
			return;
		}
		$siteSettings = $this->settings->forSite($site);
		if (!$siteSettings['track_404']) {
			return;
		}

		$normalized = $this->normalizer->normalizeRequestPath($rawPath);
		if (null === $normalized) {
			return;
		}
		if ($this->matchesIgnoredPattern($normalized, $siteSettings['ignored_404_patterns'])) {
			return;
		}

		$cleanReferrer = $this->sanitizeReferrer($referrer);
		$cleanUserAgent = $this->sanitizeUserAgent($userAgent);
		$pathHash = hash('sha256', $normalized);

		$conn = $this->entityManager->getConnection();
		$inserted = $conn->fetchOne(
			$this->tableNames->qualifySql(
				'INSERT INTO redirect_not_found_logs (site_id, path, path_hash, hit_count, first_seen_at, last_seen_at, last_referrer, last_user_agent, status) '.
				'VALUES (:siteId, :path, :pathHash, 1, date_trunc(\'second\', NOW()), date_trunc(\'second\', NOW()), :referrer, :userAgent, \'open\') '.
				'ON CONFLICT (site_id, path_hash) DO UPDATE SET '.
				'hit_count = redirect_not_found_logs.hit_count + 1, '.
				'last_seen_at = date_trunc(\'second\', NOW()), '.
				'last_referrer = COALESCE(EXCLUDED.last_referrer, redirect_not_found_logs.last_referrer), '.
				'last_user_agent = COALESCE(EXCLUDED.last_user_agent, redirect_not_found_logs.last_user_agent) '.
				'RETURNING (xmax = 0) AS inserted',
			),
			[
				'siteId' => $siteId,
				'path' => $normalized,
				'pathHash' => $pathHash,
				'referrer' => $cleanReferrer,
				'userAgent' => $cleanUserAgent,
			],
		);

		$wasInserted = true === $inserted || 't' === $inserted || 1 === $inserted || '1' === $inserted;
		if ($wasInserted) {
			$this->enforceRowCap($siteId, $siteSettings['max_404_entries']);
		}
	}

	/**
	 * @param array{
	 *     status?: ?string,
	 *     sort?: string,
	 *     search?: ?string,
	 *     page?: int,
	 *     limit?: int
	 * } $filters
	 *
	 * @return array{items: list<RedirectNotFoundLog>, total: int, page: int, limit: int}
	 */
	public function list(int $siteId, array $filters = []): array
	{
		return $this->logs->searchForSite($siteId, $filters);
	}

	public function findForSite(int $siteId, int $id): ?RedirectNotFoundLog
	{
		$log = $this->logs->find($id);
		if (!$log instanceof RedirectNotFoundLog || $log->getSiteId() !== $siteId) {
			return null;
		}

		return $log;
	}

	/**
	 * Creates a redirect rule from a 404 entry and marks the entry resolved.
	 *
	 * @param array<string, mixed> $ruleInput
	 *
	 * @return array{log: RedirectNotFoundLog, rule: RedirectRule, warnings: list<string>}
	 */
	public function resolve(Site $site, RedirectNotFoundLog $log, array $ruleInput, ?int $actorUserId = null): array
	{
		$payload = array_merge($ruleInput, [
			'sourcePattern' => $ruleInput['sourcePattern'] ?? $log->getPath(),
			'matchType' => $ruleInput['matchType'] ?? RedirectRule::MATCH_EXACT,
		]);

		/** @var array{rule: RedirectRule, warnings: list<string>} $created */
		$created = $this->entityManager->getConnection()->transactional(function () use ($site, $log, $payload, $actorUserId): array {
			$result = $this->redirectManager->create($site, $payload, $actorUserId);
			$rule = $result['rule'];

			$log->setStatus(RedirectNotFoundLog::STATUS_RESOLVED);
			$log->setResolvedRedirectId($rule->getId());
			$log->setResolvedAt(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
			$this->entityManager->flush();

			return $result;
		});

		$rule = $created['rule'];

		$this->audit->record(
			action: 'not_found_resolve',
			summary: sprintf('Resolved 404 path "%s" into redirect #%d', $log->getPath(), (int) $rule->getId()),
			objectType: 'RedirectNotFoundLog',
			objectId: (int) $log->getId(),
			details: ['siteId' => (int) $site->getId(), 'redirectId' => $rule->getId()],
		);

		return [
			'log' => $log,
			'rule' => $rule,
			'warnings' => $created['warnings'],
		];
	}

	public function setIgnored(RedirectNotFoundLog $log, bool $ignored): RedirectNotFoundLog
	{
		$log->setStatus($ignored ? RedirectNotFoundLog::STATUS_IGNORED : RedirectNotFoundLog::STATUS_OPEN);
		$this->entityManager->flush();

		return $log;
	}

	public function delete(RedirectNotFoundLog $log): void
	{
		$this->entityManager->remove($log);
		$this->entityManager->flush();
	}

	public function clear(int $siteId, ?string $status = null, ?int $olderThanDays = null): int
	{
		$sql = 'DELETE FROM redirect_not_found_logs WHERE site_id = :siteId';
		$params = ['siteId' => $siteId];

		if (null !== $status && '' !== $status && 'all' !== $status) {
			if (!in_array($status, RedirectNotFoundLog::VALID_STATUSES, true)) {
				throw new \InvalidArgumentException(sprintf('Invalid status "%s".', $status));
			}
			$sql .= ' AND status = :status';
			$params['status'] = $status;
		}
		if (null !== $olderThanDays && $olderThanDays > 0) {
			$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', $olderThanDays));
			$sql .= ' AND last_seen_at < :cutoff';
			$params['cutoff'] = $cutoff->format('Y-m-d H:i:sP');
		}

		$deleted = (int) $this->entityManager->getConnection()->executeStatement(
			$this->tableNames->qualifySql($sql),
			$params,
		);

		if ($deleted > 0) {
			$this->audit->record(
				action: 'not_found_clear',
				summary: sprintf('Cleared %d 404 log entry(s)', $deleted),
				objectType: 'RedirectNotFoundLog',
				details: ['siteId' => $siteId, 'status' => $status, 'olderThanDays' => $olderThanDays, 'deleted' => $deleted],
			);
		}

		return $deleted;
	}

	public function prune(?int $siteId = null, ?int $retentionDays = null): int
	{
		$conn = $this->entityManager->getConnection();
		if (null !== $siteId && null !== $retentionDays) {
			$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', max(1, $retentionDays)));

			return (int) $conn->executeStatement(
				$this->tableNames->qualifySql('DELETE FROM redirect_not_found_logs WHERE site_id = :siteId AND status = \'open\' AND last_seen_at < :cutoff'),
				['siteId' => $siteId, 'cutoff' => $cutoff->format('Y-m-d H:i:sP')],
			);
		}

		/** @var list<Site> $targetSites */
		$targetSites = null !== $siteId ?
			array_filter([$this->sites->find($siteId, null, null, ['filterBySite' => false, 'filterByPublished' => false])]) :
			$this->sites->findAll();

		$totalDeleted = 0;
		foreach ($targetSites as $site) {
			$sid = $site->getId();
			if (null === $sid) {
				continue;
			}
			$days = $retentionDays ?? $this->settings->forSite($site)['retention_days'];
			$cutoff = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', max(1, $days)));
			$totalDeleted += (int) $conn->executeStatement(
				$this->tableNames->qualifySql('DELETE FROM redirect_not_found_logs WHERE site_id = :siteId AND status = \'open\' AND last_seen_at < :cutoff'),
				['siteId' => (int) $sid, 'cutoff' => $cutoff->format('Y-m-d H:i:sP')],
			);
		}

		return $totalDeleted;
	}

	private function enforceRowCap(int $siteId, int $maxEntries): void
	{
		$conn = $this->entityManager->getConnection();
		$count = (int) $conn->fetchOne(
			$this->tableNames->qualifySql('SELECT COUNT(*) FROM redirect_not_found_logs WHERE site_id = :siteId AND status = \'open\''),
			['siteId' => $siteId],
		);
		$excess = $count - $maxEntries;
		if ($excess <= 0) {
			return;
		}

		$conn->executeStatement(
			$this->tableNames->qualifySql(
				'DELETE FROM redirect_not_found_logs WHERE id IN ('.
				'SELECT id FROM redirect_not_found_logs WHERE site_id = :siteId AND status = \'open\' ORDER BY last_seen_at ASC LIMIT :excess'.
				')',
			),
			['siteId' => $siteId, 'excess' => $excess],
			['excess' => \Doctrine\DBAL\ParameterType::INTEGER],
		);
	}

	/**
	 * @param list<string> $patterns
	 */
	private function matchesIgnoredPattern(string $normalizedPath, array $patterns): bool
	{
		foreach ($patterns as $pattern) {
			if (fnmatch(strtolower($pattern), $normalizedPath, FNM_CASEFOLD)) {
				return true;
			}
		}

		return false;
	}

	private function sanitizeReferrer(?string $referrer): ?string
	{
		if (null === $referrer || '' === trim($referrer)) {
			return null;
		}
		$parsed = parse_url(trim($referrer));
		if (!is_array($parsed) || !isset($parsed['host'])) {
			return null;
		}
		$scheme = isset($parsed['scheme']) ? strtolower($parsed['scheme']) : 'https';
		if (!in_array($scheme, ['http', 'https'], true)) {
			return null;
		}
		$port = isset($parsed['port']) ? ':'.$parsed['port'] : '';
		$path = $parsed['path'] ?? '/';
		$clean = sprintf('%s://%s%s%s', $scheme, $parsed['host'], $port, $path);
		$clean = preg_replace('/[\x00-\x1F\x7F]/', '', $clean) ?? '';

		return '' === $clean ? null : substr($clean, 0, 512);
	}

	private function sanitizeUserAgent(?string $userAgent): ?string
	{
		if (null === $userAgent || '' === trim($userAgent)) {
			return null;
		}
		$clean = preg_replace('/[\x00-\x1F\x7F]/', '', trim($userAgent)) ?? '';

		return '' === $clean ? null : substr($clean, 0, 255);
	}
}
