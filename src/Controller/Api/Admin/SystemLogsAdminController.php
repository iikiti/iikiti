<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Service\Log\SystemLogReader;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Global Admin API for inspecting Monolog application/system logs safely
 * (read-only, path-confined, tail-bounded, secret-redacted).
 */
#[Route('/api/admin/logs', name: 'api_admin_logs_')]
final class SystemLogsAdminController extends AbstractController
{
	public function __construct(
		private readonly SystemLogReader $logReader,
		private readonly SiteAccessPolicy $siteAccessPolicy,
	) {
	}

	#[Route('/channels', name: 'channels', methods: ['GET'])]
	public function channels(): JsonResponse
	{
		$this->requireGlobalAdmin();

		return $this->json([
			'channels' => $this->logReader->listChannels(),
			'domainLogEndpoints' => [
				'audit' => '/api/admin/audit-logs',
				'dlq' => '/api/admin/ops/dlq',
				'mailDeliveries' => '/api/admin/plugins/iikiti-communications/deliveries',
				'mailBacklog' => '/api/admin/plugins/iikiti-communications/backlog',
				'pipelines' => '/api/admin/pipelines',
			],
		]);
	}

	#[Route('/{channel}', name: 'read', methods: ['GET'])]
	public function read(string $channel, Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();

		$limit = $request->query->getInt('limit', 100);
		$level = $request->query->get('level');
		$correlationId = $request->query->get('correlationId');
		$search = $request->query->get('search');

		try {
			$entries = $this->logReader->readChannel(
				channel: $channel,
				limit: $limit,
				level: is_string($level) ? $level : null,
				correlationId: is_string($correlationId) ? $correlationId : null,
				search: is_string($search) ? $search : null,
			);

			return $this->json([
				'channel' => $channel,
				'items' => $entries,
				'total' => count($entries),
			]);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		} catch (\OutOfBoundsException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		}
	}

	private function requireGlobalAdmin(): void
	{
		$user = $this->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw $this->createAccessDeniedException('Global administrator access required.');
		}
	}
}
