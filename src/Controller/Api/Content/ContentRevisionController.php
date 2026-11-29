<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Content;

use iikiti\CMS\Content\Revision\RestoreScope;
use iikiti\CMS\Content\Revision\RevisionKind;
use iikiti\CMS\Content\Revision\RevisionManager;
use iikiti\CMS\Content\Revision\RevisionState;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Immutable content revision history, diff, preview, checkpoint and restore API.
 * Authenticated via X-AUTH-TOKEN and automatically cataloged for MCP.
 */
#[AsController]
#[Route('/api/content/revisions')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ContentRevisionController extends AppController
{
	#[Route('/{type}/{id}', name: 'api_content_revisions_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function list(
		Request $request,
		string $type,
		string $id,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision target not found'], Response::HTTP_NOT_FOUND);
		}

		$kindParam = $request->query->get('kind');
		$kind = is_string($kindParam) && '' !== $kindParam ? RevisionKind::tryFrom($kindParam) : null;
		if (is_string($kindParam) && '' !== $kindParam && null === $kind) {
			return $this->json(['error' => 'Invalid kind filter'], Response::HTTP_BAD_REQUEST);
		}

		$stateParam = $request->query->get('state');
		$state = is_string($stateParam) && '' !== $stateParam ? RevisionState::tryFrom($stateParam) : null;
		if (is_string($stateParam) && '' !== $stateParam && null === $state) {
			return $this->json(['error' => 'Invalid state filter'], Response::HTTP_BAD_REQUEST);
		}

		$beforeParam = $request->query->get('before');
		$before = null;
		if (null !== $beforeParam && '' !== $beforeParam) {
			$before = $this->positiveInt((string) $beforeParam);
			if (null === $before) {
				return $this->json(['error' => 'Invalid before cursor'], Response::HTTP_BAD_REQUEST);
			}
		}

		$limitParam = $request->query->get('limit', '50');
		$limit = ctype_digit((string) $limitParam) ? max(1, min(100, (int) $limitParam)) : 50;

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->list($type, $targetId, $user, $kind, $state, $before, $limit, $this->currentSiteId()),
		));
	}

	#[Route('/{type}/{id}/diff', name: 'api_content_revisions_diff', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function diff(
		Request $request,
		string $type,
		string $id,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision target not found'], Response::HTTP_NOT_FOUND);
		}

		$from = (string) $request->query->get('from', '');
		$to = (string) $request->query->get('to', 'draft');
		if ('' === $from || '' === $to) {
			return $this->json(['error' => 'Both "from" and "to" query parameters are required'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->diff($type, $targetId, $from, $to, $user, $this->currentSiteId()),
		));
	}

	#[Route('/{type}/{id}/{number}', name: 'api_content_revisions_get', methods: ['GET'], requirements: ['id' => '\d+', 'number' => '\d+'])]
	public function getOne(
		string $type,
		string $id,
		string $number,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === ($revNumber = $this->positiveInt($number)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->get($type, $targetId, $revNumber, $user, $this->currentSiteId()),
		));
	}

	#[Route('/{type}/{id}/{number}/preview', name: 'api_content_revisions_preview', methods: ['GET'], requirements: ['id' => '\d+', 'number' => '\d+'])]
	public function preview(
		string $type,
		string $id,
		string $number,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === ($revNumber = $this->positiveInt($number)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json([
			'html' => $manager->previewHtml($type, $targetId, $revNumber, $user, $this->currentSiteId()),
		]));
	}

	#[Route('/{type}/{id}/checkpoints', name: 'api_content_revisions_checkpoint', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function checkpoint(
		Request $request,
		string $type,
		string $id,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$note = $payload['note'] ?? null;
		if (null !== $note && !is_string($note)) {
			return $this->json(['error' => 'Change note must be a string'], Response::HTTP_BAD_REQUEST);
		}

		return $this->runGuarded(function () use ($manager, $type, $targetId, $user, $note): JsonResponse {
			$result = $manager->createCheckpoint($type, $targetId, $user, $note, $this->currentSiteId());

			return $this->json($result, $result['created'] ? Response::HTTP_CREATED : Response::HTTP_OK);
		});
	}

	#[Route('/{type}/{id}/{number}/restore', name: 'api_content_revisions_restore', methods: ['POST'], requirements: ['id' => '\d+', 'number' => '\d+'])]
	public function restore(
		Request $request,
		string $type,
		string $id,
		string $number,
		RevisionManager $manager,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || null === ($revNumber = $this->positiveInt($number)) || null === $targets->get($type)) {
			return $this->json(['error' => 'Revision not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$scopeRaw = $payload['scope'] ?? 'both';
		$scope = is_string($scopeRaw) ? RestoreScope::tryFrom($scopeRaw) : null;
		if (null === $scope) {
			return $this->json(['error' => 'Scope must be "both", "blocks", or "settings"'], Response::HTTP_BAD_REQUEST);
		}

		$note = $payload['note'] ?? null;
		if (null !== $note && !is_string($note)) {
			return $this->json(['error' => 'Change note must be a string'], Response::HTTP_BAD_REQUEST);
		}

		$publish = (bool) ($payload['publish'] ?? false);
		$rawIfMatch = is_array($payload['ifMatch'] ?? null) ? $payload['ifMatch'] : [];
		$ifMatch = [];
		foreach (['blocks', 'settings'] as $channel) {
			if (isset($rawIfMatch[$channel]) && is_scalar($rawIfMatch[$channel]) && ctype_digit((string) $rawIfMatch[$channel])) {
				$ifMatch[$channel] = (int) $rawIfMatch[$channel];
			}
		}

		return $this->runGuarded(function () use ($manager, $type, $targetId, $revNumber, $user, $scope, $note, $publish, $ifMatch): JsonResponse {
			$result = $manager->restore($type, $targetId, $revNumber, $user, $scope, $note, $publish, $ifMatch, $this->currentSiteId());

			return $this->json($result, ($result['conflict'] ?? false) ? Response::HTTP_CONFLICT : Response::HTTP_OK);
		});
	}

	/** @param callable(): JsonResponse $action */
	private function runGuarded(callable $action): JsonResponse
	{
		try {
			return $action();
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	private function positiveInt(string $raw): ?int
	{
		$validated = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]);

		return false === $validated ? null : (int) $validated;
	}

	private function currentSiteId(): ?int
	{
		return SiteRegistry::isInitialized() && SiteRegistry::hasCurrent()
			? (int) SiteRegistry::getCurrent()->getId()
			: null;
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode((string) $request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
