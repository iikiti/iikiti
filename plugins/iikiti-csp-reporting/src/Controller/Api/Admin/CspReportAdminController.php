<?php

declare(strict_types=1);

namespace iikiti\Extension\CspReporting\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\CspReporting\Service\CspViolationAggregator;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin('iikiti-csp-reporting')]
#[Route('/api/admin/csp-reports')]
#[IsGranted('ROLE_ADMIN')]
final class CspReportAdminController extends AbstractController
{
	public function __construct(
		private readonly CspViolationAggregator $aggregator,
		private readonly SiteRepository $sites,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/summary', name: 'api_admin_csp_reports_summary', methods: ['GET'])]
	public function summary(Request $request): JsonResponse
	{
		[$siteId, $error] = $this->resolveAuthorizedSiteId($request);
		if (null !== $error || null === $siteId) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$windowDays = max(1, min(365, $request->query->getInt('days', 7)));

		return $this->privateJson($this->aggregator->getSummaryForSite($siteId, $windowDays));
	}

	#[Route('/origins', name: 'api_admin_csp_reports_origins', methods: ['GET'])]
	public function origins(Request $request): JsonResponse
	{
		[$siteId, $error] = $this->resolveAuthorizedSiteId($request);
		if (null !== $error || null === $siteId) {
			return $error ?? $this->privateJson(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST);
		}

		$windowDays = max(1, min(365, $request->query->getInt('days', 7)));
		$minHits = max(1, $request->query->getInt('minHits', 1));
		$limit = max(1, min(500, $request->query->getInt('limit', 100)));

		return $this->privateJson([
			'siteId' => $siteId,
			'windowDays' => $windowDays,
			'items' => $this->aggregator->aggregateOriginsForSite($siteId, $windowDays, $minHits, $limit),
		]);
	}

	/**
	 * @return array{0: ?int, 1: ?JsonResponse}
	 */
	private function resolveAuthorizedSiteId(Request $request): array
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, $this->privateJson(['error' => 'Unauthorized.'], Response::HTTP_UNAUTHORIZED)];
		}

		$requestedSiteId = $request->query->getInt('siteId', 0);
		$site = null;
		if ($requestedSiteId > 0) {
			$site = $this->sites->find($requestedSiteId, null, null, ['filterBySite' => false, 'filterByPublished' => false]);
		} elseif (SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
		}

		if (null === $site || null === $site->getId()) {
			return [null, $this->privateJson(['error' => 'Site not found.'], Response::HTTP_NOT_FOUND)];
		}

		if (!$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return [null, $this->privateJson(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN)];
		}

		return [(int) $site->getId(), null];
	}

	private function privateJson(mixed $data, int $status = Response::HTTP_OK): JsonResponse
	{
		return new JsonResponse($data, $status, [
			'Cache-Control' => 'private, no-store, max-age=0',
			'CDN-Cache-Control' => 'no-store',
		]);
	}
}
