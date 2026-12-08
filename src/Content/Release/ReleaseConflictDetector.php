<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Release;

use iikiti\CMS\Content\Release\Adapter\ReleaseItemAdapterRegistry;
use iikiti\CMS\Content\Release\Adapter\ReleaseItemConflict;
use iikiti\CMS\Entity\Content\ContentReleaseItem;
use iikiti\CMS\Entity\Object\ContentRelease;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\Content\ContentReleaseItemRepository;

/**
 * Evaluates pre-flight readiness, adapter availability, RBAC, and live/draft
 * divergence conflicts across all items in a {@see ContentRelease}.
 */
final readonly class ReleaseConflictDetector
{
	public function __construct(
		private ContentReleaseItemRepository $items,
		private ReleaseItemAdapterRegistry $adapters,
	) {
	}

	/**
	 * @return list<ReleaseItemConflict>
	 */
	public function detectForRelease(ContentRelease $release, Site $site, ?User $actor = null, bool $checkPublishPermissions = false): array
	{
		$releaseItems = $this->items->findForRelease((int) $release->getId());

		return $this->detectForItems($releaseItems, $site, $actor, $checkPublishPermissions);
	}

	/**
	 * @param list<ContentReleaseItem> $releaseItems
	 *
	 * @return list<ReleaseItemConflict>
	 */
	public function detectForItems(array $releaseItems, Site $site, ?User $actor = null, bool $checkPublishPermissions = false): array
	{
		$conflicts = [];
		foreach ($releaseItems as $item) {
			$adapter = $this->adapters->getByKey($item->getAdapterKey());
			if (null === $adapter || !$adapter->isAvailableForSite($site)) {
				$conflicts[] = new ReleaseItemConflict(
					$item->getId() ?? 0,
					$item->getAdapterKey(),
					$item->getTargetType(),
					$item->getTargetId(),
					ReleaseItemConflict::CODE_ADAPTER_UNAVAILABLE,
					sprintf('Adapter "%s" is not active for this site.', $item->getAdapterKey()),
				);
				continue;
			}

			if ($checkPublishPermissions && null !== $actor) {
				try {
					$adapter->authorizeItem($actor, $site, $item->getTargetType(), $item->getTargetId(), $item->getOperation(), 'publish');
				} catch (\Throwable $e) {
					$conflicts[] = new ReleaseItemConflict(
						$item->getId() ?? 0,
						$item->getAdapterKey(),
						$item->getTargetType(),
						$item->getTargetId(),
						ReleaseItemConflict::CODE_VALIDATION_FAILED,
						$e->getMessage(),
					);
					continue;
				}
			}

			$conflict = $adapter->detectConflict($site, $item);
			if (null !== $conflict) {
				$conflicts[] = $conflict;
			}
		}

		return $conflicts;
	}

	/**
	 * @param list<ReleaseItemConflict> $conflicts
	 *
	 * @return list<ReleaseItemConflict>
	 */
	public function blockingOnly(array $conflicts): array
	{
		return array_values(array_filter($conflicts, static fn (ReleaseItemConflict $c): bool => $c->blocking));
	}
}
