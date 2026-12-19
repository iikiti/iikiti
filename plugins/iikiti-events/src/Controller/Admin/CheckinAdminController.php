<?php

declare(strict_types=1);

namespace iikiti\Extension\Events\Controller\Admin;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\Extension\Events\EventsBundle;
use iikiti\Extension\Events\Service\TicketCheckinService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[RequiresPlugin(EventsBundle::PLUGIN_SLUG)]
#[IsGranted('ROLE_EDITOR')]
#[Route('/api/admin/events')]
final class CheckinAdminController extends AbstractController
{
	public function __construct(
		private readonly TicketCheckinService $checkinService,
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableNames,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		#[Autowire(service: 'limiter.events_checkin_scan')]
		private readonly RateLimiterFactory $checkinScanLimiter,
	) {
	}

	#[Route('/checkin/scan', name: 'api_admin_events_checkin_scan', methods: ['POST'])]
	public function scan(Request $request): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		if (!$this->checkinScanLimiter->create($siteId.':'.($request->getClientIp() ?? 'unknown'))->consume(1)->isAccepted()) {
			return $this->json(['error' => 'Rate limit exceeded.'], 429);
		}

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->json(['error' => 'Invalid JSON body.'], 400);
		}

		$tokenOrCode = is_string($data['token'] ?? null) ? $data['token'] : (is_string($data['code'] ?? null) ? $data['code'] : '');
		$expectedOccId = isset($data['occurrenceId']) ? (int) $data['occurrenceId'] : null;
		$deviceLabel = is_string($data['deviceLabel'] ?? null) ? $data['deviceLabel'] : null;

		$user = $this->getUser();
		$scannerUserId = $user instanceof User && null !== $user->getId() ? (int) $user->getId() : null;

		$result = $this->checkinService->scanAndCheckIn($siteId, $tokenOrCode, $expectedOccId, $scannerUserId, $deviceLabel);
		$status = 'success' === $result['outcome'] ? 200 : 409;

		return $this->json($result, $status);
	}

	#[Route('/occurrences/{occurrenceId}/checkin-stats', name: 'api_admin_events_checkin_stats', requirements: ['occurrenceId' => '\d+'], methods: ['GET'])]
	public function stats(int $occurrenceId): JsonResponse
	{
		$siteId = $this->requireAuthorizedSiteId();
		$ticketsTable = $this->tableNames->resolve('events_tickets');
		$row = $this->entityManager->getConnection()->fetchAssociative(
			sprintf(
				"SELECT
					COUNT(*) FILTER (WHERE status IN ('issued', 'checked_in')) AS total_valid,
					COUNT(*) FILTER (WHERE status = 'checked_in') AS checked_in,
					COUNT(*) FILTER (WHERE status IN ('cancelled', 'refunded')) AS cancelled
				 FROM %s
				 WHERE site_id = :siteId AND occurrence_id = :occId",
				$ticketsTable,
			),
			['siteId' => $siteId, 'occId' => $occurrenceId],
		);
		$row = false !== $row ? $row : [];

		$total = (int) ($row['total_valid'] ?? 0);
		$checkedIn = (int) ($row['checked_in'] ?? 0);

		return $this->json([
			'occurrenceId' => $occurrenceId,
			'totalValid' => $total,
			'checkedIn' => $checkedIn,
			'remaining' => max(0, $total - $checkedIn),
			'cancelled' => (int) ($row['cancelled'] ?? 0),
		]);
	}

	private function requireAuthorizedSiteId(): int
	{
		if (!SiteRegistry::isInitialized() || !SiteRegistry::hasCurrent()) {
			throw $this->createNotFoundException('Site context is required.');
		}
		$site = SiteRegistry::getCurrent();
		$siteId = (int) $site->getId();
		if ($siteId <= 0) {
			throw $this->createNotFoundException('Valid site context is required.');
		}
		$user = $this->getUser();
		if (!$user instanceof User || (!$this->siteAccessPolicy->canManageSite($user, $site) && !$this->siteAccessPolicy->hasSiteRole($user, $site, 'ROLE_EDITOR'))) {
			throw $this->createAccessDeniedException('Check-in access required for this site.');
		}

		return $siteId;
	}
}
