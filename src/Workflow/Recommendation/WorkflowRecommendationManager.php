<?php

declare(strict_types=1);

namespace iikiti\CMS\Workflow\Recommendation;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Entity\Content\WorkflowRecommendationState;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Content\WorkflowRecommendationStateRepository;
use iikiti\CMS\Workflow\Definition\WorkflowDefinitionManager;
use iikiti\CMS\Workflow\Policy\WorkflowAccessPolicy;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class WorkflowRecommendationManager
{
	/** @param iterable<WorkflowRecommendationProviderInterface> $providers */
	public function __construct(
		private EntityManagerInterface $entityManager,
		private WorkflowGraphPatcher $patcher,
		private WorkflowDefinitionManager $definitions,
		private WorkflowRecommendationStateRepository $states,
		private WorkflowAccessPolicy $accessPolicy,
		#[AutowireIterator('workflow.recommendation_provider')]
		private iterable $providers = [],
		private ?PluginActivationChecker $activationChecker = null,
		private ?AuditRecorder $auditRecorder = null,
	) {
	}

	/** @return list<array<string,mixed>> */
	public function listForSite(User $actor, ?Site $site): array
	{
		if (null === $site && !$this->accessPolicy->isGlobalAdmin($actor)) {
			throw new AccessDeniedHttpException('A site context is required.');
		}
		if (null !== $site && !$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('You cannot view workflow recommendations for this site.');
		}

		$siteId = (int) ($site?->getId() ?? 0);
		$defs = null !== $site
			? $this->entityManager->getRepository(WorkflowDefinition::class)->findAssignedToSite($site)
			: $this->entityManager->getRepository(WorkflowDefinition::class)->findBy([], ['name' => 'ASC']);

		$context = new WorkflowRecommendationContext($site, $defs);
		$results = [];

		foreach ($this->providers as $provider) {
			$slug = $provider->getPluginSlug();
			if (null !== $site && null !== $this->activationChecker && !$this->activationChecker->isActiveForSite($slug, $site)) {
				continue;
			}
			foreach ($provider->getRecommendations($context) as $rec) {
				$state = $this->states->findOneBy([
					'siteId' => $siteId,
					'definition' => null !== $rec->targetDefinitionId ? $this->entityManager->find(WorkflowDefinition::class, $rec->targetDefinitionId) : null,
					'pluginSlug' => $slug,
					'recommendationKey' => $rec->key,
				]);
				if ($state instanceof WorkflowRecommendationState) {
					continue;
				}

				$diff = [];
				if (null !== $rec->targetDefinitionId && [] !== $rec->operations) {
					$def = $this->entityManager->find(WorkflowDefinition::class, $rec->targetDefinitionId);
					$ver = $def instanceof WorkflowDefinition
						? $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy(['definition' => $def, 'version' => $def->getCurrentVersion()])
						: null;
					if ($ver instanceof WorkflowDefinitionVersion) {
						try {
							$diff = $this->patcher->previewPatch($ver->getGraph(), $rec->operations)['diff'];
						} catch (\Throwable) {
							continue;
						}
					}
				}

				$results[] = [
					'pluginSlug' => $slug,
					'key' => $rec->key,
					'title' => $rec->title,
					'description' => $rec->description,
					'rationale' => $rec->rationale,
					'severity' => $rec->severity,
					'targetDefinitionId' => $rec->targetDefinitionId,
					'objectType' => $rec->objectType,
					'diff' => $diff,
				];
			}
		}

		return $results;
	}

	/** @return array<string,mixed> */
	public function apply(User $actor, Site $site, string $pluginSlug, string $key, bool $forkIfShared = false): array
	{
		if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('You cannot apply workflow recommendations for this site.');
		}

		$rec = $this->resolveRecommendation($site, $pluginSlug, $key);
		if (null === $rec->targetDefinitionId) {
			throw new \InvalidArgumentException('Policy-only recommendations must be applied via policy settings.');
		}
		$definition = $this->entityManager->find(WorkflowDefinition::class, $rec->targetDefinitionId);
		if (!$definition instanceof WorkflowDefinition) {
			throw new NotFoundHttpException('Target workflow definition not found.');
		}
		$version = $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
			'definition' => $definition,
			'version' => $definition->getCurrentVersion(),
		]);
		if (!$version instanceof WorkflowDefinitionVersion) {
			throw new NotFoundHttpException('Target workflow definition version not found.');
		}

		$patched = $this->patcher->previewPatch($version->getGraph(), $rec->operations);

		$canDirectEdit = $this->accessPolicy->canManageDefinition($actor, $definition, $site);
		if ($canDirectEdit && !$forkIfShared) {
			$newVersion = $this->definitions->updateDefinition($actor, $definition, $site, $definition->getName(), $patched['graph']);
			$resultingDef = $definition;
			$appliedVer = $newVersion->getVersion();
		} else {
			$forkKey = $definition->getKey().'_'.$site->getId().'_'.substr(hash('sha256', $pluginSlug.':'.$key), 0, 6);
			$resultingDef = $this->definitions->forkToSite($actor, $definition, $version, $site, $forkKey, $definition->getName().' (Custom)');
			$newVersion = $this->definitions->updateDefinition($actor, $resultingDef, $site, $resultingDef->getName(), $patched['graph']);
			$appliedVer = $newVersion->getVersion();
		}

		$state = new WorkflowRecommendationState((int) $site->getId(), $definition, $pluginSlug, $key, 'applied', $appliedVer, $actor->getId());
		$this->entityManager->persist($state);
		$this->entityManager->flush();

		$this->auditRecorder?->record(
			summary: sprintf('Applied workflow recommendation "%s:%s" to "%s"', $pluginSlug, $key, $resultingDef->getKey()),
			action: 'updated_configuration',
			objectType: 'WorkflowDefinition',
			objectId: $resultingDef->getId(),
			details: ['pluginSlug' => $pluginSlug, 'key' => $key, 'version' => $appliedVer],
		);

		return [
			'definitionId' => $resultingDef->getId(),
			'definitionKey' => $resultingDef->getKey(),
			'version' => $appliedVer,
			'diff' => $patched['diff'],
		];
	}

	public function dismiss(User $actor, Site $site, string $pluginSlug, string $key): void
	{
		if (!$this->accessPolicy->isGlobalAdmin($actor) && !$this->accessPolicy->canManageSite($actor, $site)) {
			throw new AccessDeniedHttpException('You cannot dismiss workflow recommendations for this site.');
		}

		$rec = $this->resolveRecommendation($site, $pluginSlug, $key);
		$def = null !== $rec->targetDefinitionId ? $this->entityManager->find(WorkflowDefinition::class, $rec->targetDefinitionId) : null;
		$state = new WorkflowRecommendationState((int) $site->getId(), $def, $pluginSlug, $key, 'dismissed', null, $actor->getId());
		$this->entityManager->persist($state);
		$this->entityManager->flush();
	}

	private function resolveRecommendation(Site $site, string $pluginSlug, string $key): WorkflowRecommendation
	{
		if (null !== $this->activationChecker && !$this->activationChecker->isActiveForSite($pluginSlug, $site)) {
			throw new NotFoundHttpException('Plugin is not active for this site.');
		}
		$defs = $this->entityManager->getRepository(WorkflowDefinition::class)->findAssignedToSite($site);
		$context = new WorkflowRecommendationContext($site, $defs);

		foreach ($this->providers as $provider) {
			if ($provider->getPluginSlug() !== $pluginSlug) {
				continue;
			}
			foreach ($provider->getRecommendations($context) as $rec) {
				if ($rec->key === $key) {
					return $rec;
				}
			}
		}

		throw new NotFoundHttpException('Workflow recommendation not found.');
	}
}
