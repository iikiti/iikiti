<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Content\Bulk\BulkContentAction;
use iikiti\CMS\Content\Bulk\BulkContentOperationService;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[Route('/api/admin/content/bulk')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class BulkContentController extends AppController
{
	#[Route('', name: 'api_admin_content_bulk', methods: ['POST'])]
	public function execute(Request $request, BulkContentOperationService $service): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		$payload = json_decode($request->getContent(), true);
		if (!is_array($payload)) {
			return $this->json(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$rawAction = is_string($payload['action'] ?? null) ? trim($payload['action']) : '';
		$action = BulkContentAction::tryFrom($rawAction);
		if (null === $action) {
			return $this->json(['error' => 'Unsupported bulk action.'], Response::HTTP_BAD_REQUEST);
		}

		$items = $payload['items'] ?? null;
		if (!is_array($items)) {
			return $this->json(['error' => 'items must be a list of {objectType, objectId}.'], Response::HTTP_BAD_REQUEST);
		}

		$params = is_array($payload['params'] ?? null) ? $payload['params'] : [];
		$atomic = !array_key_exists('atomic', $payload) || (bool) $payload['atomic'];
		$dryRun = (bool) ($payload['dryRun'] ?? false);

		try {
			$result = $service->execute($action, $items, $params, $user, $atomic, $dryRun);
			$status = is_int($result['httpStatus'] ?? null) ? $result['httpStatus'] : Response::HTTP_OK;
			unset($result['httpStatus']);

			return $this->json($result, $status);
		} catch (HttpExceptionInterface $e) {
			return $this->json(['error' => $e->getMessage()], $e->getStatusCode());
		}
	}
}
