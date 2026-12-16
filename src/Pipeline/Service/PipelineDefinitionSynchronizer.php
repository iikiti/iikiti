<?php

declare(strict_types=1);

namespace iikiti\CMS\Pipeline\Service;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Pipeline\Contract\PipelineDefinitionProviderInterface;
use iikiti\CMS\Repository\Pipeline\PipelineRepository;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final readonly class PipelineDefinitionSynchronizer
{
	/**
	 * @param iterable<PipelineDefinitionProviderInterface> $providers
	 */
	public function __construct(
		#[AutowireIterator('iikiti.pipeline.definition_provider')]
		private iterable $providers,
		private EntityManagerInterface $entityManager,
		private PipelineRepository $pipelineRepository,
		private PipelineManager $pipelineManager,
	) {
	}

	/**
	 * Idempotently syncs core and plugin built-in pipeline definitions into the database.
	 */
	public function sync(int $siteId = 0): int
	{
		$synced = 0;

		foreach ($this->providers as $provider) {
			foreach ($provider->getDefinitions() as $def) {
				$existing = $this->pipelineRepository->findOneBySiteAndDefinitionKey($siteId, $def->definitionKey);
				if (null !== $existing) {
					continue;
				}

				$pipeline = (new Pipeline(
					siteId: $siteId,
					slug: $def->slug,
					name: $def->name,
					category: $def->category,
					executionMode: $def->executionMode->value,
					ownerType: $def->ownerType,
					ownerPlugin: $def->ownerPlugin,
				))
					->setDescription($def->description)
					->setDefinitionKey($def->definitionKey)
					->setEnabled($def->enabledByDefault)
					->setDeletable($def->lockPolicy->deletable)
					->setEditable($def->lockPolicy->editable)
					->setDisableable($def->lockPolicy->disableable)
					->setDuplicatable($def->lockPolicy->duplicatable);

				$this->entityManager->persist($pipeline);
				$this->entityManager->flush();

				$compilation = $this->pipelineManager->saveDraft($pipeline, $def->graph, null, $def->policyKey);
				if ($compilation->valid) {
					$this->pipelineManager->publishDraft($pipeline);
					++$synced;
				}
			}
		}

		return $synced;
	}
}
