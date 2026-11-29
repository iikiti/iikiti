<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Editor;

use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Response\Composition\JsonObjectComposer;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Psr\Container\ContainerInterface;

/**
 * Admits an editor into a collaboration room over the WebSocket relay.
 *
 * The realtime relay itself is a `y-websocket` Node sidecar (`collab:serve`);
 * this endpoint is the authoritative admission gate: it validates session or
 * `X-AUTH-TOKEN` credentials (never query parameters), MFA assurance, context
 * permission, target existence, and `content_epoch`, and returns a short-lived
 * single-use HKDF-signed ticket.
 */
#[AsController]
class EditorRoomController extends AppController
{
	private const ALLOWED_TYPES = ['template', 'object', 'reusable_block'];

	private const PRESENCE_COLORS = [
		'#2563eb',
		'#059669',
		'#d97706',
		'#dc2626',
		'#7c3aed',
		'#db2777',
		'#0891b2',
		'#4f46e5',
	];

	public function __construct(
		Security $security,
		ContainerInterface $container,
		#[Autowire('%env(default::string:COLLAB_WS_URL)%')]
		private readonly ?string $collabWsUrl = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/api/editor/room/{contextType}/{contextId}', name: 'api_editor_room', methods: ['POST'], requirements: ['contextId' => '\d+'])]
	public function enter(
		Request $request,
		string $contextType,
		int $contextId,
		ApiTokenRepository $tokenRepository,
		PresenceStore $presence,
		PermissionChecker $permissionChecker,
		RevisionTargetRegistry $targets,
		?CollabTicketSigner $ticketSigner = null,
		?MfaAuthenticationGate $mfaGate = null,
		?SiteAccessPolicy $siteAccessPolicy = null,
	): JsonResponse {
		$user = $this->authenticate($request, $tokenRepository, $mfaGate);
		if (!$user instanceof User) {
			return $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
		}

		if (!in_array($contextType, self::ALLOWED_TYPES, true) || $contextId <= 0) {
			return $this->json(['error' => 'Invalid editor context'], Response::HTTP_BAD_REQUEST);
		}

		$policy = new ContentAccessPolicy($permissionChecker, $siteAccessPolicy);
		if (!$policy->canAccessContext($user, $contextType, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$provider = $targets->get($contextType);
		$target = $provider?->load($contextId);
		if (null === $provider || null === $target) {
			return $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}

		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($targetSiteId > 0 && $currentSiteId > 0 && $targetSiteId !== $currentSiteId) {
			return $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND);
		}

		if (!$provider->authorize($user, $target, 'write')) {
			return $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$rawEpoch = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$currentEpoch = is_numeric($rawEpoch) ? (int) $rawEpoch : 0;
		$contentReplaced = $presence->getContentReplaced($contextType, $contextId);

		$payload = $this->decodePayload($request);
		$requestedEpoch = $payload['epoch'] ?? null;
		if (null !== $requestedEpoch && '' !== $requestedEpoch) {
			if (!is_numeric($requestedEpoch) || (int) $requestedEpoch !== $currentEpoch) {
				return $this->json([
					'error' => 'stale_epoch',
					'epoch' => $currentEpoch,
					'contentReplaced' => $contentReplaced,
				], Response::HTTP_CONFLICT);
			}
		}

		$siteId = $this->resolveSiteId($target->getSiteId());
		$locale = null;
		if (is_string($payload['locale'] ?? null) && '' !== trim($payload['locale'])) {
			try {
				$parsedLocale = LocaleTag::tryFromString(trim($payload['locale']));
			} catch (\InvalidArgumentException) {
				$parsedLocale = null;
			}
			if (null === $parsedLocale) {
				return $this->json(['error' => 'Invalid locale'], Response::HTTP_BAD_REQUEST);
			}
			$locale = $parsedLocale->getTag();
		}
		$room = RoomChannel::for($contextType, $contextId, $currentEpoch, $siteId, $locale);

		$displayName = $user->getUsername();
		$userId = (int) ($user->getId() ?? 0);
		$color = self::PRESENCE_COLORS[abs($userId) % count(self::PRESENCE_COLORS)];
		$blockId = is_string($payload['blockId'] ?? null) ? $payload['blockId'] : null;

		$presenceEntry = [
			'userId' => $userId,
			'displayName' => $displayName,
			'color' => $color,
			'blockId' => $blockId,
		];
		$presence->setPresence($room, $presenceEntry);
		$presence->setRoomIndex($room, $presenceEntry);

		$wsUrl = is_string($this->collabWsUrl) && '' !== trim($this->collabWsUrl) ? trim($this->collabWsUrl) : null;
		$ticketData = $ticketSigner?->issue($room, $siteId, $userId, $displayName, $color, $currentEpoch);

		$composer = new JsonObjectComposer();
		$composer->add([
			'room' => $room,
			'epoch' => $currentEpoch,
			'transport' => null !== $wsUrl ? 'websocket' : 'polling',
			'wsUrl' => $wsUrl,
			'ticket' => $ticketData['ticket'] ?? null,
			'expiresAt' => $ticketData['expiresAt'] ?? null,
			'contentReplaced' => $contentReplaced,
		], order: 10);
		$composer->add(['presence' => $presence->getPresence($room)], order: 20);

		return $this->json($composer->compose());
	}

	#[Route('/api/editor/room/{contextType}/{contextId}/heartbeat', name: 'api_editor_room_heartbeat', methods: ['POST'], requirements: ['contextId' => '\d+'])]
	public function heartbeat(
		Request $request,
		string $contextType,
		int $contextId,
		ApiTokenRepository $tokenRepository,
		PresenceStore $presence,
		PermissionChecker $permissionChecker,
		RevisionTargetRegistry $targets,
		?MfaAuthenticationGate $mfaGate = null,
		?SiteAccessPolicy $siteAccessPolicy = null,
	): JsonResponse {
		return $this->enter($request, $contextType, $contextId, $tokenRepository, $presence, $permissionChecker, $targets, null, $mfaGate, $siteAccessPolicy);
	}

	private function authenticate(Request $request, ApiTokenRepository $tokenRepository, ?MfaAuthenticationGate $mfaGate): ?User
	{
		$user = $this->container->has('security.token_storage') ? $this->getUser() : null;
		if ($user instanceof User && null !== $mfaGate && $mfaGate->allowsFullyAuthenticatedUser()) {
			return $user;
		}

		return null;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function decodePayload(Request $request): array
	{
		$raw = (string) $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}

	private function resolveSiteId(int|string|null $targetSiteId): int
	{
		$id = (int) ($targetSiteId ?? 0);
		if ($id > 0) {
			return $id;
		}
		try {
			return SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		} catch (\Throwable) {
			return 0;
		}
	}
}
