<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\Application;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Object\ApplicationRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Security\SudoModeGuard;
use iikiti\CMS\Settings\Schema\SettingsSchema;
use iikiti\CMS\Settings\Schema\SettingsScope;
use iikiti\CMS\Settings\SettingsManager;
use iikiti\CMS\Settings\SettingsSchemaRegistry;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Unified Admin API for all Application, Site, User, and Plugin settings:
 * schema discovery, concurrent read/write, real-time collaboration rooms,
 * exclusive locks + takeover, and append-only revision history / diff / rollback.
 */
#[AsController]
#[Route('/api/admin/settings')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class SettingsAdminController extends AppController
{
	private const PRESENCE_COLORS = ['#2563eb', '#059669', '#d97706', '#dc2626', '#7c3aed', '#db2777', '#0891b2', '#4f46e5'];

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly SettingsSchemaRegistry $registry,
		private readonly SettingsManager $manager,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly SiteRepository $sites,
		private readonly ApplicationRepository $applications,
		private readonly UserRepository $users,
		private readonly EditorLockManager $lockManager,
		private readonly PresenceStore $presenceStore,
		private readonly AuditRecorder $auditRecorder,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?SudoModeGuard $sudoModeGuard = null,
		private readonly ?CollabTicketSigner $ticketSigner = null,
		#[Autowire('%env(default::string:COLLAB_WS_URL)%')]
		private readonly ?string $collabWsUrl = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('/schemas', name: 'api_admin_settings_schemas', methods: ['GET'])]
	public function schemas(Request $request): JsonResponse
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED);
		}
		$scopeParam = $request->query->getString('scope');
		$scope = '' !== $scopeParam ? SettingsScope::tryFromString($scopeParam) : null;
		if ('' !== $scopeParam && null === $scope) {
			return $this->json(['error' => 'Invalid scope.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = $request->query->getInt('siteId');
		$site = $siteId > 0 ? $this->sites->find($siteId, null, null, ['filterBySite' => false]) : null;
		$siteObj = $site instanceof Site ? $site : null;

		$visible = [];
		foreach ($this->registry->all($scope, true, $siteObj) as $schema) {
			if ($this->canViewSchema($user, $schema, $scope, $siteObj)) {
				$visible[] = $schema->toArray();
			}
		}

		return $this->json(['schemas' => $visible]);
	}

	#[Route('/{scope}/{targetId}/{namespace}', name: 'api_admin_settings_get', methods: ['GET'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function get(string $scope, int $targetId, string $namespace): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$data = $this->manager->read($parsedScope, $targetId, $namespace);
		if (null === $data) {
			return $this->json(['error' => 'Settings namespace not found.'], Response::HTTP_NOT_FOUND);
		}

		$response = $this->json($data);
		if (is_string($data['etag'] ?? null)) {
			$response->headers->set('ETag', $data['etag']);
		}

		return $response;
	}

	#[Route('/{scope}/{targetId}/{namespace}', name: 'api_admin_settings_put', methods: ['PUT'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function put(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		$values = is_array($payload['values'] ?? null) ? $payload['values'] : $payload;
		$saveMode = 'autosave' === ($payload['saveMode'] ?? null) ? 'autosave' : 'manual';
		$note = is_string($payload['note'] ?? null) ? $payload['note'] : null;
		$clearSecrets = is_array($payload['clearSecrets'] ?? null) ? array_values(array_filter($payload['clearSecrets'], 'is_string')) : [];
		$ifMatch = $request->headers->get('If-Match') ?? (isset($payload['version']) && is_numeric($payload['version']) ? (string) $payload['version'] : null);
		$expectedEpoch = isset($payload['epoch']) && is_numeric($payload['epoch']) ? (int) $payload['epoch'] : null;

		$user = $this->getUser();
		$hasSecretChange = [] !== $clearSecrets || $this->hasIncomingSecretRotation($schema, $values);
		if (SettingsScope::Application === $parsedScope || in_array($namespace, ['core.site.intranet', 'core.site.delivery'], true) || $hasSecretChange) {
			$this->sudoModeGuard?->requireRecentAuthentication();
		}
		$result = $this->manager->save(
			scope: $parsedScope,
			targetId: $targetId,
			namespace: $namespace,
			incoming: $values,
			actor: $user instanceof User ? $user : null,
			ifMatch: $ifMatch,
			lockToken: $request->headers->get('X-Editor-Lock-Token'),
			tabId: $request->headers->get('X-Editor-Tab-Id'),
			expectedEpoch: $expectedEpoch,
			saveMode: $saveMode,
			note: $note,
			clearSecrets: $clearSecrets,
			requirePrecondition: true,
		);

		$response = $this->json($result['body'], $result['status']);
		if (isset($result['etag'])) {
			$response->headers->set('ETag', $result['etag']);
		}

		return $response;
	}

	#[Route('/{scope}/{targetId}/{namespace}/editing-mode', name: 'api_admin_settings_editing_mode', methods: ['PUT'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function updateEditingMode(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		$mode = is_string($payload['editingMode'] ?? null) ? $payload['editingMode'] : '';
		$result = $this->manager->updateEditingMode(
			scope: $parsedScope,
			targetId: $targetId,
			namespace: $namespace,
			editingMode: $mode,
			actor: $user,
			ifMatch: $request->headers->get('If-Match'),
			lockToken: $request->headers->get('X-Editor-Lock-Token'),
			tabId: $request->headers->get('X-Editor-Tab-Id'),
		);

		$response = $this->json($result['body'], $result['status']);
		if (isset($result['etag'])) {
			$response->headers->set('ETag', $result['etag']);
		}

		return $response;
	}

	#[Route('/{scope}/{targetId}/{namespace}/room', name: 'api_admin_settings_room_enter', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	#[Route('/{scope}/{targetId}/{namespace}/room/heartbeat', name: 'api_admin_settings_room_heartbeat', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function enterOrHeartbeat(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$current = $this->manager->read($parsedScope, $targetId, $namespace);
		if (null === $current) {
			return $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$currentEpoch = (int) $current['contentEpoch'];
		$contextType = SettingsManager::contextType($parsedScope, $namespace);
		$contentReplaced = $this->presenceStore->getContentReplaced($contextType, $targetId);
		$payload = $this->decodeJson($request);

		if (isset($payload['epoch']) && '' !== $payload['epoch'] && (!is_numeric($payload['epoch']) || (int) $payload['epoch'] !== $currentEpoch)) {
			return $this->json([
				'error' => 'stale_epoch',
				'epoch' => $currentEpoch,
				'contentReplaced' => $contentReplaced,
			], Response::HTTP_CONFLICT);
		}

		$siteId = SettingsScope::Site === $parsedScope ? $targetId : 0;
		$room = RoomChannel::for($contextType, $targetId, $currentEpoch, $siteId);
		$userId = (int) ($user->getId() ?? 0);
		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
		$color = self::PRESENCE_COLORS[abs($userId) % count(self::PRESENCE_COLORS)];
		$fieldKeyRaw = is_string($payload['fieldKey'] ?? null) ? trim($payload['fieldKey']) : null;
		$fieldKey = null !== $fieldKeyRaw && '' !== $fieldKeyRaw ? mb_substr($fieldKeyRaw, 0, 128) : null;

		$presenceEntry = [
			'userId' => $userId,
			'displayName' => $displayName,
			'color' => $color,
			'blockId' => $fieldKey,
		];
		$this->presenceStore->setPresence($room, $presenceEntry);
		$this->presenceStore->setRoomIndex($room, $presenceEntry);

		$editingModeData = is_array($current['editingMode']) ? $current['editingMode'] : [];
		$effectiveMode = (string) ($editingModeData['effectiveMode'] ?? EditingMode::Collaborative->value);

		if (EditingMode::Exclusive->value === $effectiveMode) {
			$tabId = $this->parseTabId($payload);
			if (null === $tabId) {
				return $this->json(['error' => 'Missing or invalid tabId for exclusive lock mode.'], Response::HTTP_BAD_REQUEST);
			}
			$lockKey = EditorLockKey::for($siteId, $contextType, $targetId);
			$lockResult = $this->lockManager->acquireOrRenew(
				$lockKey,
				['contextType' => $contextType, 'contextId' => $targetId, 'siteId' => $siteId, 'contentLocale' => null],
				$user,
				$displayName,
				$tabId,
			);
			$holderUserId = $lockResult->holder['userId'] ?? null;
			$canForce = $this->canForceTakeover($user, $parsedScope, $targetId);
			$canTakeover = !$lockResult->isAcquired() && ($holderUserId === $userId || $canForce);

			return $this->json([
				'room' => $room,
				'epoch' => $currentEpoch,
				'version' => $current['version'],
				'etag' => $current['etag'],
				'transport' => 'polling',
				'wsUrl' => null,
				'ticket' => null,
				'expiresAt' => null,
				'contentReplaced' => $contentReplaced,
				'editingMode' => $editingModeData,
				'lockStatus' => $lockResult->status,
				'lockToken' => $lockResult->lockToken,
				'lockHolder' => $lockResult->holder,
				'canTakeover' => $canTakeover,
				'presence' => $this->presenceStore->getPresence($room),
			]);
		}

		$wsUrl = is_string($this->collabWsUrl) && '' !== trim($this->collabWsUrl) ? trim($this->collabWsUrl) : null;
		$ticketData = $this->ticketSigner?->issue($room, $siteId, $userId, $displayName, $color, $currentEpoch, null, EditingMode::Collaborative->value);

		return $this->json([
			'room' => $room,
			'epoch' => $currentEpoch,
			'version' => $current['version'],
			'etag' => $current['etag'],
			'transport' => null !== $wsUrl ? 'websocket' : 'polling',
			'wsUrl' => $wsUrl,
			'ticket' => $ticketData['ticket'] ?? null,
			'expiresAt' => $ticketData['expiresAt'] ?? null,
			'contentReplaced' => $contentReplaced,
			'editingMode' => $editingModeData,
			'lockStatus' => 'none',
			'lockToken' => null,
			'lockHolder' => null,
			'canTakeover' => false,
			'presence' => $this->presenceStore->getPresence($room),
		]);
	}

	#[Route('/{scope}/{targetId}/{namespace}/room/takeover', name: 'api_admin_settings_room_takeover', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function takeover(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		$tabId = $this->parseTabId($payload);
		if (null === $tabId) {
			return $this->json(['error' => 'Missing or invalid tabId.'], Response::HTTP_BAD_REQUEST);
		}

		$current = $this->manager->read($parsedScope, $targetId, $namespace);
		$effectiveMode = (string) ($current['editingMode']['effectiveMode'] ?? EditingMode::Collaborative->value);
		if (EditingMode::Exclusive->value !== $effectiveMode) {
			return $this->json(['error' => 'Lock takeover is only available in exclusive editing mode.'], Response::HTTP_CONFLICT);
		}

		$siteId = SettingsScope::Site === $parsedScope ? $targetId : 0;
		$contextType = SettingsManager::contextType($parsedScope, $namespace);
		$lockKey = EditorLockKey::for($siteId, $contextType, $targetId);
		$userId = (int) ($user->getId() ?? 0);
		$currentHolder = $this->lockManager->currentHolder($lockKey);
		$canForce = $this->canForceTakeover($user, $parsedScope, $targetId);
		if (!$canForce && ($currentHolder['userId'] ?? null) !== $userId) {
			return $this->json(['error' => 'You are not authorized to take over this settings lock.'], Response::HTTP_FORBIDDEN);
		}

		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
		$result = $this->lockManager->takeover(
			$lockKey,
			['contextType' => $contextType, 'contextId' => $targetId, 'siteId' => $siteId, 'contentLocale' => null],
			$user,
			$displayName,
			$tabId,
			expectedHolderUserId: $canForce ? null : $userId,
		);
		if (!$result->isAcquired()) {
			return $this->json([
				'ok' => false,
				'error' => 'Lock is now held by another user.',
				'lockHolder' => $result->holder,
			], Response::HTTP_FORBIDDEN);
		}

		$this->auditRecorder->record(
			summary: sprintf('Took over exclusive settings lock for %s (%s #%d)', $namespace, $parsedScope->value, $targetId),
			action: 'settings_lock_takeover',
			objectType: 'settings_state_meta',
			objectId: $targetId,
			details: [
				'scope' => $parsedScope->value,
				'namespace' => $namespace,
				'previousHolder' => $result->previousHolder,
				'newHolder' => $result->holder,
				'lockKey' => $lockKey,
			],
			siteId: $siteId > 0 ? $siteId : null,
		);

		$current = $this->manager->read($parsedScope, $targetId, $namespace);

		return $this->json([
			'ok' => true,
			'lockStatus' => $result->status,
			'lockToken' => $result->lockToken,
			'lockHolder' => $result->holder,
			'version' => $current['version'] ?? 1,
			'epoch' => $current['contentEpoch'] ?? 0,
			'etag' => $current['etag'] ?? null,
		]);
	}

	#[Route('/{scope}/{targetId}/{namespace}/room/leave', name: 'api_admin_settings_room_leave', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function leave(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		$siteId = SettingsScope::Site === $parsedScope ? $targetId : 0;
		$contextType = SettingsManager::contextType($parsedScope, $namespace);
		$current = $this->manager->read($parsedScope, $targetId, $namespace);
		$epoch = (int) ($current['contentEpoch'] ?? 0);
		$room = RoomChannel::for($contextType, $targetId, $epoch, $siteId);
		$userId = (int) ($user->getId() ?? 0);

		$this->presenceStore->leave($room, $userId);
		$tabId = is_string($payload['tabId'] ?? null) && '' !== trim($payload['tabId']) ? trim($payload['tabId']) : null;
		if (null !== $tabId) {
			$this->lockManager->release(EditorLockKey::for($siteId, $contextType, $targetId), $userId, $tabId);
		}

		return $this->json(['ok' => true]);
	}

	#[Route('/{scope}/{targetId}/{namespace}/revisions', name: 'api_admin_settings_revisions_list', methods: ['GET'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function listRevisions(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$beforeRaw = $request->query->getInt('before');
		$before = $beforeRaw > 0 ? $beforeRaw : null;
		$kindRaw = trim($request->query->getString('kind'));
		$kind = '' !== $kindRaw ? $kindRaw : null;
		$limit = max(1, min(100, $request->query->getInt('limit', 30)));

		return $this->json([
			'revisions' => $this->manager->listRevisions($parsedScope, $targetId, $namespace, $before, $kind, $limit),
		]);
	}

	#[Route('/{scope}/{targetId}/{namespace}/revisions/diff', name: 'api_admin_settings_revisions_diff', methods: ['GET'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function diffRevisions(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$from = $request->query->getString('from', '');
		$to = $request->query->getString('to', 'current');
		$diff = $this->manager->diffRevisions($parsedScope, $targetId, $namespace, $from, $to);
		if (null === $diff) {
			return $this->json(['error' => 'Unable to compute diff for the requested revisions.'], Response::HTTP_NOT_FOUND);
		}

		return $this->json($diff);
	}

	#[Route('/{scope}/{targetId}/{namespace}/revisions/{number}', name: 'api_admin_settings_revisions_show', methods: ['GET'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+', 'number' => '\d+'])]
	public function showRevision(string $scope, int $targetId, string $namespace, int $number): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$rev = $this->manager->getRevision($parsedScope, $targetId, $namespace, $number);
		if (null === $rev) {
			return $this->json(['error' => 'Revision not found.'], Response::HTTP_NOT_FOUND);
		}

		return $this->json(['revision' => $rev]);
	}

	#[Route('/{scope}/{targetId}/{namespace}/revisions/checkpoints', name: 'api_admin_settings_revisions_checkpoint', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+'])]
	public function createCheckpoint(string $scope, int $targetId, string $namespace, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}

		$payload = $this->decodeJson($request);
		$note = is_string($payload['note'] ?? null) ? $payload['note'] : null;
		$result = $this->manager->createCheckpoint($parsedScope, $targetId, $namespace, $user, $note);

		return $this->json($result['body'], $result['status']);
	}

	#[Route('/{scope}/{targetId}/{namespace}/revisions/{number}/restore', name: 'api_admin_settings_revisions_restore', methods: ['POST'], requirements: ['targetId' => '\d+', 'namespace' => '[a-zA-Z0-9._-]+', 'number' => '\d+'])]
	public function restoreRevision(string $scope, int $targetId, string $namespace, int $number, Request $request): JsonResponse
	{
		[$parsedScope, $schema, $denied] = $this->resolveAndAuthorize($scope, $targetId, $namespace);
		if (null !== $denied || null === $parsedScope || null === $schema) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}
		$user = $this->getUser();
		if (!$user instanceof User) {
			return $this->json(['error' => 'Forbidden.'], Response::HTTP_FORBIDDEN);
		}
		if (SettingsScope::Application === $parsedScope || in_array($namespace, ['core.site.intranet', 'core.site.delivery'], true)) {
			$this->sudoModeGuard?->requireRecentAuthentication();
		}

		$payload = $this->decodeJson($request);
		$note = is_string($payload['note'] ?? null) ? $payload['note'] : null;
		$ifMatch = $request->headers->get('If-Match') ?? (is_string($payload['ifMatch'] ?? null) ? $payload['ifMatch'] : null);

		$result = $this->manager->restoreRevision(
			scope: $parsedScope,
			targetId: $targetId,
			namespace: $namespace,
			revisionNumber: $number,
			actor: $user,
			note: $note,
			ifMatch: $ifMatch,
			lockToken: $request->headers->get('X-Editor-Lock-Token'),
			tabId: $request->headers->get('X-Editor-Tab-Id'),
		);

		$response = $this->json($result['body'], $result['status']);
		if (isset($result['etag'])) {
			$response->headers->set('ETag', $result['etag']);
		}

		return $response;
	}

	/**
	 * @return array{0: ?SettingsScope, 1: ?SettingsSchema, 2: ?JsonResponse}
	 */
	private function resolveAndAuthorize(string $scope, int $targetId, string $namespace): array
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, null, $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN)];
		}
		$parsedScope = SettingsScope::tryFromString($scope);
		if (null === $parsedScope || $targetId <= 0) {
			return [null, null, $this->json(['error' => 'Invalid scope or targetId.'], Response::HTTP_BAD_REQUEST)];
		}

		$user = $this->getUser();
		if (!$user instanceof User) {
			return [null, null, $this->json(['error' => 'Authentication required.'], Response::HTTP_UNAUTHORIZED)];
		}

		$siteObj = null;
		$appObj = null;
		if (SettingsScope::Site === $parsedScope) {
			$foundSite = $this->sites->find($targetId, null, null, ['filterBySite' => false]);
			if (!$foundSite instanceof Site) {
				return [null, null, $this->json(['error' => 'Site not found.'], Response::HTTP_NOT_FOUND)];
			}
			$siteObj = $foundSite;
		} elseif (SettingsScope::Application === $parsedScope) {
			$foundApp = $this->applications->find($targetId);
			if (!$foundApp instanceof Application) {
				return [null, null, $this->json(['error' => 'Application not found.'], Response::HTTP_NOT_FOUND)];
			}
			$appObj = $foundApp;
		} elseif (SettingsScope::User === $parsedScope) {
			if (!$this->users->find($targetId) instanceof User) {
				return [null, null, $this->json(['error' => 'User not found.'], Response::HTTP_NOT_FOUND)];
			}
		}

		$schema = $this->registry->get($namespace, true, $siteObj, $appObj);
		if (null === $schema || !$schema->supportsScope($parsedScope)) {
			return [null, null, $this->json(['error' => 'Settings namespace not found.'], Response::HTTP_NOT_FOUND)];
		}

		$allowed = match ($parsedScope) {
			SettingsScope::Application => $this->siteAccessPolicy->isGlobalAdmin($user),
			SettingsScope::Site => $this->siteAccessPolicy->canManageSite($user, $siteObj, $schema->requiredRoles),
			SettingsScope::User => (((int) ($user->getId() ?? 0) === $targetId) || $this->siteAccessPolicy->isGlobalAdmin($user)) && $this->hasAnyRole($schema->requiredRoles),
		};

		if (!$allowed) {
			return [null, null, $this->json(['error' => 'Access denied for this settings scope.'], Response::HTTP_FORBIDDEN)];
		}

		return [$parsedScope, $schema, null];
	}

	/**
	 * @param list<string> $roles
	 */
	private function hasAnyRole(array $roles): bool
	{
		foreach ($roles as $role) {
			if ($this->isGranted($role)) {
				return true;
			}
		}

		return false;
	}

	private function canViewSchema(User $user, SettingsSchema $schema, ?SettingsScope $requestedScope, ?Site $site): bool
	{
		if (SettingsScope::Application === $requestedScope || ($schema->scopes === [SettingsScope::Application])) {
			return $this->siteAccessPolicy->isGlobalAdmin($user);
		}
		if (SettingsScope::User === $requestedScope || ($schema->scopes === [SettingsScope::User])) {
			return $this->hasAnyRole($schema->requiredRoles);
		}
		if (null !== $site) {
			return $this->siteAccessPolicy->canManageSite($user, $site, $schema->requiredRoles);
		}

		return $this->siteAccessPolicy->isGlobalAdmin($user) || $this->hasAnyRole($schema->requiredRoles);
	}

	private function canForceTakeover(User $user, SettingsScope $scope, int $targetId): bool
	{
		if ($this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}
		if (SettingsScope::Site === $scope) {
			$site = $this->sites->find($targetId, null, null, ['filterBySite' => false]);

			return $site instanceof Site && $this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		}

		return false;
	}

	/** @param array<string,mixed> $values */
	private function hasIncomingSecretRotation(SettingsSchema $schema, array $values): bool
	{
		foreach ($schema->fields as $field) {
			if (!$field->sensitive || !array_key_exists($field->key, $values)) {
				continue;
			}
			$v = $values[$field->key];
			if (is_string($v) && '' !== trim($v) && '********' !== trim($v)) {
				return true;
			}
		}

		return false;
	}

	/** @param array<string,mixed> $payload */
	private function parseTabId(array $payload): ?string
	{
		$raw = $payload['tabId'] ?? null;
		if (!is_string($raw)) {
			return null;
		}
		$trimmed = trim($raw);

		return ('' !== $trimmed && strlen($trimmed) <= 64) ? $trimmed : null;
	}

	/** @return array<string,mixed> */
	private function decodeJson(Request $request): array
	{
		$decoded = json_decode($request->getContent(), true);

		return is_array($decoded) ? $decoded : [];
	}
}
