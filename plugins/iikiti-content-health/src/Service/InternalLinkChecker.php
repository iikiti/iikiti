<?php

declare(strict_types=1);

namespace iikiti\Extension\ContentHealth\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\ContentHealth\Dto\LinkCheckResult;
use Symfony\Component\Routing\Exception\ExceptionInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * In-process internal link & referrer resolver (zero HTTP calls).
 * Verifies paths against live site pages (`content_publishing_states.is_live`),
 * registered Symfony routes, and DAM media endpoints.
 */
final readonly class InternalLinkChecker
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private ?RouterInterface $router = null,
	) {
	}

	/**
	 * Batch-loads normalized live page paths => object_id for a site.
	 *
	 * @return array<string, int>
	 */
	public function loadLivePagePathMap(int $siteId): array
	{
		$conn = $this->entityManager->getConnection();
		$sql = $this->tableNames->qualifySql(
			'SELECT o.id, o.page_path FROM objects o '.
			'INNER JOIN content_publishing_states cps ON cps.object_id = o.id AND cps.site_id = :siteId '.
			'WHERE o.site_id = :siteId AND o.type = \'page\' AND cps.is_live = TRUE AND o.page_path IS NOT NULL',
		);

		try {
			$rows = $conn->fetchAllAssociative($sql, ['siteId' => $siteId]);
		} catch (\Throwable) {
			return [];
		}

		$map = [];
		foreach ($rows as $row) {
			$path = is_string($row['page_path'] ?? null) ? $this->normalizePath($row['page_path']) : null;
			$id = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
			if (null !== $path && null !== $id) {
				$map[$path] = $id;
			}
		}

		return $map;
	}

	/**
	 * Targeted single-path live page/route lookup (LIMIT 1, zero full-site scan).
	 */
	public function checkSinglePath(int $siteId, string $rawPath): LinkCheckResult
	{
		$normalized = $this->normalizePath($rawPath);
		if (null === $normalized) {
			return LinkCheckResult::broken('invalid_url');
		}

		$conn = $this->entityManager->getConnection();
		$sql = $this->tableNames->qualifySql(
			'SELECT o.id FROM objects o '.
			'INNER JOIN content_publishing_states cps ON cps.object_id = o.id AND cps.site_id = :siteId '.
			'WHERE o.site_id = :siteId AND o.type = \'page\' AND o.page_path = :path AND cps.is_live = TRUE '.
			'LIMIT 1',
		);
		try {
			$pageId = $conn->fetchOne($sql, ['siteId' => $siteId, 'path' => $normalized]);
			if (false !== $pageId && is_numeric($pageId)) {
				return LinkCheckResult::ok(200, (int) $pageId);
			}
		} catch (\Throwable) {
			// Fall through to router check
		}

		if (null !== $this->router) {
			try {
				$matched = $this->router->match($normalized);
				$routeName = is_string($matched['_route'] ?? null) ? $matched['_route'] : '';
				if ('' !== $routeName && !str_contains(strtolower($routeName), 'page') && !str_contains(strtolower($routeName), 'catch')) {
					return LinkCheckResult::ok(200);
				}
			} catch (ExceptionInterface) {
				// Not a static Symfony route
			}
		}

		return LinkCheckResult::broken('not_found', 404);
	}

	/**
	 * @param array<string, int>|null $livePageMap Optional preloaded map from {@see loadLivePagePathMap()}
	 */
	public function checkPath(int $siteId, string $rawPath, ?array $livePageMap = null): LinkCheckResult
	{
		if (null === $livePageMap) {
			return $this->checkSinglePath($siteId, $rawPath);
		}

		$normalized = $this->normalizePath($rawPath);
		if (null === $normalized) {
			return LinkCheckResult::broken('invalid_url');
		}

		if (isset($livePageMap[$normalized])) {
			return LinkCheckResult::ok(200, $livePageMap[$normalized]);
		}

		if (str_starts_with($normalized, '/media/') || str_starts_with($normalized, '/build/')) {
			return LinkCheckResult::ok(200);
		}

		if (null !== $this->router) {
			try {
				$matched = $this->router->match($normalized);
				$routeName = is_string($matched['_route'] ?? null) ? $matched['_route'] : '';
				// Ignore catch-all page/object routes which would otherwise match any path
				if ('' !== $routeName && !str_contains(strtolower($routeName), 'page') && !str_contains(strtolower($routeName), 'catch')) {
					return LinkCheckResult::ok(200);
				}
			} catch (ExceptionInterface) {
				// Not a static Symfony route
			}
		}

		return LinkCheckResult::broken('not_found', 404);
	}

	public function normalizePath(string $rawPath): ?string
	{
		$pathOnly = explode('#', explode('?', trim($rawPath), 2)[0], 2)[0];
		if ('' === $pathOnly) {
			return null;
		}
		if (!UriHelper::isSafeInternalPath($pathOnly, allowQuery: false, allowFragment: false)) {
			return null;
		}

		return '/'.trim($pathOnly, '/');
	}
}
