<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Content;

use iikiti\CMS\Content\Preview\PreviewLinkManager;
use iikiti\CMS\Content\Publishing\ContentPublishingTypeRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Shareable HMAC-signed preview link management API.
 */
#[AsController]
#[Route('/api/content/previews')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
class ContentPreviewLinkController extends AppController
{
	#[Route('/{type}/{id}', name: 'api_content_previews_list', methods: ['GET'], requirements: ['id' => '\d+'])]
	public function list(
		Request $request,
		string $type,
		string $id,
		PreviewLinkManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Preview target not found'], Response::HTTP_NOT_FOUND);
		}

		$includeInactive = $request->query->getBoolean('includeInactive', false);

		return $this->runGuarded(fn (): JsonResponse => $this->json([
			'links' => $manager->listForTarget($type, $targetId, $user, $includeInactive),
		]));
	}

	#[Route('/{type}/{id}', name: 'api_content_previews_create', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function create(
		Request $request,
		string $type,
		string $id,
		PreviewLinkManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Preview target not found'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->payload($request);
		$mode = is_string($payload['mode'] ?? null) ? trim($payload['mode']) : 'draft';
		$revisionNumber = null;
		if (isset($payload['revisionNumber'])) {
			if (!is_scalar($payload['revisionNumber']) || !ctype_digit((string) $payload['revisionNumber'])) {
				return $this->json(['error' => 'revisionNumber must be a positive integer'], Response::HTTP_BAD_REQUEST);
			}
			$revisionNumber = (int) $payload['revisionNumber'];
		}
		$previewAt = isset($payload['previewAt']) && is_string($payload['previewAt']) && '' !== trim($payload['previewAt'])
			? trim($payload['previewAt'])
			: null;
		$ttlSeconds = null;
		if (isset($payload['ttlSeconds'])) {
			if (!is_scalar($payload['ttlSeconds']) || !ctype_digit((string) $payload['ttlSeconds'])) {
				return $this->json(['error' => 'ttlSeconds must be a positive integer'], Response::HTTP_BAD_REQUEST);
			}
			$ttlSeconds = (int) $payload['ttlSeconds'];
		}
		$label = is_string($payload['label'] ?? null) ? trim($payload['label']) : '';
		$maxViews = null;
		if (isset($payload['maxViews'])) {
			if (!is_scalar($payload['maxViews']) || !ctype_digit((string) $payload['maxViews'])) {
				return $this->json(['error' => 'maxViews must be a positive integer'], Response::HTTP_BAD_REQUEST);
			}
			$maxViews = (int) $payload['maxViews'];
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json(
			$manager->create($type, $targetId, $user, $mode, $revisionNumber, $previewAt, $ttlSeconds, $label, $maxViews),
			Response::HTTP_CREATED,
		));
	}

	#[Route('/token/{tokenId}', name: 'api_content_previews_revoke', methods: ['DELETE'])]
	public function revoke(string $tokenId, PreviewLinkManager $manager): JsonResponse
	{
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		return $this->runGuarded(function () use ($manager, $tokenId, $user): JsonResponse {
			$manager->revoke($tokenId, $user);

			return $this->json(['revoked' => true, 'tokenId' => $tokenId]);
		});
	}

	#[Route('/{type}/{id}', name: 'api_content_previews_revoke_all', methods: ['DELETE'], requirements: ['id' => '\d+'])]
	public function revokeAll(
		string $type,
		string $id,
		PreviewLinkManager $manager,
		ContentPublishingTypeRegistry $types,
	): JsonResponse {
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}
		if (null === ($targetId = $this->positiveInt($id)) || !$types->has($type)) {
			return $this->json(['error' => 'Preview target not found'], Response::HTTP_NOT_FOUND);
		}

		return $this->runGuarded(fn (): JsonResponse => $this->json([
			'revokedCount' => $manager->revokeAll($type, $targetId, $user),
		]));
	}

	/** @param callable(): JsonResponse $action */
	private function runGuarded(callable $action): JsonResponse
	{
		try {
			return $action();
		} catch (NotFoundHttpException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_NOT_FOUND);
		} catch (AccessDeniedHttpException $e) {
			$msg = $e->getMessage();

			return $this->json(['error' => '' !== $msg ? $msg : 'Forbidden'], Response::HTTP_FORBIDDEN);
		} catch (\InvalidArgumentException $e) {
			return $this->json(['error' => $e->getMessage()], Response::HTTP_BAD_REQUEST);
		}
	}

	private function positiveInt(string $raw): ?int
	{
		$validated = filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => PHP_INT_MAX]]);

		return false === $validated ? null : $validated;
	}

	/** @return array<string,mixed> */
	private function payload(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
