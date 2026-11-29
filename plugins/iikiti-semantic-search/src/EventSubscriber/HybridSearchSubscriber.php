<?php

declare(strict_types=1);

namespace iikiti\Extension\SemanticSearch\EventSubscriber;

use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Search\Entity\SearchIndex;
use iikiti\CMS\Search\Event\IndexLifecycleEvent;
use iikiti\CMS\Search\Event\SearchEvent;
use iikiti\CMS\Search\Event\SearchEvents;
use iikiti\CMS\Search\Service\SearchParams;
use iikiti\Extension\SemanticSearch\Message\BackfillSearchEmbeddings;
use iikiti\Extension\SemanticSearch\Message\EmbedSearchObject;
use iikiti\Extension\SemanticSearch\Search\HybridPostgreSQLSearchEngine;
use iikiti\Extension\SemanticSearch\Search\HybridSearchExecutor;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfig;
use iikiti\Extension\SemanticSearch\Service\SemanticSearchConfigResolver;
use iikiti\Extension\SemanticSearch\Service\VectorSchemaManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Overlays hybrid RRF search and async embedding synchronization onto existing
 * `postgresql`-engine indexes (including the system-locked `admin` index) when
 * enabled in plugin configuration or index options.
 */
final class HybridSearchSubscriber implements EventSubscriberInterface
{
	public function __construct(
		private readonly HybridSearchExecutor $executor,
		private readonly SemanticSearchConfigResolver $configResolver,
		private readonly PluginActivationChecker $activationChecker,
		private readonly VectorSchemaManager $schemaManager,
		private readonly ?MessageBusInterface $messageBus = null,
	) {
	}

	public static function getSubscribedEvents(): array
	{
		return [
			SearchEvents::SEARCH => 'onSearch',
			SearchEvents::INDEX_REBUILT => 'onIndexRebuilt',
			SearchEvents::INDEX_DROPPED => 'onIndexDropped',
			SearchEvents::OBJECT_REINDEXED => 'onObjectReindexed',
			SearchEvents::OBJECT_REMOVED => 'onObjectRemoved',
		];
	}

	public function onSearch(SearchEvent $event): void
	{
		$index = $event->getIndex();
		if (HybridPostgreSQLSearchEngine::ENGINE_NAME === $index->getEngine()) {
			return;
		}
		if (SearchParams::MODE_LEXICAL === $event->getParams()->mode) {
			return;
		}

		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$this->isHybridEnabledForIndex($index, $config)) {
			return;
		}

		$result = $this->executor->search($index, $event->getParams(), $event->getQuery());
		$event->setResult($result, markHandled: true);
	}

	public function onIndexRebuilt(IndexLifecycleEvent $event): void
	{
		$index = $event->getIndex();
		if (HybridPostgreSQLSearchEngine::ENGINE_NAME === $index->getEngine()) {
			return;
		}

		$config = $this->resolveActiveHybridConfig($index);
		if (null === $config || null === $this->messageBus) {
			return;
		}
		if (!$this->schemaManager->probeCapability()->schemaReady) {
			return;
		}

		$this->messageBus->dispatch(new BackfillSearchEmbeddings($index->getSlug()));
	}

	public function onIndexDropped(IndexLifecycleEvent $event): void
	{
		$index = $event->getIndex();
		if (HybridPostgreSQLSearchEngine::ENGINE_NAME === $index->getEngine()) {
			return;
		}

		$this->schemaManager->deleteIndexEmbeddings($index->getSlug());
	}

	public function onObjectReindexed(IndexLifecycleEvent $event): void
	{
		$index = $event->getIndex();
		$object = $event->getObject();
		if (null === $object || HybridPostgreSQLSearchEngine::ENGINE_NAME === $index->getEngine()) {
			return;
		}

		$config = $this->resolveActiveHybridConfig($index);
		if (null === $config || null === $this->messageBus) {
			return;
		}
		if (!$this->schemaManager->probeCapability()->schemaReady) {
			return;
		}

		$objectId = $event->getObjectId();
		$objectType = $event->getObjectType();
		if (null !== $objectId && null !== $objectType && '' !== $objectType) {
			$this->messageBus->dispatch(new EmbedSearchObject($index->getSlug(), $objectType, $objectId));
		}
	}

	public function onObjectRemoved(IndexLifecycleEvent $event): void
	{
		$index = $event->getIndex();
		if (HybridPostgreSQLSearchEngine::ENGINE_NAME === $index->getEngine()) {
			return;
		}

		$objectId = $event->getObjectId();
		$objectType = $event->getObjectType();
		if (null !== $objectId && null !== $objectType && '' !== $objectType) {
			$this->schemaManager->deleteObjectEmbeddings($index->getSlug(), $objectType, $objectId);
		}
	}

	private function resolveActiveHybridConfig(SearchIndex $index): ?SemanticSearchConfig
	{
		$application = $this->configResolver->resolveApplication();
		if (!$this->activationChecker->isActiveForApplication(SemanticSearchConfig::PLUGIN_SLUG, $application)) {
			return null;
		}

		$config = $this->configResolver->resolveForApplication($application);
		if (!$config->isConfigured() || !$this->isHybridEnabledForIndex($index, $config)) {
			return null;
		}

		return $config;
	}

	private function isHybridEnabledForIndex(SearchIndex $index, SemanticSearchConfig $config): bool
	{
		if (true === $index->getOption('hybrid_enabled', false)) {
			return true;
		}

		return in_array(strtolower($index->getSlug()), $config->hybridIndexSlugs, true);
	}
}
