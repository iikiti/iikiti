<?php

declare(strict_types=1);

namespace iikiti\CMS\Controller\Api\Admin;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Notification\Notification;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\NotificationCadence;
use iikiti\CMS\Notification\NotificationCategoryRegistry;
use iikiti\CMS\Notification\NotificationChannelRegistry;
use iikiti\CMS\Notification\NotificationPreferenceResolver;
use iikiti\CMS\Notification\NotificationUnreadCache;
use iikiti\CMS\Registry\SiteRegistry;
use iikiti\CMS\Repository\Notification\NotificationRepository;
use iikiti\CMS\Repository\Notification\UserNotificationPreferenceRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/admin/notifications')]
#[IsGranted('IS_AUTHENTICATED_FULLY')]
final class NotificationController extends AbstractController
{
	private const int MAX_PREFERENCE_ENTRIES = 200;

	public function __construct(
		private readonly NotificationRepository $notifications,
		private readonly UserNotificationPreferenceRepository $preferences,
		private readonly NotificationCategoryRegistry $categories,
		private readonly NotificationChannelRegistry $channels,
		private readonly NotificationPreferenceResolver $preferenceResolver,
		private readonly NotificationUnreadCache $unreadCache,
		private readonly EntityManagerInterface $entityManager,
		private readonly Connection $connection,
		private readonly ?AuditRecorder $auditRecorder = null,
		private readonly ?DatabaseTableNameResolver $tableNames = null,
		private readonly ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	#[Route('', name: 'api_admin_notifications_list', methods: ['GET'])]
	public function list(Request $request): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();

		$status = strtolower(trim($request->query->getString('status', 'all')));
		if (!in_array($status, ['all', 'unread', 'archived'], true)) {
			$status = 'all';
		}

		$category = trim($request->query->getString('category', ''));
		$categoryFilter = '' !== $category ? $category : null;
		$siteIdParam = $request->query->getInt('siteId', 0);
		if ($siteIdParam > 0 && !$this->canAccessSite($user, $siteIdParam)) {
			return $this->noStoreJson(['error' => 'Forbidden site scope.'], Response::HTTP_FORBIDDEN);
		}
		$siteIdFilter = $siteIdParam > 0 ? $siteIdParam : null;
		$limit = max(1, min(100, $request->query->getInt('limit', 30)));
		$offset = max(0, $request->query->getInt('offset', 0));

		$items = $this->notifications->findForUser($userId, $status, $categoryFilter, $siteIdFilter, $limit, $offset);
		$unreadCount = $this->notifications->countUnreadForUser($userId, $siteIdFilter);

		return $this->noStoreJson([
			'items' => array_map(static fn (Notification $n): array => $n->toArray(), $items),
			'unreadCount' => $unreadCount,
			'limit' => $limit,
			'offset' => $offset,
		]);
	}

	#[Route('/unread-count', name: 'api_admin_notifications_unread_count', methods: ['GET'])]
	public function unreadCount(Request $request): Response
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$siteIdParam = $request->query->getInt('siteId', 0);
		if ($siteIdParam > 0 && !$this->canAccessSite($user, $siteIdParam)) {
			return $this->noStoreJson(['error' => 'Forbidden site scope.'], Response::HTTP_FORBIDDEN);
		}
		$siteIdFilter = $siteIdParam > 0 ? $siteIdParam : null;

		$revision = $this->unreadCache->getRevision($userId);
		$etag = sprintf('"notif-%d-%d-%d"', $userId, $siteIdFilter ?? 0, $revision);

		$response = new JsonResponse();
		$response->setEtag($etag);
		$response->setPrivate();
		$response->headers->addCacheControlDirective('no-cache', true);
		if ($response->isNotModified($request)) {
			return $response;
		}

		$unreadCount = $this->notifications->countUnreadForUser($userId, $siteIdFilter);
		$response->setData([
			'unreadCount' => $unreadCount,
			'revision' => $revision,
		]);

		return $response;
	}

	#[Route('/{id}/read', name: 'api_admin_notifications_mark_read', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function markRead(int $id): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$notification = $this->findOwnedNotification($id, $userId);
		if (null === $notification) {
			return $this->noStoreJson(['error' => 'Notification not found.'], Response::HTTP_NOT_FOUND);
		}

		$notification->markRead();
		$this->entityManager->flush();
		$revision = $this->unreadCache->bump($userId);

		return $this->noStoreJson(['item' => $notification->toArray(), 'revision' => $revision]);
	}

	#[Route('/{id}/unread', name: 'api_admin_notifications_mark_unread', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function markUnread(int $id): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$notification = $this->findOwnedNotification($id, $userId);
		if (null === $notification) {
			return $this->noStoreJson(['error' => 'Notification not found.'], Response::HTTP_NOT_FOUND);
		}

		$notification->markUnread();
		$this->entityManager->flush();
		$revision = $this->unreadCache->bump($userId);

		return $this->noStoreJson(['item' => $notification->toArray(), 'revision' => $revision]);
	}

	#[Route('/mark-all-read', name: 'api_admin_notifications_mark_all_read', methods: ['POST'])]
	public function markAllRead(Request $request): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$nowStr = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$siteId = $request->query->getInt('siteId', 0);
		if ($siteId > 0 && !$this->canAccessSite($user, $siteId)) {
			return $this->noStoreJson(['error' => 'Forbidden site scope.'], Response::HTTP_FORBIDDEN);
		}

		$q = fn (string $sql): string => null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql;
		if ($siteId > 0) {
			$updated = $this->connection->executeStatement(
				$q('UPDATE notifications SET read_at = :now WHERE recipient_user_id = :userId AND in_app_visible = TRUE AND read_at IS NULL AND archived_at IS NULL AND (site_id = :siteId OR site_id = 0)'),
				['now' => $nowStr, 'userId' => $userId, 'siteId' => $siteId],
			);
		} else {
			$updated = $this->connection->executeStatement(
				$q('UPDATE notifications SET read_at = :now WHERE recipient_user_id = :userId AND in_app_visible = TRUE AND read_at IS NULL AND archived_at IS NULL'),
				['now' => $nowStr, 'userId' => $userId],
			);
		}

		$revision = $this->unreadCache->bump($userId);
		$remainingUnread = $this->notifications->countUnreadForUser($userId, $siteId > 0 ? $siteId : null);

		return $this->noStoreJson(['updated' => $updated, 'unreadCount' => $remainingUnread, 'revision' => $revision]);
	}

	#[Route('/{id}/archive', name: 'api_admin_notifications_archive', methods: ['POST'], requirements: ['id' => '\d+'])]
	public function archive(int $id): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$notification = $this->findOwnedNotification($id, $userId);
		if (null === $notification) {
			return $this->noStoreJson(['error' => 'Notification not found.'], Response::HTTP_NOT_FOUND);
		}

		$notification->archive();
		$this->entityManager->flush();
		$revision = $this->unreadCache->bump($userId);

		return $this->noStoreJson(['item' => $notification->toArray(), 'revision' => $revision]);
	}

	#[Route('/preferences', name: 'api_admin_notifications_preferences_get', methods: ['GET'])]
	public function getPreferences(Request $request): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();
		$site = SiteRegistry::hasCurrent() ? SiteRegistry::getCurrent() : null;
		$siteId = $request->query->getInt('siteId', (int) ($site?->getId() ?? 0));
		if ($siteId > 0 && !$this->canAccessSite($user, $siteId)) {
			return $this->noStoreJson(['error' => 'Forbidden site scope.'], Response::HTTP_FORBIDDEN);
		}

		$availableChannels = $this->channels->availableForSite($site);
		$stored = $this->preferences->findForUsers([$userId]);
		$indexed = $this->preferenceResolver->indexPreferences($stored);

		// Read stored digest schedule from site-scoped preference first, then global,
		// instead of overwriting inside the category loop.
		$digestHour = 9;
		$digestDay = 1;
		foreach ([$siteId, 0] as $candidateSiteId) {
			foreach ($stored as $pref) {
				if ($pref->getSiteId() === $candidateSiteId && 'email' === $pref->getChannel()) {
					$digestHour = $pref->getDigestHourLocal();
					$digestDay = $pref->getDigestDayOfWeek();
					break 2;
				}
			}
		}

		$matrix = [];
		foreach ($this->categories->all() as $cat) {
			$channelValues = [];
			foreach ($availableChannels as $ch) {
				$resolved = $this->preferenceResolver->resolve($userId, $siteId, $cat->key, $ch->getKey(), $indexed);
				$channelValues[$ch->getKey()] = $resolved['cadence']->value;
			}
			$matrix[] = array_merge($cat->toArray(), ['channels' => $channelValues]);
		}

		return $this->noStoreJson([
			'siteId' => $siteId,
			'timeZone' => null !== $user->getTimeZone() ? (string) $user->getTimeZone() : 'UTC',
			'digestHourLocal' => $digestHour,
			'digestDayOfWeek' => $digestDay,
			'channels' => array_map(static fn ($ch): array => [
				'key' => $ch->getKey(),
				'label' => $ch->getLabel(),
				'supportsDigest' => $ch->supportsDigest(),
			], $availableChannels),
			'categories' => $matrix,
		]);
	}

	#[Route('/preferences', name: 'api_admin_notifications_preferences_put', methods: ['PUT'])]
	public function updatePreferences(Request $request): JsonResponse
	{
		$user = $this->requireCurrentUser();
		$userId = (int) $user->getId();

		$data = json_decode($request->getContent(), true);
		if (!is_array($data)) {
			return $this->noStoreJson(['error' => 'Invalid JSON payload.'], Response::HTTP_BAD_REQUEST);
		}

		$siteId = isset($data['siteId']) && is_int($data['siteId']) && $data['siteId'] >= 0 ? $data['siteId'] : 0;
		if ($siteId > 0 && !$this->canAccessSite($user, $siteId)) {
			return $this->noStoreJson(['error' => 'Forbidden site scope.'], Response::HTTP_FORBIDDEN);
		}

		$digestHour = $data['digestHourLocal'] ?? 9;
		$digestDay = $data['digestDayOfWeek'] ?? 1;

		if (!is_int($digestHour) || $digestHour < 0 || $digestHour > 23) {
			return $this->noStoreJson(['error' => 'digestHourLocal must be an integer between 0 and 23.'], Response::HTTP_BAD_REQUEST);
		}
		if (!is_int($digestDay) || $digestDay < 1 || $digestDay > 7) {
			return $this->noStoreJson(['error' => 'digestDayOfWeek must be an integer between 1 and 7.'], Response::HTTP_BAD_REQUEST);
		}

		$entries = $data['preferences'] ?? null;
		if (!is_array($entries)) {
			return $this->noStoreJson(['error' => 'preferences array is required.'], Response::HTTP_BAD_REQUEST);
		}
		if (count($entries) > self::MAX_PREFERENCE_ENTRIES) {
			return $this->noStoreJson(['error' => sprintf('At most %d preference entries may be updated per request.', self::MAX_PREFERENCE_ENTRIES)], Response::HTTP_BAD_REQUEST);
		}

		$nowStr = new \DateTimeImmutable('now', new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP');
		$validatedRows = [];

		foreach ($entries as $entry) {
			if (!is_array($entry)) {
				return $this->noStoreJson(['error' => 'Each preference entry must be an object.'], Response::HTTP_BAD_REQUEST);
			}
			$category = is_string($entry['category'] ?? null) ? trim($entry['category']) : '';
			$channel = is_string($entry['channel'] ?? null) ? trim($entry['channel']) : '';
			$cadenceRaw = is_string($entry['cadence'] ?? null) ? trim($entry['cadence']) : '';

			if ('*' !== $category && !$this->categories->has($category)) {
				return $this->noStoreJson(['error' => sprintf('Unknown notification category "%s".', $category)], Response::HTTP_BAD_REQUEST);
			}
			$channelObj = $this->channels->get($channel);
			if (null === $channelObj) {
				return $this->noStoreJson(['error' => sprintf('Unknown notification channel "%s".', $channel)], Response::HTTP_BAD_REQUEST);
			}
			$cadence = NotificationCadence::tryFrom($cadenceRaw);
			if (null === $cadence) {
				return $this->noStoreJson(['error' => sprintf('Invalid cadence "%s".', $cadenceRaw)], Response::HTTP_BAD_REQUEST);
			}
			if (!$channelObj->supportsDigest() && in_array($cadence, [NotificationCadence::Daily, NotificationCadence::Weekly], true)) {
				return $this->noStoreJson(['error' => sprintf('Channel "%s" does not support digest cadences.', $channel)], Response::HTTP_BAD_REQUEST);
			}

			$validatedRows[] = [
				'category' => $category,
				'channel' => $channel,
				'cadence' => $cadence->value,
			];
		}

		$upsertSql = <<<'SQL'
				INSERT INTO user_notification_preferences (
					user_id, site_id, category, channel, cadence, digest_hour_local, digest_day_of_week, updated_at
				) VALUES (
					:user_id, :site_id, :category, :channel, :cadence, :digest_hour, :digest_day, :updated_at
				)
				ON CONFLICT (user_id, site_id, category, channel) DO UPDATE SET
					cadence = EXCLUDED.cadence,
					digest_hour_local = EXCLUDED.digest_hour_local,
					digest_day_of_week = EXCLUDED.digest_day_of_week,
					updated_at = EXCLUDED.updated_at
			SQL;
		$qualifiedUpsert = null !== $this->tableNames ? $this->tableNames->qualifySql($upsertSql) : $upsertSql;

		$this->connection->transactional(static function (Connection $conn) use ($validatedRows, $qualifiedUpsert, $userId, $siteId, $digestHour, $digestDay, $nowStr): void {
			foreach ($validatedRows as $row) {
				$conn->executeStatement(
					$qualifiedUpsert,
					[
						'user_id' => $userId,
						'site_id' => $siteId,
						'category' => $row['category'],
						'channel' => $row['channel'],
						'cadence' => $row['cadence'],
						'digest_hour' => $digestHour,
						'digest_day' => $digestDay,
						'updated_at' => $nowStr,
					],
				);
			}
		});

		$this->auditRecorder?->record(
			summary: sprintf('Updated %d notification preferences (site #%d)', count($validatedRows), $siteId),
			action: 'notification_prefs_updated',
			objectType: 'User',
			objectId: $userId,
			details: [
				'count' => count($validatedRows),
				'digestHourLocal' => $digestHour,
				'digestDayOfWeek' => $digestDay,
			],
			siteId: $siteId,
			actorType: 'user',
		);

		return $this->noStoreJson(['saved' => count($validatedRows)]);
	}

	private function requireCurrentUser(): User
	{
		$user = $this->getUser();
		if (!$user instanceof User || null === $user->getId()) {
			throw $this->createAccessDeniedException('Authentication required.');
		}

		return $user;
	}

	private function canAccessSite(User $user, int $siteId): bool
	{
		if (null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		return $user->registeredToSite($siteId);
	}

	private function findOwnedNotification(int $id, int $userId): ?Notification
	{
		$notification = $this->notifications->find($id);
		if (
			!$notification instanceof Notification ||
			$notification->getRecipientUserId() !== $userId ||
			!$notification->isInAppVisible()
		) {
			return null;
		}

		return $notification;
	}

	/**
	 * @param array<string, mixed> $payload
	 */
	private function noStoreJson(array $payload, int $status = Response::HTTP_OK): JsonResponse
	{
		$response = new JsonResponse($payload, $status);
		$response->setPrivate();
		$response->headers->addCacheControlDirective('no-store', true);

		return $response;
	}
}
