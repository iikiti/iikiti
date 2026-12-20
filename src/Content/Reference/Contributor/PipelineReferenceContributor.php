<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference\Contributor;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityReferenceTypeAliases;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Pipeline\Pipeline;
use iikiti\CMS\Entity\Pipeline\PipelineBinding;
use iikiti\CMS\Entity\Pipeline\PipelineVersion;

/**
 * Extracts context links and graph node entity references from Visual Pipelines,
 * bindings, and published/draft pipeline versions.
 */
final class PipelineReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getKey(): string
	{
		return 'core_pipeline';
	}

	public function getPluginSlug(): ?string
	{
		return null;
	}

	public function getSupportedSourceTypes(): array
	{
		return ['pipeline'];
	}

	public function getSourceEntityClasses(): array
	{
		return [Pipeline::class, PipelineBinding::class, PipelineVersion::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if ($entity instanceof Pipeline && null !== $entity->getId()) {
			return [
				'sourceType' => 'pipeline',
				'sourceId' => (string) $entity->getId(),
				'siteId' => $entity->getSiteId(),
			];
		}

		if ($entity instanceof PipelineBinding) {
			$pipelineId = $entity->getPipeline()->getId();
			if (null === $pipelineId) {
				return null;
			}

			return [
				'sourceType' => 'pipeline',
				'sourceId' => (string) $pipelineId,
				'siteId' => $entity->getSiteId(),
			];
		}

		if ($entity instanceof PipelineVersion) {
			$pipeline = $entity->getPipeline();
			$pipelineId = $pipeline->getId();
			if (null === $pipelineId) {
				return null;
			}

			return [
				'sourceType' => 'pipeline',
				'sourceId' => (string) $pipelineId,
				'siteId' => $pipeline->getSiteId(),
			];
		}

		return null;
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		$pipelineId = (int) $sourceId;
		if ($pipelineId <= 0) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$pipelinesTable = $this->tableResolver->resolve('pipelines');
		$bindingsTable = $this->tableResolver->resolve('pipeline_bindings');
		$versionsTable = $this->tableResolver->resolve('pipeline_versions');

		$pipeline = $conn->fetchAssociative(
			"SELECT id, site_id, context_type, context_id, current_version_id, draft_version_id FROM {$pipelinesTable} WHERE id = :id",
			['id' => $pipelineId],
		);
		if (false === $pipeline) {
			return [];
		}

		$edges = [];
		$ctxType = is_string($pipeline['context_type'] ?? null) ? trim($pipeline['context_type']) : '';
		$ctxId = is_string($pipeline['context_id'] ?? null) ? trim($pipeline['context_id']) : '';
		if ('' !== $ctxType && '' !== $ctxId) {
			$edges[] = new ExtractedReference(
				targetType: EntityReferenceTypeAliases::normalize($ctxType),
				targetId: $ctxId,
				relationType: 'pipeline_context',
				fieldPath: 'pipeline.context',
			);
		}

		$bindings = $conn->fetchAllAssociative(
			"SELECT id, context_type, context_id FROM {$bindingsTable} WHERE pipeline_id = :pid",
			['pid' => $pipelineId],
		);
		foreach ($bindings as $binding) {
			$bType = is_string($binding['context_type'] ?? null) ? trim($binding['context_type']) : '';
			$bId = is_string($binding['context_id'] ?? null) ? trim($binding['context_id']) : '';
			if ('' !== $bType && '' !== $bId) {
				$edges[] = new ExtractedReference(
					targetType: EntityReferenceTypeAliases::normalize($bType),
					targetId: $bId,
					relationType: 'pipeline_context',
					fieldPath: sprintf('bindings[%d].context', (int) $binding['id']),
				);
			}
		}

		foreach (['current_version_id' => false, 'draft_version_id' => true] as $col => $isDraft) {
			$versionId = $pipeline[$col] ?? null;
			if (null === $versionId || (int) $versionId <= 0) {
				continue;
			}
			$rawGraph = $conn->fetchOne(
				"SELECT graph_json FROM {$versionsTable} WHERE id = :vid",
				['vid' => (int) $versionId],
			);
			if (!is_string($rawGraph) || '' === $rawGraph) {
				continue;
			}
			$graph = json_decode($rawGraph, true);
			if (!is_array($graph) || !is_array($graph['nodes'] ?? null)) {
				continue;
			}
			foreach ($graph['nodes'] as $node) {
				if (!is_array($node)) {
					continue;
				}
				$nodeId = is_string($node['id'] ?? null) ? $node['id'] : 'node';
				$config = is_array($node['config'] ?? null) ? $node['config'] : [];
				$this->extractNodeConfigRefs($config, sprintf('graph.node[%s].config', $nodeId), $isDraft, $edges);
			}
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('pipelines');
		$lastId = 0;

		while (true) {
			$where = ['id > :lastId'];
			$params = ['lastId' => $lastId];
			if (null !== $siteId) {
				$where[] = 'site_id = :siteId';
				$params['siteId'] = $siteId;
			}

			$rows = $conn->fetchAllAssociative(
				sprintf('SELECT id, site_id FROM %s WHERE %s ORDER BY id ASC LIMIT 100', $table, implode(' AND ', $where)),
				$params,
			);
			if ([] === $rows) {
				break;
			}

			foreach ($rows as $row) {
				$lastId = (int) $row['id'];
				yield [
					'sourceType' => 'pipeline',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}

	/**
	 * @param array<mixed>             $config
	 * @param list<ExtractedReference> $edges
	 */
	private function extractNodeConfigRefs(array $config, string $basePath, bool $isDraft, array &$edges): void
	{
		$keyMap = [
			'form_id' => 'form',
			'formId' => 'form',
			'page_id' => 'page',
			'pageId' => 'page',
			'product_id' => 'product',
			'productId' => 'product',
			'reusable_block_id' => 'reusable_block',
			'menu_id' => 'navigation_menu',
		];

		foreach ($config as $k => $v) {
			$path = sprintf('%s.%s', $basePath, (string) $k);
			if (isset($keyMap[$k]) && is_scalar($v) && '' !== (string) $v) {
				$edges[] = new ExtractedReference($keyMap[$k], (string) $v, 'pipeline_trigger', $path, $isDraft);
			} elseif (('form_slug' === $k || 'formSlug' === $k) && is_string($v) && '' !== trim($v)) {
				$edges[] = new ExtractedReference('form', trim($v), 'pipeline_trigger', $path, $isDraft, targetKey: trim($v));
			} elseif (('content_type' === $k || 'contentType' === $k) && is_string($v) && '' !== trim($v)) {
				$slug = str_starts_with($v, 'ct_') ? substr($v, 3) : $v;
				$edges[] = new ExtractedReference('content_type', $slug, 'pipeline_trigger', $path, $isDraft, targetKey: $slug);
			}
		}
	}
}
