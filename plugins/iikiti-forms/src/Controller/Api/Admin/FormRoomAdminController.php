<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Controller\Api\Admin;

use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Controller\AppController;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Plugin\Attribute\RequiresPlugin;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Security\MfaAuthenticationGate;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Web\BlockEditor\Collaboration\CollabTicketSigner;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditingMode;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockKey;
use iikiti\CMS\Web\BlockEditor\Collaboration\EditorLockManager;
use iikiti\CMS\Web\BlockEditor\Collaboration\PresenceStore;
use iikiti\CMS\Web\BlockEditor\Collaboration\RoomChannel;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Repository\FormDefinitionRepository;
use iikiti\Extension\Forms\Service\FormConcurrencyService;
use Psr\Container\ContainerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[AsController]
#[RequiresPlugin('iikiti-forms')]
#[Route('/api/admin/plugins/iikiti-forms/forms/{id}/room', requirements: ['id' => '\d+'])]
#[IsGranted('ROLE_SITE_MANAGER')]
final class FormRoomAdminController extends AppController
{
	private const PRESENCE_COLORS = ['#2563eb', '#059669', '#d97706', '#dc2626', '#7c3aed', '#db2777', '#0891b2', '#4f46e5'];

	public function __construct(
		Security $security,
		ContainerInterface $container,
		private readonly FormDefinitionRepository $forms,
		private readonly FormConcurrencyService $concurrency,
		private readonly SiteAccessPolicy $siteAccessPolicy,
		private readonly EditorLockManager $lockManager,
		private readonly PresenceStore $presenceStore,
		private readonly AuditRecorder $audit,
		private readonly ?MfaAuthenticationGate $mfaGate = null,
		private readonly ?CollabTicketSigner $ticketSigner = null,
		#[Autowire('%env(default::string:COLLAB_WS_URL)%')]
		private readonly ?string $collabWsUrl = null,
	) {
		parent::__construct($security, $container);
	}

	#[Route('', name: 'api_admin_forms_room_enter', methods: ['POST'])]
	#[Route('/heartbeat', name: 'api_admin_forms_room_heartbeat', methods: ['POST'])]
	public function enterOrHeartbeat(int $id, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($id);
		if (null !== $denied || !$user instanceof User || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$site = SiteRegistry::getCurrent();
		$siteId = (int) ($site->getId() ?? 0);
		$currentEpoch = $form->getContentEpoch();
		$contentReplaced = $this->presenceStore->getContentReplaced('form', $id);
		$payload = $this->decodeJson($request);

		if (isset($payload['epoch']) && '' !== $payload['epoch'] && (!is_numeric($payload['epoch']) || (int) $payload['epoch'] !== $currentEpoch)) {
			return $this->json([
				'error' => 'stale_epoch',
				'epoch' => $currentEpoch,
				'contentReplaced' => $contentReplaced,
			], Response::HTTP_CONFLICT);
		}

		$room = RoomChannel::for('form', $id, $currentEpoch, $siteId);
		$userId = (int) ($user->getId() ?? 0);
		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
		$color = self::PRESENCE_COLORS[abs($userId) % count(self::PRESENCE_COLORS)];
		$fieldIdRaw = is_string($payload['fieldId'] ?? null) ? trim($payload['fieldId']) : null;
		$fieldId = null !== $fieldIdRaw && '' !== $fieldIdRaw ? mb_substr($fieldIdRaw, 0, 128) : null;

		$presenceEntry = [
			'userId' => $userId,
			'displayName' => $displayName,
			'color' => $color,
			'blockId' => $fieldId,
		];
		$this->presenceStore->setPresence($room, $presenceEntry);
		$this->presenceStore->setRoomIndex($room, $presenceEntry);

		$resolvedMode = $this->concurrency->resolveEditingMode($form, $site);

		if (EditingMode::Exclusive === $resolvedMode->effectiveMode) {
			$tabId = $this->parseTabId($payload);
			if (null === $tabId) {
				return $this->json(['error' => 'Missing or invalid tabId for exclusive lock mode.'], Response::HTTP_BAD_REQUEST);
			}
			$lockKey = EditorLockKey::for($siteId, 'form', $id);
			$lockResult = $this->lockManager->acquireOrRenew(
				$lockKey,
				['contextType' => 'form', 'contextId' => $id, 'siteId' => $siteId, 'contentLocale' => null],
				$user,
				$displayName,
				$tabId,
			);
			$holderUserId = $lockResult->holder['userId'] ?? null;
			$canTakeover = !$lockResult->isAcquired() && (
				$holderUserId === $userId ||
				$this->siteAccessPolicy->isGlobalAdmin($user) ||
				$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])
			);

			return $this->json([
				'room' => $room,
				'epoch' => $currentEpoch,
				'version' => $form->getVersion(),
				'etag' => $form->computeEtag(),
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
				'presence' => $this->presenceStore->getPresence($room),
			]);
		}

		$wsUrl = is_string($this->collabWsUrl) && '' !== trim($this->collabWsUrl) ? trim($this->collabWsUrl) : null;
		$ticketData = $this->ticketSigner?->issue($room, $siteId, $userId, $displayName, $color, $currentEpoch, null, EditingMode::Collaborative->value);

		return $this->json([
			'room' => $room,
			'epoch' => $currentEpoch,
			'version' => $form->getVersion(),
			'etag' => $form->computeEtag(),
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
			'presence' => $this->presenceStore->getPresence($room),
		]);
	}

	#[Route('/takeover', name: 'api_admin_forms_room_takeover', methods: ['POST'])]
	public function takeover(int $id, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($id);
		if (null !== $denied || !$user instanceof User || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		$tabId = $this->parseTabId($payload);
		if (null === $tabId) {
			return $this->json(['error' => 'Missing or invalid tabId.'], Response::HTTP_BAD_REQUEST);
		}

		$site = SiteRegistry::getCurrent();
		$siteId = $form->getSiteId();
		$lockKey = EditorLockKey::for($siteId, 'form', $id);
		$userId = (int) ($user->getId() ?? 0);
		$canForce = $this->siteAccessPolicy->isGlobalAdmin($user) ||
			$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM']);
		$currentHolder = $this->lockManager->currentHolder($lockKey);
		if (!$canForce && ($currentHolder['userId'] ?? null) !== $userId) {
			return $this->json(['error' => 'You are not authorized to take over this form lock.'], Response::HTTP_FORBIDDEN);
		}

		$displayName = $user->getUsername() ?? $user->getUserIdentifier();
		$result = $this->lockManager->takeover(
			$lockKey,
			['contextType' => 'form', 'contextId' => $id, 'siteId' => $siteId, 'contentLocale' => null],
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

		$this->audit->record(
			summary: sprintf('Took over exclusive editing lock on form #%d (%s)', $id, $form->getSlug()),
			action: 'form_lock_takeover',
			objectType: 'form_definitions',
			objectId: $id,
			details: [
				'previousHolder' => $result->previousHolder,
				'newHolder' => $result->holder,
				'lockKey' => $lockKey,
			],
			siteId: $siteId,
		);

		return $this->json([
			'ok' => true,
			'lockStatus' => $result->status,
			'lockToken' => $result->lockToken,
			'lockHolder' => $result->holder,
			'version' => $form->getVersion(),
			'epoch' => $form->getContentEpoch(),
			'etag' => $form->computeEtag(),
		]);
	}

	#[Route('/leave', name: 'api_admin_forms_room_leave', methods: ['POST'])]
	public function leave(int $id, Request $request): JsonResponse
	{
		[$user, $form, $denied] = $this->loadAndAuthorize($id);
		if (null !== $denied || !$user instanceof User || !$form instanceof FormDefinition) {
			return $denied ?? $this->json(['error' => 'Not found.'], Response::HTTP_NOT_FOUND);
		}

		$payload = $this->decodeJson($request);
		$siteId = $form->getSiteId();
		$room = RoomChannel::for('form', $id, $form->getContentEpoch(), $siteId);
		$userId = (int) ($user->getId() ?? 0);

		$this->presenceStore->leave($room, $userId);
		$tabId = is_string($payload['tabId'] ?? null) && '' !== trim($payload['tabId']) ? trim($payload['tabId']) : null;
		if (null !== $tabId) {
			$this->lockManager->release(EditorLockKey::for($siteId, 'form', $id), $userId, $tabId);
		}

		return $this->json(['ok' => true]);
	}

	/**
	 * @return array{0: ?User, 1: ?FormDefinition, 2: ?JsonResponse}
	 */
	private function loadAndAuthorize(int $id): array
	{
		if (null !== $this->mfaGate && !$this->mfaGate->allowsFullyAuthenticatedUser()) {
			return [null, null, $this->json(['error' => 'MFA verification required.'], Response::HTTP_FORBIDDEN)];
		}
		if (!SiteRegistry::hasCurrent() || (int) (SiteRegistry::getCurrent()->getId() ?? 0) <= 0) {
			return [null, null, $this->json(['error' => 'Site context required.'], Response::HTTP_BAD_REQUEST)];
		}
		$user = $this->getUser();
		$site = SiteRegistry::getCurrent();
		if (!$user instanceof User || !$this->siteAccessPolicy->canManageSite($user, $site, ['ROLE_SITE_MANAGER', 'ROLE_ADMIN', 'ROLE_SYSTEM'])) {
			return [null, null, $this->json(['error' => 'Access denied for this site.'], Response::HTTP_FORBIDDEN)];
		}
		$siteId = (int) ($site->getId() ?? 0);
		$form = $this->forms->findOneBy(['id' => $id, 'siteId' => $siteId]);
		if (!$form instanceof FormDefinition) {
			return [null, null, $this->json(['error' => 'Form not found.'], Response::HTTP_NOT_FOUND)];
		}

		return [$user, $form, null];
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
