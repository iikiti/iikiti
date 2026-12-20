<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Notification\Channel\InAppNotificationChannel;
use iikiti\CMS\Notification\Digest\NotificationDigestScheduler;
use iikiti\CMS\Notification\Message\DispatchNotificationChannelMessage;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Repository\Notification\UserNotificationPreferenceRepository;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\CMS\Repository\Object\UserRepository;
use iikiti\CMS\Security\SiteAccessPolicy;
use iikiti\CMS\Url\UriHelper;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DispatchAfterCurrentBusStamp;

/**
 * Central notification router (single source of truth for all producers):
 * - Batch-resolves recipients from user IDs and role keys (no N+1).
 * - Deduplicates and excludes `actorUserId` unless `allowSelf === true`.
 * - Strictly validates `actionUrl` via `UriHelper` (drops invalid URLs fail-closed).
 * - Persists backing `notifications` rows idempotently via DBAL `INSERT ... ON CONFLICT DO NOTHING`.
 * - Enqueues `notification_digest_items` for `daily`/`weekly` preferences in user timezone.
 * - Dispatches `instant` external channels and `core.trigger.notification_created` post-commit.
 */
final readonly class NotificationDispatcher
{
	public function __construct(
		private Connection $connection,
		private InAppNotificationChannel $inAppChannel,
		private NotificationChannelRegistry $channels,
		private NotificationPreferenceResolver $preferenceResolver,
		private NotificationDigestScheduler $digestScheduler,
		private NotificationUnreadCache $unreadCache,
		private UserNotificationPreferenceRepository $preferenceRepository,
		private UserRepository $users,
		private ?SiteRepository $sites = null,
		private ?MessageBusInterface $messageBus = null,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
		private ?DatabaseTableNameResolver $tableNames = null,
		private ?SiteAccessPolicy $siteAccessPolicy = null,
	) {
	}

	/**
	 * @return list<int> IDs of newly persisted notification rows
	 */
	public function dispatch(NotificationMessage $message): array
	{
		$site = null;
		if ($message->siteId > 0 && null !== $this->sites) {
			$candidate = $this->sites->find($message->siteId);
			$site = $candidate instanceof Site ? $candidate : null;
		}
		$safeActionUrl = $this->sanitizeActionUrl($message->actionUrl, $site);
		$sanitized = $safeActionUrl !== $message->actionUrl ? $message->withActionUrl($safeActionUrl) : $message;

		$recipientUsers = $this->resolveRecipients($sanitized, $site);
		if ([] === $recipientUsers) {
			return [];
		}

		$recipientIds = array_map(static fn (User $u): int => (int) $u->getId(), $recipientUsers);
		$indexedPrefs = $this->preferenceResolver->indexPreferences($this->preferenceRepository->findForUsers($recipientIds));

		$availableChannels = $this->channels->availableForSite($site);
		$nowUtc = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		$createdIds = [];
		$bumpUserIds = [];

		foreach ($recipientUsers as $user) {
			$userId = (int) $user->getId();
			$channelCadences = [];
			$needsBackingRow = false;

			foreach ($availableChannels as $channel) {
				$channelKey = $channel->getKey();
				$resolved = $this->preferenceResolver->resolve($userId, $sanitized->siteId, $sanitized->category, $channelKey, $indexedPrefs);
				$channelCadences[$channelKey] = $resolved;
				if (NotificationCadence::Off !== $resolved['cadence']) {
					$needsBackingRow = true;
				}
			}

			if (!$needsBackingRow) {
				continue;
			}

			$inAppPref = $channelCadences['in_app']['cadence'] ?? NotificationCadence::Off;
			$inAppVisible = NotificationCadence::Off !== $inAppPref;

			$notificationId = $this->inAppChannel->insertIdempotent($sanitized, $userId, $inAppVisible);
			if (null === $notificationId) {
				continue;
			}

			$createdIds[] = $notificationId;
			if ($inAppVisible) {
				$bumpUserIds[] = $userId;
			}

			foreach ($availableChannels as $channel) {
				$channelKey = $channel->getKey();
				if ('in_app' === $channelKey) {
					continue;
				}
				$pref = $channelCadences[$channelKey] ?? null;
				if (null === $pref || NotificationCadence::Off === $pref['cadence']) {
					continue;
				}

				if (NotificationCadence::Instant === $pref['cadence']) {
					$this->messageBus?->dispatch(
						new DispatchNotificationChannelMessage($notificationId, $userId, $channelKey),
						[new DispatchAfterCurrentBusStamp()],
					);
				} elseif ($channel->supportsDigest() && in_array($pref['cadence'], [NotificationCadence::Daily, NotificationCadence::Weekly], true)) {
					$tz = null !== $user->getTimeZone() ? $user->getTimeZone()->toDateTimeZone() : new \DateTimeZone('UTC');
					$scheduledFor = $this->digestScheduler->nextScheduledFor(
						$pref['cadence']->value,
						$pref['digestHourLocal'],
						$pref['digestDayOfWeek'],
						$tz,
						$nowUtc,
					);
					$this->enqueueDigestItem($notificationId, $userId, $sanitized->siteId, $channelKey, $pref['cadence']->value, $scheduledFor, $nowUtc);
				}
			}

			$this->pipelineDispatcher?->dispatch(
				siteId: $sanitized->siteId,
				triggerKey: 'core.trigger.notification_created',
				triggerPayload: [
					'notificationId' => $notificationId,
					'category' => $sanitized->category,
					'severity' => $sanitized->severity->value,
					'siteId' => $sanitized->siteId,
					'entityType' => $sanitized->entityType,
					'entityId' => $sanitized->entityId,
				],
				idempotencyKey: 'notif_created_'.$notificationId,
			);
		}

		if ([] !== $bumpUserIds) {
			$this->unreadCache->bumpMany($bumpUserIds);
		}

		return $createdIds;
	}

	/**
	 * @return list<User>
	 */
	private function resolveRecipients(NotificationMessage $message, ?Site $site = null): array
	{
		$userIdSet = [];
		foreach ($message->recipientUserIds as $uid) {
			if ($uid > 0) {
				$userIdSet[$uid] = true;
			}
		}

		if ([] !== $message->recipientRoleKeys) {
			$roleUserIds = $this->findUserIdsByRoleKeys($message->recipientRoleKeys, $message->siteId, $site);
			foreach ($roleUserIds as $uid) {
				if ($uid > 0) {
					$userIdSet[$uid] = true;
				}
			}
		}

		if (!$message->allowSelf && null !== $message->actorUserId && $message->actorUserId > 0) {
			unset($userIdSet[$message->actorUserId]);
		}

		if ([] === $userIdSet) {
			return [];
		}

		$found = $this->users->findBy(['id' => array_keys($userIdSet)]);
		$result = [];
		foreach ($found as $user) {
			if (null === $user->getId() || !$user->isActive()) {
				continue;
			}
			// Fail-closed tenant isolation: for site-scoped notifications, only
			// deliver to global admins or users registered to that site.
			if ($message->siteId > 0 && !$this->isUserAuthorizedForSite($user, $message->siteId)) {
				continue;
			}
			$result[] = $user;
		}

		return $result;
	}

	/**
	 * @param list<string> $roleKeys
	 *
	 * @return list<int>
	 */
	private function findUserIdsByRoleKeys(array $roleKeys, int $siteId, ?Site $site): array
	{
		$normalized = array_values(array_unique(array_filter(array_map('trim', $roleKeys), static fn (string $k): bool => '' !== $k)));
		if ([] === $normalized) {
			return [];
		}

		// Filter via indexed SQL on object_properties (`roles`) when table resolver
		// is available to avoid hydrating every User entity in PHP.
		$candidateIds = null;
		if (null !== $this->tableNames) {
			try {
				$propsTable = $this->tableNames->resolve('object_properties');
				$conditions = [];
				$params = [];
				foreach ($normalized as $idx => $roleKey) {
					$paramName = 'rk_'.$idx;
					$conditions[] = "CAST(op.value AS TEXT) LIKE :{$paramName}";
					$params[$paramName] = '%'.$roleKey.'%';
				}
				$rows = $this->connection->fetchFirstColumn(
					sprintf("SELECT DISTINCT op.object_id FROM %s op WHERE op.name = 'roles' AND (%s)", $propsTable, implode(' OR ', $conditions)),
					$params,
				);
				$candidateIds = array_map(static fn (mixed $id): int => (int) $id, $rows);
				if ([] === $candidateIds) {
					return [];
				}
			} catch (\Throwable) {
				$candidateIds = null;
			}
		}

		$candidates = null !== $candidateIds ?
			$this->users->findBy(['id' => $candidateIds]) :
			$this->users->findAll();

		$matchedIds = [];
		foreach ($candidates as $user) {
			$uid = $user->getId();
			if (null === $uid || !$user->isActive()) {
				continue;
			}
			if ($siteId > 0) {
				if (!$this->isUserAuthorizedForSite($user, $siteId)) {
					continue;
				}
				if (null !== $site && null !== $this->siteAccessPolicy) {
					$hasRole = false;
					foreach ($normalized as $roleKey) {
						if ($this->siteAccessPolicy->hasSiteRole($user, $site, $roleKey)) {
							$hasRole = true;
							break;
						}
					}
					if (!$hasRole) {
						continue;
					}
				} elseif ([] === array_intersect($user->getRoles(), $normalized)) {
					continue;
				}
			} elseif ([] === array_intersect($user->getRoles(), $normalized)) {
				continue;
			}
			$matchedIds[] = (int) $uid;
		}

		return $matchedIds;
	}

	private function isUserAuthorizedForSite(User $user, int $siteId): bool
	{
		if (null !== $this->siteAccessPolicy && $this->siteAccessPolicy->isGlobalAdmin($user)) {
			return true;
		}

		return $user->registeredToSite($siteId);
	}

	private function enqueueDigestItem(
		int $notificationId,
		int $recipientUserId,
		int $siteId,
		string $channel,
		string $cadence,
		\DateTimeImmutable $scheduledFor,
		\DateTimeImmutable $nowUtc,
	): void {
		$sql = <<<'SQL'
				INSERT INTO notification_digest_items (
					notification_id, recipient_user_id, site_id, channel, cadence, scheduled_for, created_at
				) VALUES (
					:notification_id, :recipient_user_id, :site_id, :channel, :cadence, :scheduled_for, :created_at
				)
				ON CONFLICT (notification_id, channel) DO NOTHING
			SQL;
		$this->connection->executeStatement(
			null !== $this->tableNames ? $this->tableNames->qualifySql($sql) : $sql,
			[
				'notification_id' => $notificationId,
				'recipient_user_id' => $recipientUserId,
				'site_id' => $siteId,
				'channel' => $channel,
				'cadence' => $cadence,
				'scheduled_for' => $scheduledFor->format('Y-m-d H:i:sP'),
				'created_at' => $nowUtc->format('Y-m-d H:i:sP'),
			],
		);
	}

	private function sanitizeActionUrl(?string $raw, ?Site $site = null): ?string
	{
		if (null === $raw) {
			return null;
		}
		$trimmed = trim($raw);
		if ('' === $trimmed) {
			return null;
		}
		// Strictly allow safe internal root-relative paths.
		if (UriHelper::isSafeInternalPath($trimmed)) {
			return mb_substr($trimmed, 0, 512);
		}
		// Allow same-site HTTPS URLs matching the site's configured domain only.
		if (null !== $site) {
			$parsed = UriHelper::parseAbsoluteAuthorityUrl($trimmed, ['https'], allowCredentials: false, maxLength: 512);
			if (null !== $parsed) {
				$siteDomain = '';
				foreach ($site->getProperties() as $prop) {
					if (Site::DOMAIN_PROPERTY_KEY === $prop->getName() && !$prop->isSecret() && is_scalar($prop->getValue())) {
						$siteDomain = strtolower(trim((string) $prop->getValue()));
						break;
					}
				}
				if ('' !== $siteDomain && strtolower((string) $parsed->getAsciiHost()) === $siteDomain) {
					return $parsed->toAsciiString();
				}
			}
		}

		return null;
	}
}
