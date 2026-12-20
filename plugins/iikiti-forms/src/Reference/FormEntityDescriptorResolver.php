<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Reference;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\EntityDescriptorResolverInterface;
use iikiti\CMS\Content\Reference\EntityRef;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\Extension\Forms\Entity\FormDefinition;

final class FormEntityDescriptorResolver implements EntityDescriptorResolverInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
	) {
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	public function getSupportedTypes(): array
	{
		return ['form'];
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
		$table = $this->tableResolver->resolve('form_definitions');
		$where = ['id IN (:ids)'];
		$params = ['ids' => array_values(array_unique($numericIds))];
		$paramTypes = ['ids' => ArrayParameterType::INTEGER];
		if (null !== $siteId) {
			$where[] = 'site_id = :siteId';
			$params['siteId'] = $siteId;
			$paramTypes['siteId'] = ParameterType::INTEGER;
		}
		$rows = $conn->fetchAllAssociative(
			"SELECT id, site_id, slug, title, status FROM {$table} WHERE ".implode(' AND ', $where),
			$params,
			$paramTypes,
		);

		$result = [];
		foreach ($rows as $row) {
			$id = (string) (int) $row['id'];
			$status = (string) $row['status'];
			$result[$id] = new EntityRef(
				type: 'form',
				id: $id,
				siteId: (int) $row['site_id'],
				label: (string) $row['title'],
				slug: (string) $row['slug'],
				status: $status,
				isLive: FormDefinition::STATUS_ACTIVE === $status,
				exists: true,
				adminUrl: "#/forms?id={$id}",
			);
		}

		return $result;
	}

	public function resolveByKey(string $type, string $key, int $siteId): ?EntityRef
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('form_definitions');
		$row = $conn->fetchAssociative(
			"SELECT id, site_id, slug, title, status FROM {$table} WHERE site_id = :siteId AND slug = :slug LIMIT 1",
			['siteId' => $siteId, 'slug' => $key],
		);
		if (false === $row) {
			return null;
		}

		$id = (string) (int) $row['id'];
		$status = (string) $row['status'];

		return new EntityRef(
			type: 'form',
			id: $id,
			siteId: (int) $row['site_id'],
			label: (string) $row['title'],
			slug: (string) $row['slug'],
			status: $status,
			isLive: FormDefinition::STATUS_ACTIVE === $status,
			exists: true,
			adminUrl: "#/forms?id={$id}",
		);
	}
}
