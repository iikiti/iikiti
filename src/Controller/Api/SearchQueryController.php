<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Search\Service\SearchHit;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\CMS\Search\Service\SearchService;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * API-first HTTP query endpoints for public site search, autocomplete,
 * and admin search diagnostics.
 */
#[AsController]
final class SearchQueryController extends AbstractController
{
	private const MAX_PUBLIC_QUERY_LENGTH = 500;
	private const MAX_AUTOCOMPLETE_QUERY_LENGTH = 100;

	public function __construct(
		private readonly SearchService $searchService,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/api/search', name: 'api_public_search', methods: ['GET'])]
	public function searchPublic(Request $request): JsonResponse
	{
		try {
			$query = $this->requireQuery($request, self::MAX_PUBLIC_QUERY_LENGTH);
			$mode = $this->parseMode($request->query->get('mode', SearchParams::MODE_HYBRID));
			$limit = $this->parseBoundedInt($request->query->get('limit'), 20, 1, 50, 'limit');
			$offset = $this->parseBoundedInt($request->query->get('offset'), 0, 0, 1000, 'offset');
			$highlight = $this->parseBool($request->query->get('highlight'), true);
			$filters = $this->parsePublicFilters($request);
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
		}

		$result = $this->searchService->searchFrontend($query, [
			'mode' => $mode,
			'limit' => $limit,
			'offset' => $offset,
			'highlight' => $highlight,
			'filters' => $filters,
			'includeScoreDetails' => false,
		]);

		$publicBanners = array_map(static function (array $banner): array {
			$public = [
				'title' => $banner['title'] ?? '',
				'placement' => $banner['placement'] ?? 'top',
				'variant' => $banner['variant'] ?? 'promo',
			];
			foreach (['body', 'ctaLabel', 'ctaUrl', 'imageUrl'] as $key) {
				if (isset($banner[$key])) {
					$public[$key] = $banner[$key];
				}
			}

			return $public;
		}, $result->banners);

		$payload = [
			'query' => $query,
			'mode' => $result->mode,
			'total' => $result->total,
			'limit' => $result->limit,
			'offset' => $result->offset,
			'elapsedMs' => round($result->elapsedMs, 2),
			'banners' => $publicBanners,
			'hits' => array_map(
				fn (SearchHit $hit): array => $this->formatHit($hit, includeScores: false),
				$result->hits,
			),
		];
		if (null !== $result->rewrittenQuery) {
			$payload['rewrittenQuery'] = $result->rewrittenQuery;
		}

		return new JsonResponse($payload, JsonResponse::HTTP_OK, [
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Authorization, Cookie, X-AUTH-TOKEN',
		]);
	}

	#[Route('/api/search/autocomplete', name: 'api_public_search_autocomplete', methods: ['GET'])]
	public function autocomplete(Request $request): JsonResponse
	{
		$rawQuery = $request->query->get('q');
		$query = is_string($rawQuery) ? trim($rawQuery) : '';
		if ('' === $query) {
			return new JsonResponse(['query' => '', 'suggestions' => []]);
		}
		if (mb_strlen($query) > self::MAX_AUTOCOMPLETE_QUERY_LENGTH) {
			return new JsonResponse(
				['error' => sprintf('Query parameter "q" must not exceed %d characters.', self::MAX_AUTOCOMPLETE_QUERY_LENGTH)],
				JsonResponse::HTTP_BAD_REQUEST,
			);
		}

		try {
			$limit = $this->parseBoundedInt($request->query->get('limit'), 10, 1, 20, 'limit');
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
		}

		return new JsonResponse([
			'query' => $query,
			'suggestions' => $this->searchService->autocomplete($query, $limit),
		], JsonResponse::HTTP_OK, [
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Authorization, Cookie, X-AUTH-TOKEN',
		]);
	}

	#[Route('/api/admin/search/query', name: 'api_admin_search_query', methods: ['GET'])]
	public function searchAdmin(Request $request): JsonResponse
	{
		$this->denyAccessUnlessGranted('ROLE_ADMIN');

		try {
			$query = $this->requireQuery($request, self::MAX_PUBLIC_QUERY_LENGTH);
			$slug = $this->parseSlug($request->query->get('slug', 'admin'));
			$mode = $this->parseMode($request->query->get('mode', SearchParams::MODE_HYBRID));
			$limit = $this->parseBoundedInt($request->query->get('limit'), 20, 1, 100, 'limit');
			$offset = $this->parseBoundedInt($request->query->get('offset'), 0, 0, 5000, 'offset');
			$highlight = $this->parseBool($request->query->get('highlight'), true);
			$debug = $this->parseBool($request->query->get('debug'), false);
		} catch (\InvalidArgumentException $exception) {
			return new JsonResponse(['error' => $exception->getMessage()], JsonResponse::HTTP_BAD_REQUEST);
		}

		$user = $this->getUser();
		$includeAllSites = $user instanceof User && $this->siteAccessPolicy->isGlobalAdmin($user);

		$options = [
			'mode' => $mode,
			'limit' => $limit,
			'offset' => $offset,
			'highlight' => $highlight,
			'includeScoreDetails' => $debug,
		];

		$result = 'admin' === $slug ?
			$this->searchService->searchAdmin($query, $options, $includeAllSites) :
			$this->searchService->searchAdminBySlug($slug, $query, $options, $includeAllSites);

		$payload = [
			'query' => $query,
			'slug' => $slug,
			'mode' => $result->mode,
			'degraded' => $result->degraded,
			'total' => $result->total,
			'limit' => $result->limit,
			'offset' => $result->offset,
			'elapsedMs' => round($result->elapsedMs, 2),
			'hits' => array_map(
				fn (SearchHit $hit): array => $this->formatHit($hit, includeScores: $debug),
				$result->hits,
			),
		];

		if ($debug && $includeAllSites) {
			$payload['degradedReason'] = $result->degradedReason;
		}
		if ($debug && null !== $result->merchandisingDebug) {
			$payload['merchandising'] = $result->merchandisingDebug;
		}

		return new JsonResponse($payload, JsonResponse::HTTP_OK, [
			'Cache-Control' => 'private, no-store',
			'Vary' => 'Authorization, Cookie, X-AUTH-TOKEN',
		]);
	}

	private function requireQuery(Request $request, int $maxLength): string
	{
		$raw = $request->query->get('q');
		if (!is_string($raw)) {
			throw new \InvalidArgumentException('Query parameter "q" is required.');
		}

		$trimmed = trim($raw);
		if ('' === $trimmed) {
			throw new \InvalidArgumentException('Query parameter "q" must not be empty.');
		}
		if (mb_strlen($trimmed) > $maxLength) {
			throw new \InvalidArgumentException(sprintf('Query parameter "q" must not exceed %d characters.', $maxLength));
		}

		return $trimmed;
	}

	private function parseSlug(mixed $raw): string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return 'admin';
		}
		$slug = trim($raw);
		if (1 !== preg_match('/^[a-z0-9_-]{1,128}$/', $slug)) {
			throw new \InvalidArgumentException('Parameter "slug" must be a valid search index slug.');
		}

		return $slug;
	}

	private function parseMode(mixed $raw): string
	{
		if (!is_string($raw) || '' === trim($raw)) {
			return SearchParams::MODE_HYBRID;
		}
		$mode = strtolower(trim($raw));
		if (!in_array($mode, SearchParams::ALLOWED_MODES, true)) {
			throw new \InvalidArgumentException('Parameter "mode" must be one of hybrid, lexical, or semantic.');
		}

		return $mode;
	}

	private function parseBoundedInt(mixed $raw, int $default, int $min, int $max, string $name): int
	{
		if (null === $raw || '' === $raw) {
			return $default;
		}
		$filtered = filter_var($raw, FILTER_VALIDATE_INT);
		if (false === $filtered || $filtered < $min || $filtered > $max) {
			throw new \InvalidArgumentException(sprintf('Parameter "%s" must be an integer between %d and %d.', $name, $min, $max));
		}

		return $filtered;
	}

	private function parseBool(mixed $raw, bool $default): bool
	{
		if (null === $raw || '' === $raw) {
			return $default;
		}
		$parsed = filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Boolean query parameter is invalid.');
		}

		return $parsed;
	}

	/**
	 * @return array<string,string>
	 */
	private function parsePublicFilters(Request $request): array
	{
		$rawFilters = $request->query->all('filters');
		if ([] === $rawFilters) {
			return [];
		}

		$allowed = array_flip(array_map(
			static fn (array $item): string => $item['name'],
			$this->searchService->getPublicFilterNames('frontend'),
		));

		$sanitized = [];
		foreach ($rawFilters as $key => $value) {
			if (!is_string($key) || !isset($allowed[$key])) {
				continue;
			}
			if (!is_scalar($value)) {
				throw new \InvalidArgumentException(sprintf('Filter "%s" must be a scalar value.', $key));
			}
			$sanitized[$key] = (string) $value;
		}

		return $sanitized;
	}

	/**
	 * @return array<string,mixed>
	 */
	private function formatHit(SearchHit $hit, bool $includeScores): array
	{
		$data = $hit->data;
		$scores = $data['_scores'] ?? null;
		$merchandising = $data['_merchandising'] ?? null;
		unset($data['_scores'], $data['_merchandising']);

		$formatted = [
			'id' => $hit->id,
			'type' => $hit->type,
			'rank' => $hit->rank,
			'data' => $data,
			'highlights' => $hit->highlights,
		];

		if (is_array($merchandising) && true === ($merchandising['pinned'] ?? false)) {
			$formatted['pinned'] = true;
		}

		if ($includeScores && is_array($scores)) {
			$formatted['scores'] = $scores;
		}

		return $formatted;
	}
}
