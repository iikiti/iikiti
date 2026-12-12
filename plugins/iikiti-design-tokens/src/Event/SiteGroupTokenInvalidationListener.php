<?php

declare(strict_types=1);

namespace iikiti\Extension\DesignTokens\Event;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\Object\SiteGroup;
use iikiti\CMS\Entity\ObjectProperty;
use iikiti\CMS\Service\DatabaseCacheManager;
use iikiti\Extension\DesignTokens\Entity\DesignTokenSet;
use iikiti\Extension\DesignTokens\Repository\DesignTokenSetRepository;
use iikiti\Extension\DesignTokens\Service\DesignTokenManager;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Watches SiteGroup `site_ids` ObjectProperty mutations and SiteGroup removals
 * so adding or removing a Site from a SiteGroup with an active DesignTokenSet
 * recompiles and invalidates every affected site's CSS and edge cache.
 */
#[AsDoctrineListener(event: Events::onFlush)]
#[AsDoctrineListener(event: Events::postFlush)]
#[AsDoctrineListener(event: Events::preRemove)]
final class SiteGroupTokenInvalidationListener implements ResetInterface
{
	/** @var array<int, array<int, true>> groupId => [siteId => true] */
	private array $pendingGroupSites = [];

	private bool $isFlushing = false;

	public function __construct(
		private readonly DesignTokenSetRepository $tokenSets,
		private readonly DesignTokenManager $manager,
		private readonly DatabaseCacheManager $cacheManager,
	) {
	}

	public function onFlush(OnFlushEventArgs $args): void
	{
		$uow = $args->getObjectManager()->getUnitOfWork();

		foreach ($uow->getScheduledEntityInsertions() as $entity) {
			if ($entity instanceof ObjectProperty && SiteGroup::SITE_IDS_KEY === $entity->getName()) {
				$owner = $entity->getObject();
				if ($owner instanceof SiteGroup) {
					$this->recordSites((int) ($owner->getId() ?? 0), $this->extractIds($entity->getValue()));
				}
			}
		}

		foreach ($uow->getScheduledEntityUpdates() as $entity) {
			if ($entity instanceof ObjectProperty && SiteGroup::SITE_IDS_KEY === $entity->getName()) {
				$owner = $entity->getObject();
				if ($owner instanceof SiteGroup) {
					$changeSet = $uow->getEntityChangeSet($entity);
					$oldIds = isset($changeSet['value'][0]) ? $this->extractIds($changeSet['value'][0]) : [];
					$newIds = isset($changeSet['value'][1]) ? $this->extractIds($changeSet['value'][1]) : $this->extractIds($entity->getValue());
					$this->recordSites((int) ($owner->getId() ?? 0), array_merge($oldIds, $newIds));
				}
			}
		}

		foreach ($uow->getScheduledEntityDeletions() as $entity) {
			if ($entity instanceof ObjectProperty && SiteGroup::SITE_IDS_KEY === $entity->getName()) {
				$owner = $entity->getObject();
				if ($owner instanceof SiteGroup) {
					$this->recordSites((int) ($owner->getId() ?? 0), $this->extractIds($entity->getValue()));
				}
			}
		}
	}

	public function preRemove(PreRemoveEventArgs $args): void
	{
		$entity = $args->getObject();
		if ($entity instanceof SiteGroup) {
			$this->recordSites((int) ($entity->getId() ?? 0), $this->extractIds($entity->getSiteIds()));
		}
	}

	public function postFlush(PostFlushEventArgs $args): void
	{
		if ($this->isFlushing || [] === $this->pendingGroupSites) {
			return;
		}

		// Snapshot and clear pending state before triggering side effects.
		$pending = $this->pendingGroupSites;
		$this->pendingGroupSites = [];
		$this->isFlushing = true;

		try {
			$affectedSiteIds = [];
			foreach ($pending as $groupId => $siteMap) {
				if ($groupId <= 0) {
					continue;
				}
				$set = $this->tokenSets->findByScope(DesignTokenSet::SCOPE_SITE_GROUP, $groupId);
				if ($set instanceof DesignTokenSet && $set->isActive()) {
					foreach (array_keys($siteMap) as $siteId) {
						$affectedSiteIds[$siteId] = true;
					}
				}
			}

			if ([] !== $affectedSiteIds) {
				$this->cacheManager->invalidate(SiteGroup::class);
				$this->manager->recompileSiteIds(array_keys($affectedSiteIds));
			}
		} finally {
			$this->isFlushing = false;
		}
	}

	#[\Override]
	public function reset(): void
	{
		$this->pendingGroupSites = [];
		$this->isFlushing = false;
	}

	/**
	 * @param list<int> $siteIds
	 */
	private function recordSites(int $groupId, array $siteIds): void
	{
		if ($groupId <= 0 || [] === $siteIds) {
			return;
		}
		foreach ($siteIds as $id) {
			if ($id > 0) {
				$this->pendingGroupSites[$groupId][$id] = true;
			}
		}
	}

	/**
	 * @return list<int>
	 */
	private function extractIds(mixed $raw): array
	{
		if (!is_array($raw)) {
			return [];
		}

		$ids = [];
		foreach ($raw as $val) {
			if (is_numeric($val) && (int) $val > 0) {
				$ids[] = (int) $val;
			}
		}

		return $ids;
	}
}
