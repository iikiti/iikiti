<?php

declare(strict_types=1);

namespace iikiti\Extension\Redirects\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;

final class RedirectEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-redirects';
	}

	public function getSupportedTypes(): array
	{
		return ['redirect'];
	}

	public function resolveBatch(string $type, array $ids, ?int $siteId = null): array
	{
		$numericIds = [];
		foreach ($ids as $id) {
			if (ctype_digit($id)) {
				$numericIds[] = (int) $id;
			}
		}
		if ([] === $numericIds) {
			return [];
		}

		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('redirect_rules');
		$where = ['id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}
		$rows = $conn->fetchAllAssociative(
			"SELECT id, site_id, source_pattern, target_url, enabled FROM {$table} WHERE ".implode(' AND ', $where),
			$params,
			$paramTypes,
		);

		$result = [];
		foreach ($rows as $row) {
			$id = (string) (int) $row['id'];
			$enabled = (bool) $row['enabled'];
			$target = is_string($row['target_url'] ?? null) ? $row['target_url'] : '';
			$result[$id] = new EntityRef(
				type: 'redirect',
				id: $id,
				siteId: (int) $row['site_id'],
				label: sprintf('%s → %s', (string) $row['source_pattern'], '' !== $target ? $target : 'controller'),
				path: (string) $row['source_pattern'],
				status: $enabled ? 'active' : 'disabled',
				isLive: $enabled,
				exists: true,
				adminUrl: "#/redirects?id={$id}",
			);
		}

		return $result;
	}

	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('redirect_rules');
		$row = $conn->fetchAssociative(
			"SELECT id, site_id, source_pattern, target_url, enabled FROM {$table} WHERE site_id = :siteId AND source_pattern = :pattern LIMIT 1",
			['siteId' => $siteId, 'pattern' => $key],
		);
		if (false === $row) {
			return null;
		}

		$id = (string) (int) $row['id'];
		$enabled = (bool) $row['enabled'];
		$target = is_string($row['target_url'] ?? null) ? $row['target_url'] : '';

		return new EntityRef(
			type: 'redirect',
			id: $id,
			siteId: (int) $row['site_id'],
			label: sprintf('%s → %s', (string) $row['source_pattern'], '' !== $target ? $target : 'controller'),
			path: (string) $row['source_pattern'],
			status: $enabled ? 'active' : 'disabled',
			isLive: $enabled,
			exists: true,
			adminUrl: "#/redirects?id={$id}",
		);
	}
}
