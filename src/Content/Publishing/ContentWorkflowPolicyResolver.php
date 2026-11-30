<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Publishing;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Content\ContentPublishingState;
use iikiti\CMS\Entity\Content\ContentWorkflowPolicy;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Plugin\PluginActivationChecker;
use iikiti\CMS\Repository\Content\ContentWorkflowPolicyRepository;

/**
 * Resolves the effective editorial workflow definition and allowed options for
 * a `(siteId, objectType, objectId)` tuple.
 *
 * Precedence:
 * 1. Per-object `content_publishing_states.workflow_definition_id` (if allowed)
 * 2. Site + object_type policy
 * 3. Site + '*' wildcard policy
 * 4. Global (site 0) + object_type policy
 * 5. Active plugin `defaultWorkflowKey` for `objectType`
 * 6. Global (site 0) + '*' fallback policy (`content_publishing`)
 */
final readonly class ContentWorkflowPolicyResolver
{
	public function __construct(
		private EntityManagerInterface $entityManager,
		private ContentWorkflowPolicyRepository $policies,
		private ContentPublishingTypeRegistry $types,
		private ?PluginActivationChecker $activationChecker = null,
	) {
	}

	/**
	 * @return array{
	 *   defaultDefinition: WorkflowDefinition,
	 *   activeDefinition: WorkflowDefinition,
	 *   allowedDefinitions: list<WorkflowDefinition>,
	 *   allowEditorSelection: bool,
	 *   source: string
	 * }
	 */
	public function resolve(int $siteId, string $objectType, ?ContentPublishingState $state = null): array
	{
		$normalizedType = $this->types->normalizeTypeAlias($objectType);
		$site = $siteId > 0 ? $this->entityManager->find(Site::class, $siteId) : null;

		$policy = null;
		$source = 'global_default';
		foreach ([
			[$siteId, $normalizedType, 'site_type'],
			[$siteId, '*', 'site_wildcard'],
			[0, $normalizedType, 'global_type'],
		] as [$candidateSite, $candidateType, $candidateSource]) {
			if (0 === $candidateSite && 0 === $siteId && '*' === $candidateType) {
				continue;
			}
			$found = $this->policies->findOneBySiteAndType($candidateSite, $candidateType);
			if ($found instanceof ContentWorkflowPolicy) {
				$policy = $found;
				$source = $candidateSource;
				break;
			}
		}

		$globalFallback = $this->policies->findOneBySiteAndType(0, '*');
		if (null === $policy) {
			$policy = $globalFallback;
		}
		if (!$policy instanceof ContentWorkflowPolicy) {
			throw new \LogicException('Global default content_workflow_policies row (site_id=0, object_type=*) is missing.');
		}

		$defaultDef = $policy->getDefaultWorkflowDefinition();
		if (!$this->isUsableForSite($defaultDef, $site)) {
			$defaultDef = $globalFallback?->getDefaultWorkflowDefinition() ?? $defaultDef;
		}

		// Plugin defaultWorkflowKey applies when no explicit site/type/global-type policy overrode it.
		if ('global_default' === $source) {
			$typeDef = $this->types->get($normalizedType);
			if (null !== $typeDef && null !== $typeDef->defaultWorkflowKey) {
				$pluginDef = $this->findDefinitionByKey($typeDef->defaultWorkflowKey, $site);
				if ($pluginDef instanceof WorkflowDefinition) {
					$defaultDef = $pluginDef;
					$source = 'plugin_type_default';
				}
			}
		}

		$allowedIds = $policy->getAllowedWorkflowDefinitionIds();
		$allowed = [];
		$seen = [];
		foreach (array_merge([(int) $defaultDef->getId()], $allowedIds) as $id) {
			if ($id < 1 || isset($seen[$id])) {
				continue;
			}
			$def = $this->entityManager->find(WorkflowDefinition::class, $id);
			if ($def instanceof WorkflowDefinition && $this->isUsableForSite($def, $site)) {
				$allowed[] = $def;
				$seen[$id] = true;
			}
		}

		// Also include plugin recommendedAllowedWorkflowKeys if active for site.
		$typeDef = $this->types->get($normalizedType);
		if (null !== $typeDef) {
			foreach ($typeDef->recommendedAllowedWorkflowKeys as $recKey) {
				$recDef = $this->findDefinitionByKey($recKey, $site);
				if ($recDef instanceof WorkflowDefinition && !isset($seen[(int) $recDef->getId()])) {
					$allowed[] = $recDef;
					$seen[(int) $recDef->getId()] = true;
				}
			}
		}

		$activeDef = $defaultDef;
		$selectedDef = $state?->getWorkflowDefinition();
		if ($selectedDef instanceof WorkflowDefinition && isset($seen[(int) $selectedDef->getId()])) {
			$activeDef = $selectedDef;
		}

		return [
			'defaultDefinition' => $defaultDef,
			'activeDefinition' => $activeDef,
			'allowedDefinitions' => $allowed,
			'allowEditorSelection' => $policy->isAllowEditorSelection(),
			'source' => $source,
		];
	}

	public function isDefinitionAllowedForTarget(WorkflowDefinition $definition, int $siteId, string $objectType, ?ContentPublishingState $state = null): bool
	{
		$resolved = $this->resolve($siteId, $objectType, $state);
		foreach ($resolved['allowedDefinitions'] as $allowed) {
			if ((int) $allowed->getId() === (int) $definition->getId()) {
				return true;
			}
		}

		return false;
	}

	public function isUsableForSite(WorkflowDefinition $definition, ?Site $site): bool
	{
		if (!$definition->isEnabled() || $definition->isArchived()) {
			return false;
		}

		$version = $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
			'definition' => $definition,
			'version' => $definition->getCurrentVersion(),
		]);
		if (!$version instanceof WorkflowDefinitionVersion || true !== ($version->getGraph()['metadata']['contentPublishing'] ?? false)) {
			return false;
		}

		if ('plugin' === $definition->getOwnerType()) {
			if (null === $site) {
				return false;
			}
			$active = $this->activationChecker?->isActiveForSite($definition->getOwnerKey(), $site) ??
				$site->getConfiguration()->isPluginActive($definition->getOwnerKey());
			if (!$active) {
				return false;
			}
		}

		if (null !== $site && 'core' !== $definition->getOwnerType() && !$definition->hasSite($site)) {
			return false;
		}
		if (null !== $site && 'site' === $definition->getOwnerType() && $definition->getOwnerKey() !== (string) $site->getId()) {
			return false;
		}

		return true;
	}

	private function findDefinitionByKey(string $key, ?Site $site): ?WorkflowDefinition
	{
		$repo = $this->entityManager->getRepository(WorkflowDefinition::class);
		if (str_contains($key, ':')) {
			[$ownerKey, $workflowKey] = explode(':', $key, 2);
			$def = $repo->findOneBy(['ownerKey' => $ownerKey, 'key' => $workflowKey]);
		} else {
			$def = $repo->findOneBy(['key' => $key]);
		}

		return ($def instanceof WorkflowDefinition && $this->isUsableForSite($def, $site)) ? $def : null;
	}
}
