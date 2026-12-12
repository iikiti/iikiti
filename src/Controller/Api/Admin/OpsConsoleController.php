<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Maintenance\Diagnostics\OpsHealthAggregator;
use iikiti\CMS\Maintenance\Diagnostics\PartitionCoverageInspector;
use iikiti\CMS\Maintenance\Dlq\MessengerDlqService;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[IsGranted('ROLE_ADMIN')]
#[Route('/api/admin/ops')]
final readonly class OpsConsoleController
{
	public function __construct(
		private OpsHealthAggregator $healthAggregator,
		private MessengerDlqService $dlq,
		private PartitionCoverageInspector $partitions,
		private SudoModeGuard $sudoModeGuard,
		private SiteAccessPolicy $siteAccessPolicy,
		private Security $security,
	) {
	}

	#[Route('/health', name: 'api_admin_ops_health', methods: ['GET'])]
	public function health(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$windowDays = (int) $request->query->get('windowDays', 30);

		return new JsonResponse($this->healthAggregator->aggregate($windowDays));
	}

	#[Route('/dlq', name: 'api_admin_ops_dlq_list', methods: ['GET'])]
	public function listDlq(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$limit = (int) $request->query->get('limit', 50);
		$transport = $request->query->get('transport');
		$class = $request->query->get('class');

		return new JsonResponse($this->dlq->list(
			limit: $limit,
			transportFilter: \is_string($transport) ? $transport : null,
			classFilter: \is_string($class) ? $class : null,
		));
	}

	#[Route('/dlq/{id}', name: 'api_admin_ops_dlq_inspect', methods: ['GET'])]
	public function inspectDlq(string $id): JsonResponse
	{
		$this->requireGlobalAdmin();
		$detail = $this->dlq->inspect(ctype_digit($id) ? (int) $id : $id);
		if (null === $detail) {
			throw new NotFoundHttpException(sprintf('Failed message "%s" not found.', $id));
		}

		return new JsonResponse($detail);
	}

	#[Route('/dlq/{id}/retry', name: 'api_admin_ops_dlq_retry', methods: ['POST'])]
	public function retryDlq(string $id): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();

		return new JsonResponse($this->dlq->retry(ctype_digit($id) ? (int) $id : $id));
	}

	#[Route('/dlq/{id}', name: 'api_admin_ops_dlq_discard', methods: ['DELETE'])]
	public function discardDlq(string $id): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();
		$this->dlq->discard(ctype_digit($id) ? (int) $id : $id);

		return new JsonResponse(['id' => $id, 'discarded' => true]);
	}

	#[Route('/dlq/bulk-retry', name: 'api_admin_ops_dlq_bulk_retry', methods: ['POST'])]
	public function bulkRetryDlq(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();
		$ids = $this->extractIds($request);

		return new JsonResponse(['results' => $this->dlq->bulkRetry($ids)]);
	}

	#[Route('/dlq/bulk-discard', name: 'api_admin_ops_dlq_bulk_discard', methods: ['POST'])]
	public function bulkDiscardDlq(Request $request): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();
		$ids = $this->extractIds($request);

		return new JsonResponse(['results' => $this->dlq->bulkDiscard($ids)]);
	}

	#[Route('/partitions/ensure', name: 'api_admin_ops_partitions_ensure', methods: ['POST'])]
	public function ensurePartitions(): JsonResponse
	{
		$this->requireGlobalAdmin();
		$this->sudoModeGuard->requireRecentAuthentication();
		$ensured = $this->partitions->ensureUpcoming();

		return new JsonResponse([
			'ensured' => $ensured,
			'partitions' => $this->partitions->inspect(),
		]);
	}

	private function requireGlobalAdmin(): void
	{
		$user = $this->security->getUser();
		if (!$user instanceof User || !$this->siteAccessPolicy->isGlobalAdmin($user)) {
			throw new AccessDeniedHttpException('Only global administrators may access the Operations & Health Console.');
		}
	}

	/**
	 * @return list<int|string>
	 */
	private function extractIds(Request $request): array
	{
		try {
			$payload = json_decode($request->getContent(), true, 16, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new BadRequestHttpException('Invalid JSON payload.', $exception);
		}

		if (!\is_array($payload) || !isset($payload['ids']) || !\is_array($payload['ids'])) {
			throw new BadRequestHttpException('Expected JSON object with an "ids" array.');
		}

		$ids = [];
		foreach ($payload['ids'] as $rawId) {
			if (\is_int($rawId)) {
				$ids[] = $rawId;
			} elseif (\is_string($rawId) && '' !== trim($rawId)) {
				$trimmed = trim($rawId);
				$ids[] = ctype_digit($trimmed) ? (int) $trimmed : $trimmed;
			}
		}

		return $ids;
	}
}
