<?php

declare(strict_types=1);

namespace iikiti\Extension\RelatedContent\Controller\Api;

use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\IntranetPrincipalResolver;
use iikiti\CMS\Value\IntranetSiteConfig;
use iikiti\Extension\RelatedContent\Contract\RelatedItemView;
use iikiti\Extension\RelatedContent\Contract\RelationKind;
use iikiti\Extension\RelatedContent\Service\RelatedContentService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public API for zero-query related and complementary ("goes with") content.
 * Returns only public-safe `RelatedItemView` DTOs — never attribution or scores.
 */
#[Route('/api/related-content/v1')]
final class PublicRelatedContentController extends AbstractController
{
	public function __construct(
		private readonly RelatedContentService $relatedContentService,
		private readonly IntranetPrincipalResolver $principalResolver,
		#[Autowire(service: 'limiter.related_content_public')]
		private readonly RateLimiterFactoryInterface $rateLimiter,
		#[Autowire('%related_content_api_rate_limit%')]
		private readonly int $configuredRateLimit = 60,
	) {
	}

	#[Route('/objects/{id}', name: 'api_related_content_public_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function list(int $id, Request $request): JsonResponse
	{
		$limiter = $this->rateLimiter->create($request->getClientIp() ?? 'unknown');
		$limitResult = $limiter->consume(1);
		if (!$limitResult->isAccepted()) {
			return new JsonResponse(
				['error' => 'rate_limited', 'limit' => $this->configuredRateLimit],
				Response::HTTP_TOO_MANY_REQUESTS,
				['Cache-Control' => 'private, no-store'],
			);
		}

		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		if (null === $site) {
			return new JsonResponse(['error' => 'site_not_found'], Response::HTTP_NOT_FOUND, ['Cache-Control' => 'private, no-store']);
		}

		$kindParam = $request->query->getString('kind', RelationKind::Related->value);
		$kind = RelationKind::tryFromInput($kindParam);
		if (null === $kind) {
			return new JsonResponse(['error' => 'invalid_kind'], Response::HTTP_BAD_REQUEST, ['Cache-Control' => 'private, no-store']);
		}

		$limit = max(1, min(RelatedContentService::MAX_LIMIT, $request->query->getInt('limit', 6)));
		$rawTypes = $request->query->all('types');
		$allowedTypes = [];
		foreach ($rawTypes as $type) {
			if (is_string($type) && '' !== trim($type)) {
				$allowedTypes[] = strtolower(trim($type));
			}
		}

		$viewer = $this->principalResolver->resolveAuthenticatedUser();
		$result = $this->relatedContentService->resolve(
			sourceObjectId: $id,
			kind: $kind,
			limit: $limit,
			allowedTypes: [] !== $allowedTypes ? $allowedTypes : null,
			viewer: $viewer,
			site: $site,
			includeAttribution: false,
		);

		$isPrivate = null !== $viewer || IntranetSiteConfig::fromSite($site)->isIntranetMode();
		$headers = $isPrivate ? ['Cache-Control' => 'private, no-store'] : [];

		if (!$result->sourceAccessible) {
			return new JsonResponse(['error' => 'not_found'], Response::HTTP_NOT_FOUND, $headers);
		}

		return new JsonResponse([
			'sourceObjectId' => $result->sourceObjectId,
			'kind' => $result->kind->value,
			'items' => array_map(
				static fn (RelatedItemView $v): array => $v->toPublicArray(),
				$result->items,
			),
		], Response::HTTP_OK, $headers);
	}
}
