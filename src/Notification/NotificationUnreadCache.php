<?php

declare(strict_types=1);

namespace iikiti\CMS\Notification;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Shared-pool per-user unread revision tracker backing `ETag` / `304` polling
 * on `GET /api/admin/notifications/unread-count`.
 */
final readonly class NotificationUnreadCache
{
	public function __construct(
		#[Autowire(service: 'cache.app')]
		private CacheItemPoolInterface $cachePool,
	) {
	}

	public function getRevision(int $userId): int
	{
		if ($userId < 1) {
			return 0;
		}
		$item = $this->cachePool->getItem($this->key($userId));
		if (!$item->isHit()) {
			return 0;
		}
		$val = $item->get();

		return is_int($val) && $val >= 0 ? $val : 0;
	}

	public function bump(int $userId): int
	{
		if ($userId < 1) {
			return 0;
		}
		$item = $this->cachePool->getItem($this->key($userId));
		$current = $item->isHit() && is_int($item->get()) ? $item->get() : 0;
		$next = $current + 1;
		$item->set($next);
		$item->expiresAfter(86400 * 30);
		$this->cachePool->save($item);

		return $next;
	}

	/**
	 * @param list<int> $userIds
	 */
	public function bumpMany(array $userIds): void
	{
		foreach (array_unique($userIds) as $userId) {
			$this->bump($userId);
		}
	}

	private function key(int $userId): string
	{
		return 'notif_unread_rev_'.$userId;
	}
}
