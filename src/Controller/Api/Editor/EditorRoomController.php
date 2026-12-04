<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Editor;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\Revision\BlockContentKeys;
use iikiti\CMS\Content\Revision\ContentAccessPolicy;
use iikiti\CMS\Content\Revision\Target\RevisionTargetRegistry;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Object\ApiTokenRepository;
use iikiti\CMS\Response\Composition\JsonObjectComposer;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Value\LocaleTag;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingModeResolver;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\ResolvedEditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Admits an editor into a collaboration room over the WebSocket relay, or
 * manages single-user exclusive locks when the target's effective editing mode
 * is `exclusive`.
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
		private readonly ?EditingModeResolver $editingModeResolver = null,
		private readonly ?EditorLockManager $lockManager = null,
		private readonly ?AuditRecorder $auditRecorder = null,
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
		[$user, $target, $errorResponse] = $this->authorizeTarget($request, $contextType, $contextId, $tokenRepository, $permissionChecker, $targets, $mfaGate, $siteAccessPolicy);
		if (null !== $errorResponse || !$user instanceof User || !$target instanceof DbObject) {
			return $errorResponse ?? $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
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
		[$locale, $localeError] = $this->parseLocale($payload);
		if (null !== $localeError) {
			return $localeError;
		}
		$room = RoomChannel::for($contextType, $contextId, $currentEpoch, $siteId, $locale);

		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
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

		$resolvedMode = $this->resolveMode($target);
		$composer = new JsonObjectComposer();

		if (EditingMode::Exclusive === $resolvedMode->effectiveMode && null !== $this->lockManager) {
			$tabId = $this->parseTabId($payload);
			if (null === $tabId) {
				return $this->json(['error' => 'Missing or invalid tabId for exclusive lock mode'], Response::HTTP_BAD_REQUEST);
			}

			$lockKey = EditorLockKey::for($siteId, $contextType, $contextId, $locale);
			$lockResult = $this->lockManager->acquireOrRenew(
				$lockKey,
				[
					'contextType' => $contextType,
					'contextId' => $contextId,
					'siteId' => $siteId,
					'contentLocale' => $locale,
				],
				$user,
				$displayName,
				$tabId,
			);

			$lockPolicy = new EditorLockAccessPolicy($permissionChecker, $siteAccessPolicy);
			$holderUserId = $lockResult->holder['userId'] ?? null;
			$canTakeover = !$lockResult->isAcquired() && $lockPolicy->canTakeover($user, $contextType, $target, $holderUserId);

			$composer->add([
				'room' => $room,
				'epoch' => $currentEpoch,
				'transport' => 'polling',
				'wsUrl' => null,
				'ticket' => null,
				'expiresAt' => null,
				'contentReplaced' => $contentReplaced,
				'editingMode' => $resolvedMode->toArray(),
				'lockStatus' => $lockResult->status,
				'lockToken' => $lockResult->lockToken,
				'lockHolder' => $lockResult->holder,
				'canTakeover' => $canTakeover,
			], order: 10);
			$composer->add(['presence' => $presence->getPresence($room)], order: 20);

			return $this->json($composer->compose());
		}

		$wsUrl = is_string($this->collabWsUrl) && '' !== trim($this->collabWsUrl) ? trim($this->collabWsUrl) : null;
		$ticketData = $ticketSigner?->issue($room, $siteId, $userId, $displayName, $color, $currentEpoch, null, EditingMode::Collaborative->value);

		$composer->add([
			'room' => $room,
			'epoch' => $currentEpoch,
			'transport' => null !== $wsUrl ? 'websocket' : 'polling',
			'wsUrl' => $wsUrl,
			'ticket' => $ticketData['ticket'] ?? null,
			'expiresAt' => $ticketData['expiresAt'] ?? null,
			'contentReplaced' => $contentReplaced,
			'editingMode' => $resolvedMode->toArray(),
			'lockStatus' => 'none',
			'lockToken' => null,
			'lockHolder' => null,
			'canTakeover' => false,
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

	#[Route('/api/editor/room/{contextType}/{contextId}/takeover', name: 'api_editor_room_takeover', methods: ['POST'], requirements: ['contextId' => '\d+'])]
	public function takeover(
		Request $request,
		string $contextType,
		int $contextId,
		ApiTokenRepository $tokenRepository,
		PermissionChecker $permissionChecker,
		RevisionTargetRegistry $targets,
		?MfaAuthenticationGate $mfaGate = null,
		?SiteAccessPolicy $siteAccessPolicy = null,
	): JsonResponse {
		[$user, $target, $errorResponse] = $this->authorizeTarget($request, $contextType, $contextId, $tokenRepository, $permissionChecker, $targets, $mfaGate, $siteAccessPolicy);
		if (null !== $errorResponse || !$user instanceof User || !$target instanceof DbObject) {
			return $errorResponse ?? $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		if (null === $this->lockManager) {
			return $this->json(['error' => 'Lock manager unavailable'], Response::HTTP_SERVICE_UNAVAILABLE);
		}

		$payload = $this->decodePayload($request);
		$tabId = $this->parseTabId($payload);
		if (null === $tabId) {
			return $this->json(['error' => 'Missing or invalid tabId'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = $this->resolveSiteId($target->getSiteId());
		[$locale, $localeError] = $this->parseLocale($payload);
		if (null !== $localeError) {
			return $localeError;
		}

		$lockKey = EditorLockKey::for($siteId, $contextType, $contextId, $locale);
		$currentHolder = $this->lockManager->currentHolder($lockKey);
		$lockPolicy = new EditorLockAccessPolicy($permissionChecker, $siteAccessPolicy);
		$canForce = $lockPolicy->canForceTakeover($user, $contextType, $target);
		if (!$canForce && !$lockPolicy->canTakeover($user, $contextType, $target, $currentHolder['userId'] ?? null)) {
			return $this->json(['error' => 'You are not authorized to take over this editing lock.'], Response::HTTP_FORBIDDEN);
		}

		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
		$result = $this->lockManager->takeover(
			$lockKey,
			[
				'contextType' => $contextType,
				'contextId' => $contextId,
				'siteId' => $siteId,
				'contentLocale' => $locale,
			],
			$user,
			$displayName,
			$tabId,
			expectedHolderUserId: $canForce ? null : (int) ($user->getId() ?? 0),
		);
		if (!$result->isAcquired()) {
			return $this->json([
				'ok' => false,
				'error' => 'Lock is now held by another user.',
				'lockHolder' => $result->holder,
			], Response::HTTP_FORBIDDEN);
		}

		$this->auditRecorder?->record(
			summary: sprintf('Took over exclusive editor lock on %s #%d', $contextType, $contextId),
			action: 'lock_takeover',
			objectType: ucfirst($contextType),
			objectId: $contextId,
			details: [
				'previousHolder' => $result->previousHolder,
				'newHolder' => $result->holder,
				'lockKey' => $lockKey,
			],
		);

		$rawEpoch = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$currentEpoch = is_numeric($rawEpoch) ? (int) $rawEpoch : 0;
		$versionKey = BlockContentKeys::forContext($contextType)->versionKey;
		$rawVersion = $target->getProperties()->get($versionKey)?->getValue();
		$currentVersion = is_numeric($rawVersion) ? (int) $rawVersion : 0;

		return $this->json([
			'ok' => true,
			'lockStatus' => $result->status,
			'lockToken' => $result->lockToken,
			'lockHolder' => $result->holder,
			'version' => $currentVersion,
			'epoch' => $currentEpoch,
		]);
	}

	#[Route('/api/editor/room/{contextType}/{contextId}/leave', name: 'api_editor_room_leave', methods: ['POST'], requirements: ['contextId' => '\d+'])]
	public function leave(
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
		[$user, $target, $errorResponse] = $this->authorizeTarget($request, $contextType, $contextId, $tokenRepository, $permissionChecker, $targets, $mfaGate, $siteAccessPolicy);
		if (null !== $errorResponse || !$user instanceof User || !$target instanceof DbObject) {
			return $errorResponse ?? $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodePayload($request);
		$siteId = $this->resolveSiteId($target->getSiteId());
		[$locale, $localeError] = $this->parseLocale($payload);
		if (null !== $localeError) {
			return $localeError;
		}

		$rawEpoch = $target->getProperties()->get(RoomChannel::EPOCH_PROPERTY)?->getValue();
		$currentEpoch = is_numeric($rawEpoch) ? (int) $rawEpoch : 0;
		$room = RoomChannel::for($contextType, $contextId, $currentEpoch, $siteId, $locale);
		$userId = (int) ($user->getId() ?? 0);
		$presence->leave($room, $userId);

		$released = false;
		$tabId = $this->parseTabId($payload);
		if (null !== $this->lockManager && null !== $tabId) {
			$lockKey = EditorLockKey::for($siteId, $contextType, $contextId, $locale);
			$released = $this->lockManager->release($lockKey, $userId, $tabId);
		}

		return $this->json(['ok' => true, 'released' => $released]);
	}

	/**
	 * @return array{0:User|null, 1:DbObject|null, 2:JsonResponse|null}
	 */
	private function authorizeTarget(
		Request $request,
		string $contextType,
		int $contextId,
		ApiTokenRepository $tokenRepository,
		PermissionChecker $permissionChecker,
		RevisionTargetRegistry $targets,
		?MfaAuthenticationGate $mfaGate,
		?SiteAccessPolicy $siteAccessPolicy,
	): array {
		$user = $this->authenticate($request, $tokenRepository, $mfaGate);
		if (!$user instanceof User) {
			return [null, null, $this->json(['error' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED)];
		}

		if (!in_array($contextType, self::ALLOWED_TYPES, true) || $contextId <= 0) {
			return [null, null, $this->json(['error' => 'Invalid editor context'], Response::HTTP_BAD_REQUEST)];
		}

		$policy = new ContentAccessPolicy($permissionChecker, $siteAccessPolicy);
		if (!$policy->canAccessContext($user, $contextType, 'write')) {
			return [null, null, $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}

		$provider = $targets->get($contextType);
		$target = $provider?->load($contextId);
		if (null === $provider || null === $target) {
			return [null, null, $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND)];
		}

		$targetSiteId = (int) $target->getSiteId();
		$currentSiteId = SiteRegistry::hasCurrent() ? (int) (SiteRegistry::getCurrent()->getId() ?? 0) : 0;
		if ($targetSiteId > 0 && $currentSiteId > 0 && $targetSiteId !== $currentSiteId) {
			return [null, null, $this->json(['error' => 'Target not found'], Response::HTTP_NOT_FOUND)];
		}

		if (!$provider->authorize($user, $target, 'write')) {
			return [null, null, $this->json(['error' => 'Forbidden'], Response::HTTP_FORBIDDEN)];
		}

		return [$user, $target, null];
	}

	private function resolveMode(DbObject $target): ResolvedEditingMode
	{
		if (null === $this->editingModeResolver) {
			return new ResolvedEditingMode(EditingMode::Collaborative, 'default');
		}

		return $this->editingModeResolver->resolveForTarget($target);
	}

	/**
	 * @param array<string, mixed> $payload
	 *
	 * @return array{0:string|null, 1:JsonResponse|null}
	 */
	private function parseLocale(array $payload): array
	{
		if (!is_string($payload['locale'] ?? null) || '' === trim($payload['locale'])) {
			return [null, null];
		}

		try {
			$parsedLocale = LocaleTag::tryFromString(trim($payload['locale']));
		} catch (\InvalidArgumentException) {
			$parsedLocale = null;
		}
		if (null === $parsedLocale) {
			return [null, $this->json(['error' => 'Invalid locale'], Response::HTTP_BAD_REQUEST)];
		}

		$tag = $parsedLocale->getTag();
		if (SiteRegistry::hasCurrent()) {
			$site = SiteRegistry::getCurrent();
			$supported = $site->getSupportedContentLocales() ?? [];
			if ([] !== $supported) {
				$defaultTag = $site->getDefaultLocale()?->getTag();
				if (null !== $defaultTag && 0 === strcasecmp($tag, $defaultTag)) {
					return [null, null];
				}
				$allowed = false;
				foreach ($supported as $supportedLocale) {
					if (0 === strcasecmp($tag, $supportedLocale->getTag())) {
						$tag = $supportedLocale->getTag();
						$allowed = true;
						break;
					}
				}
				if (!$allowed) {
					return [null, $this->json(['error' => 'Unsupported locale for this site'], Response::HTTP_BAD_REQUEST)];
				}
			}
		}

		return [$tag, null];
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function parseTabId(array $payload): ?string
	{
		$raw = $payload['tabId'] ?? null;
		if (!is_string($raw)) {
			return null;
		}
		$trimmed = trim($raw);
		if ('' === $trimmed || strlen($trimmed) > 64) {
			return null;
		}

		return $trimmed;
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
		$raw = $request->getContent();
		if ('' === trim($raw)) {
			return [];
		}
		$decoded = json_decode($raw, true);

		return is_array($decoded) ? $decoded : [];
	}

	private function resolveSiteId(int|string|null $targetSiteId): int
	{
		return max(0, (int) ($targetSiteId ?? 0));
	}
}
