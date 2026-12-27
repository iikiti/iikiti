<?php

declare(strict_types=1);

namespace iikiti\Extension\Directory\EventSubscriber;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\PostPersistEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PreRemoveEventArgs;
use Doctrine\ORM\Events;
use iikiti\CMS\Entity\Object\CustomContentEntry;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Pipeline\Runtime\AsyncPipelineDispatcher;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Object\SiteRepository;
use iikiti\Extension\Directory\DirectoryBundle;
use iikiti\Extension\Directory\Repository\DirectoryDefinitionRepository;
use iikiti\Extension\Directory\Service\DirectoryIndexSynchronizer;

/**
 * Keeps `directory_entry_index` synchronized on CustomContentEntry lifecycle events
 * and dispatches `directory.entry_published` when an entry transitions to published.
 */
#[AsDoctrineListener(event: Events::postPersist)]
#[AsDoctrineListener(event: Events::postUpdate)]
#[AsDoctrineListener(event: Events::preRemove)]
final readonly class DirectoryEntryLifecycleSubscriber
{
	public function __construct(
		private DirectoryIndexSynchronizer $synchronizer,
		private DirectoryDefinitionRepository $directories,
		private PluginActivationChecker $activationChecker,
		private SiteRepository $sites,
		private ?AsyncPipelineDispatcher $pipelineDispatcher = null,
	) {
	}

	public function postPersist(PostPersistEventArgs $args): void
	{
		$entity = $args->getObject();
		if (!$entity instanceof CustomContentEntry) {
			return;
		}
		if (!$this->isTracked($entity)) {
			return;
		}
		$this->synchronizer->syncEntry($entity);
		if (true === $entity->isPublished()) {
			$this->dispatchPublished($entity);
		}
	}

	public function postUpdate(PostUpdateEventArgs $args): void
	{
		$entity = $args->getObject();
		if (!$entity instanceof CustomContentEntry) {
			return;
		}
		if (!$this->isTracked($entity)) {
			return;
		}
		$this->synchronizer->syncEntry($entity);

		$changeSet = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($entity);
		if (isset($changeSet['isPublished']) && true !== $changeSet['isPublished'][0] && true === $changeSet['isPublished'][1]) {
			$this->dispatchPublished($entity);
		}
	}

	public function preRemove(PreRemoveEventArgs $args): void
	{
		$entity = $args->getObject();
		if (!$entity instanceof CustomContentEntry || null === $entity->getId()) {
			return;
		}
		if (!$this->isTracked($entity)) {
			return;
		}
		$this->synchronizer->removeEntry((int) $entity->getId());
	}

	private function isTracked(CustomContentEntry $entry): bool
	{
		$siteId = (int) $entry->getSiteId();
		if ($siteId <= 0) {
			return false;
		}
		$site = $this->sites->find($siteId);
		if (!$site instanceof Site || !$this->activationChecker->isActiveForSite(DirectoryBundle::PLUGIN_SLUG, $site)) {
			return false;
		}

		return null !== $this->directories->findOneBy([
			'siteId' => $siteId,
			'contentTypeSlug' => $entry->getContentTypeSlug(),
			'enabled' => true,
		]);
	}

	private function dispatchPublished(CustomContentEntry $entry): void
	{
		$this->pipelineDispatcher?->dispatch((int) $entry->getSiteId(), 'directory.entry_published', [
			'siteId' => (int) $entry->getSiteId(),
			'entryId' => (int) $entry->getId(),
			'contentTypeSlug' => $entry->getContentTypeSlug(),
			'title' => $entry->getTitle(),
		]);
	}
}
