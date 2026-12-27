<?php

declare(strict_types=1);

namespace iikiti\CMS\Backup;

/**
 * Grandfather-Father-Son (GFS) retention selector and grace-period garbage
 * collection planner for content-addressed backup blobs.
 */
final class BackupRetentionPlanner
{
	/**
	 * Returns snapshot IDs to delete under GFS retention.
	 *
	 * @param list<array{id: string, createdAt: \DateTimeImmutable}> $snapshots
	 *
	 * @return list<string>
	 */
	public function selectPrunableSnapshots(
		array $snapshots,
		int $keepDaily = 7,
		int $keepWeekly = 4,
		int $keepMonthly = 12,
	): array {
		usort($snapshots, static fn (array $a, array $b): int => $b['createdAt'] <=> $a['createdAt']);

		$dailyKept = [];
		$weeklyKept = [];
		$monthlyKept = [];
		$keep = [];

		foreach ($snapshots as $snap) {
			$dt = $snap['createdAt']->setTimezone(new \DateTimeZone('UTC'));
			$day = $dt->format('Y-m-d');
			$week = $dt->format('o-W');
			$month = $dt->format('Y-m');

			$shouldKeep = false;
			if (!isset($dailyKept[$day]) && count($dailyKept) < $keepDaily) {
				$dailyKept[$day] = true;
				$shouldKeep = true;
			}
			if (!isset($weeklyKept[$week]) && count($weeklyKept) < $keepWeekly) {
				$weeklyKept[$week] = true;
				$shouldKeep = true;
			}
			if (!isset($monthlyKept[$month]) && count($monthlyKept) < $keepMonthly) {
				$monthlyKept[$month] = true;
				$shouldKeep = true;
			}
			if ($shouldKeep) {
				$keep[$snap['id']] = true;
			}
		}

		$prune = [];
		foreach ($snapshots as $snap) {
			if (!isset($keep[$snap['id']])) {
				$prune[] = $snap['id'];
			}
		}

		return $prune;
	}

	/**
	 * Returns blobs eligible for DR-side deletion: unreferenced by all retained
	 * snapshots AND older than the grace period (default 7 days) so production's
	 * dedupe cache cannot point at a deleted blob.
	 *
	 * @param array<string, \DateTimeImmutable> $allBlobs      blobId => lastSeenAt
	 * @param list<string>                      $referencedIds
	 *
	 * @return list<string>
	 */
	public function selectGarbageCollectibleBlobs(
		array $allBlobs,
		array $referencedIds,
		int $graceDays = 7,
		?\DateTimeImmutable $now = null,
	): array {
		$refSet = array_fill_keys($referencedIds, true);
		$cutoff = ($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->modify(sprintf('-%d days', max(0, $graceDays)));

		$delete = [];
		foreach ($allBlobs as $blobId => $lastSeen) {
			if (!isset($refSet[$blobId]) && $lastSeen <= $cutoff) {
				$delete[] = $blobId;
			}
		}
		sort($delete, SORT_STRING);

		return $delete;
	}
}
