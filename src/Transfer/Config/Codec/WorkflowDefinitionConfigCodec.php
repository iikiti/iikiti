<?php

declare(strict_types=1);

namespace iikiti\CMS\Transfer\Config\Codec;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Workflow\WorkflowDefinition;
use iikiti\CMS\Entity\Workflow\WorkflowDefinitionVersion;
use iikiti\CMS\Transfer\Config\ApplyContext;
use iikiti\CMS\Transfer\Config\CanonicalSerializer;
use iikiti\CMS\Transfer\Config\ConfigCodecInterface;
use iikiti\CMS\Transfer\Config\ConfigItem;
use iikiti\CMS\Transfer\Config\ConfigRef;
use iikiti\CMS\Transfer\Config\ConfigScope;
use iikiti\CMS\Transfer\Config\SecretSanitizer;

/**
 * Exports/applies `core` and `site`-owned WorkflowDefinitions (plugin-owned
 * definitions are already code-synced via `WorkflowDefinitionSynchronizer`).
 */
final class WorkflowDefinitionConfigCodec implements ConfigCodecInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
	) {
	}

	public function getType(): string
	{
		return 'workflow_definition';
	}

	public function getScope(): ConfigScope
	{
		return ConfigScope::GLOBAL;
	}

	public function isGitOpsEligible(): bool
	{
		return true;
	}

	public function list(?Site $site = null): iterable
	{
		$all = $this->entityManager->getRepository(WorkflowDefinition::class)->findAll();

		return array_values(array_filter(
			$all,
			static fn (WorkflowDefinition $def): bool => in_array($def->getOwnerType(), ['core', 'site'], true),
		));
	}

	public function normalize(object $item): ConfigItem
	{
		if (!$item instanceof WorkflowDefinition) {
			throw new \InvalidArgumentException(sprintf('Expected WorkflowDefinition, got %s.', $item::class));
		}

		$key = sprintf('%s/%s/%s', $item->getOwnerType(), $item->getOwnerKey(), $item->getKey());
		$activeVersion = $this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
			'definition' => $item,
			'version' => $item->getCurrentVersion(),
		]);

		$payload = [
			'definition' => $activeVersion instanceof WorkflowDefinitionVersion ? $activeVersion->getDefinition() : [],
			'key' => $item->getKey(),
			'name' => $item->getName(),
			'ownerKey' => $item->getOwnerKey(),
			'ownerType' => $item->getOwnerType(),
		];
		SecretSanitizer::assertNoRawSecrets($payload);

		return ConfigItem::fromPayload(
			type: $this->getType(),
			key: $key,
			displayKey: $item->getKey(),
			siteKey: ConfigRef::GLOBAL_SITE_KEY,
			payload: $payload,
		);
	}

	public function findAndNormalize(ConfigRef $ref): ?ConfigItem
	{
		$parts = explode('/', $ref->key, 3);
		if (3 !== count($parts)) {
			return null;
		}
		$existing = $this->entityManager->getRepository(WorkflowDefinition::class)->findOneBy([
			'ownerType' => $parts[0],
			'ownerKey' => $parts[1],
			'key' => $parts[2],
		]);

		return $existing instanceof WorkflowDefinition ? $this->normalize($existing) : null;
	}

	public function dependencies(ConfigItem $item): array
	{
		return [];
	}

	public function validate(ConfigItem $item): array
	{
		$violations = [];
		$parts = explode('/', $item->key, 3);
		if (3 !== count($parts) || !in_array($parts[0], ['core', 'site'], true)) {
			$violations[] = sprintf('Workflow key "%s" must be "<core|site>/<owner_key>/<workflow_key>".', $item->key);
		}
		try {
			SecretSanitizer::assertNoRawSecrets($item->payload);
		} catch (\LogicException $e) {
			$violations[] = $e->getMessage();
		}

		return $violations;
	}

	public function apply(ConfigItem $item, ApplyContext $context): void
	{
		if ($context->dryRun) {
			return;
		}
		$parts = explode('/', $item->key, 3);
		if (3 !== count($parts)) {
			throw new \InvalidArgumentException(sprintf('Invalid workflow key "%s".', $item->key));
		}
		[$ownerType, $ownerKey, $workflowKey] = $parts;
		$name = is_string($item->payload['name'] ?? null) ? $item->payload['name'] : $workflowKey;
		$repo = $this->entityManager->getRepository(WorkflowDefinition::class);
		$existing = $repo->findOneBy([
			'ownerType' => $ownerType,
			'ownerKey' => $ownerKey,
			'key' => $workflowKey,
		]);

		if ($existing instanceof WorkflowDefinition) {
			$definition = $existing;
			$definition->setName($name);
		} else {
			$definition = new WorkflowDefinition($workflowKey, $name, $ownerType, $ownerKey);
		}

		$this->entityManager->persist($definition);
		$this->entityManager->flush();

		$graph = is_array($item->payload['definition'] ?? null) ? $item->payload['definition'] : [];
		if ([] !== $graph) {
			$sourceHash = CanonicalSerializer::hash($graph);
			$currentVer = $definition->getCurrentVersion();
			$activeVersion = $currentVer > 0 ?
				$this->entityManager->getRepository(WorkflowDefinitionVersion::class)->findOneBy([
					'definition' => $definition,
					'version' => $currentVer,
				]) :
				null;

			if (!$activeVersion instanceof WorkflowDefinitionVersion || $activeVersion->getSourceHash() !== $sourceHash) {
				$nextVersion = $existing instanceof WorkflowDefinition ? $definition->advanceVersion() : $definition->getCurrentVersion();
				$versionEntity = new WorkflowDefinitionVersion($definition, $nextVersion, $graph, null, $sourceHash);
				$this->entityManager->persist($versionEntity);
				$this->entityManager->persist($definition);
				$this->entityManager->flush();
			}
		}
	}

	public function delete(ConfigRef $ref, ApplyContext $context): void
	{
		if ($context->dryRun || !$context->allowDelete) {
			return;
		}
		$parts = explode('/', $ref->key, 3);
		if (3 !== count($parts)) {
			return;
		}
		$existing = $this->entityManager->getRepository(WorkflowDefinition::class)->findOneBy([
			'ownerType' => $parts[0],
			'ownerKey' => $parts[1],
			'key' => $parts[2],
		]);
		if ($existing instanceof WorkflowDefinition) {
			$this->entityManager->remove($existing);
			$this->entityManager->flush();
		}
	}

	public function getJsonSchema(): array
	{
		return [
			'$schema' => 'https://json-schema.org/draft/2020-12/schema',
			'type' => 'object',
			'required' => ['type', 'key', 'displayKey', 'siteKey', 'payload'],
			'properties' => [
				'type' => ['const' => $this->getType()],
				'key' => ['type' => 'string'],
				'displayKey' => ['type' => 'string'],
				'siteKey' => ['const' => ConfigRef::GLOBAL_SITE_KEY],
				'payload' => ['type' => 'object'],
			],
		];
	}
}
