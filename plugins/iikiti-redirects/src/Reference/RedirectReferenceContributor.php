<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Redirects\Entity\RedirectRule;

final class RedirectReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly ReferenceContributorRegistry $registry,
	) {
	}

	public function getKey(): string
	{
		return 'plugin_redirects';
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-redirects';
	}

	public function getSupportedSourceTypes(): array
	{
		return ['redirect'];
	}

	public function getSourceEntityClasses(): array
	{
		return [RedirectRule::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof RedirectRule || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'redirect',
			'sourceId' => (string) $entity->getId(),
			'siteId' => $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof RedirectRule) {
			$entity = $this->entityManager->find(RedirectRule::class, (int) $sourceId);
		}
		if (!$entity instanceof RedirectRule || null === $entity->getId()) {
			return [];
		}

		$edges = [];
		$sourcePageId = $entity->getSourcePageId();
		if (null !== $sourcePageId && $sourcePageId > 0) {
			$edges[] = new ExtractedReference(
				targetType: 'page',
				targetId: (string) $sourcePageId,
				relationType: 'redirect_source',
				fieldPath: 'source_page_id',
				targetKey: $entity->getSourcePattern(),
			);
		}

		$targetUrl = $entity->getTargetUrl();
		if (null !== $targetUrl && '' !== trim($targetUrl) && str_starts_with(trim($targetUrl), '/')) {
			$path = UriHelper::extractPath(trim($targetUrl));
			if (null !== $path && '' !== $path && '/' !== $path) {
				$targetKey = ltrim($path, '/');
				$ref = $this->registry->resolveInternalPath($targetKey, $siteId);
				if (null !== $ref) {
					$edges[] = new ExtractedReference(
						targetType: $ref->type,
						targetId: $ref->id,
						relationType: 'redirect_target',
						fieldPath: 'target_url',
						targetKey: $targetKey,
					);
				} else {
					$edges[] = new ExtractedReference(
						targetType: 'internal_path',
						targetId: $targetKey,
						relationType: 'redirect_target',
						fieldPath: 'target_url',
						isBroken: true,
						brokenReason: 'target_not_found',
						targetKey: $targetKey,
					);
				}
			}
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('redirect_rules');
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
					'sourceType' => 'redirect',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}
}
