<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Editor;

use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Response\Composition\JsonObjectComposer;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admits an editor into a collaboration room over the WebSocket relay.
 *
 * The realtime relay itself is a `y-websocket` Node sidecar (not PHP); this
 * endpoint is the authoritative admission gate: it validates the editor's
 * ephemeral API token, context permission, target existence, and `content_epoch`
 * so stale clients cannot rejoin an obsolete Yjs room after restore/replace.
 */
#[AsController]
class EditorRoomController extends AppController
{
	private const ALLOWED_TYPES = ['template', 'object'];

	#[Route('/api/editor/room/{contextType}/{contextId}', name: 'api_editor_room', methods: ['GET'], requirements: ['contextId' => '\d+'])]
	public function enter(
		Request $request,
		string $contextType,
		int $contextId,
		ApiTokenRepository $tokenRepository,
		PresenceStore $presence,
		PermissionChecker $permissionChecker,
		RevisionTargetRegistry $targets,
	): JsonResponse {
		$token = $request->query->get('token');
		$apiToken = is_string($token) ? $tokenRepository->findOneBy(['token' => $token]) : null;
		$user = $apiToken?->getUser();

		if (null === $apiToken || $apiToken->isExpired() || !$user instanceof User) {
			return $this->json(['error' => 'Invalid token'], Response::HTTP_UNAUTHORIZED);
		}

		if (!in_array($contextType, self::ALLOWED_TYPES, true) || $contextId <= 0) {
			return $this->json(['error' => 'Invalid editor context'], Response::HTTP_BAD_REQUEST);
		}

		if (!(new ContentAccessPolicy($permissionChecker))->canAccessContext($user, $contextType, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$provider = $targets->get($contextType);
		$target = $provider?->load($contextId);
		if (null === $provider || null === $target) {
			return $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}

		if (!$provider->authorize($user, $target, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$rawEpoch = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$currentEpoch = is_numeric($rawEpoch) ? (int) $rawEpoch : 0;
		$contentReplaced = $presence->getContentReplaced($contextType, $contextId);

		$requestedEpoch = $request->query->get('epoch');
		if (null !== $requestedEpoch && '' !== $requestedEpoch) {
			if (!ctype_digit((string) $requestedEpoch) || (int) $requestedEpoch !== $currentEpoch) {
				return $this->json([
					'error' => 'stale_epoch',
					'epoch' => $currentEpoch,
					'contentReplaced' => $contentReplaced,
				], Response::HTTP_CONFLICT);
			}
		}

		$room = RoomChannel::for($contextType, $contextId, $currentEpoch);
		$composer = new JsonObjectComposer();
		$composer->add([
			'room' => $room,
			'epoch' => $currentEpoch,
			'transport' => 'websocket',
			'contentReplaced' => $contentReplaced,
		], order: 10);
		$composer->add(['presence' => $presence->getPresence($room)], order: 20);

		return $this->json($composer->compose());
	}
}
