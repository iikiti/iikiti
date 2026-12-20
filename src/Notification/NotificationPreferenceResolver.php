<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use iikiti\CMS\Entity\Notification\UserNotificationPreference;

/**
 * Resolves effective per-user notification cadence using fallback order:
 * `(user, siteId, category)` -> `(user, 0, category)` ->
 * `(user, siteId, '*')` -> `(user, 0, '*')` -> category default.
 */
final readonly class NotificationPreferenceResolver
{
	public function __construct(
		private NotificationCategoryRegistry $categories,
	) {
	}

	/**
	 * @param array<string, UserNotificationPreference> $indexedPrefs Keyed by `userId:siteId:category:channel`
	 *
	 * @return array{cadence: NotificationCadence, digestHourLocal: int, digestDayOfWeek: int}
	 */
	public function resolve(
		int $userId,
		int $siteId,
		string $category,
		string $channel,
		array $indexedPrefs,
	): array {
		$candidates = [
			$this->key($userId, $siteId, $category, $channel),
			$this->key($userId, 0, $category, $channel),
			$this->key($userId, $siteId, '*', $channel),
			$this->key($userId, 0, '*', $channel),
		];

		foreach ($candidates as $candidate) {
			if (isset($indexedPrefs[$candidate])) {
				$pref = $indexedPrefs[$candidate];

				return [
					'cadence' => $pref->getCadence(),
					'digestHourLocal' => $pref->getDigestHourLocal(),
					'digestDayOfWeek' => $pref->getDigestDayOfWeek(),
				];
			}
		}

		$default = $this->categories->get($category)?->defaultCadenceForChannel($channel) ??
			('in_app' === $channel ? NotificationCadence::Instant : NotificationCadence::Off);

		return [
			'cadence' => $default,
			'digestHourLocal' => 9,
			'digestDayOfWeek' => 1,
		];
	}

	/**
	 * @param list<UserNotificationPreference> $prefs
	 *
	 * @return array<string, UserNotificationPreference>
	 */
	public function indexPreferences(array $prefs): array
	{
		$indexed = [];
		foreach ($prefs as $pref) {
			$indexed[$this->key($pref->getUserId(), $pref->getSiteId(), $pref->getCategory(), $pref->getChannel())] = $pref;
		}

		return $indexed;
	}

	private function key(int $userId, int $siteId, string $category, string $channel): string
	{
		return $userId.':'.$siteId.':'.$category.':'.$channel;
	}
}
