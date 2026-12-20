<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\Reference;

use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Content\Reference\ExtractedReference;
use iikiti\CMS\Content\Reference\ReferenceContributorInterface;
use iikiti\CMS\Content\Reference\ReferenceContributorRegistry;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Url\UriHelper;
use iikiti\Extension\Forms\Entity\FormDefinition;

/**
 * Extracts confirmation redirect targets and content-type object mappings from
 * `FormDefinition` and DBAL-backed `form_confirmations`.
 */
final class FormReferenceContributor implements ReferenceContributorInterface
{
	public function __construct(
		private readonly EntityManagerInterface $entityManager,
		private readonly DatabaseTableNameResolver $tableResolver,
		private readonly ReferenceContributorRegistry $registry,
	) {
	}

	public function getKey(): string
	{
		return 'plugin_forms';
	}

	public function getPluginSlug(): string
	{
		return 'iikiti-forms';
	}

	public function getSupportedSourceTypes(): array
	{
		return ['form'];
	}

	public function getSourceEntityClasses(): array
	{
		return [FormDefinition::class];
	}

	public function resolveEntitySource(object $entity): ?array
	{
		if (!$entity instanceof FormDefinition || null === $entity->getId()) {
			return null;
		}

		return [
			'sourceType' => 'form',
			'sourceId' => (string) $entity->getId(),
			'siteId' => $entity->getSiteId(),
		];
	}

	public function extractReferences(string $sourceType, string $sourceId, int $siteId, ?object $entity = null): array
	{
		if (!$entity instanceof FormDefinition) {
			$entity = $this->entityManager->find(FormDefinition::class, (int) $sourceId);
		}
		if (!$entity instanceof FormDefinition || null === $entity->getId()) {
			return [];
		}

		$edges = [];
		$formId = $entity->getId();

		// Legacy confirmation_config.redirectUrl
		$conf = $entity->getConfirmationConfig();
		if ('redirect' === ($conf['mode'] ?? null) && is_string($conf['redirectUrl'] ?? null)) {
			$edge = $this->buildRedirectEdge($conf['redirectUrl'], $siteId, 'confirmation_config.redirectUrl');
			if (null !== $edge) {
				$edges[] = $edge;
			}
		}

		// DBAL-managed form_confirmations rows
		$conn = $this->entityManager->getConnection();
		$confirmationsTable = $this->tableResolver->resolve('form_confirmations');
		if (in_array($conn->fetchOne('SELECT to_regclass(:t) IS NOT NULL', ['t' => $confirmationsTable]), [true, 1, '1', 't', 'true'], true)) {
			$rows = $conn->fetchAllAssociative(
				"SELECT id, mode, redirect_url FROM {$confirmationsTable} WHERE form_id = :formId",
				['formId' => $formId],
			);
			foreach ($rows as $row) {
				if ('redirect' === ($row['mode'] ?? null) && is_string($row['redirect_url'] ?? null)) {
					$edge = $this->buildRedirectEdge($row['redirect_url'], $siteId, sprintf('confirmations[%d].redirectUrl', (int) $row['id']));
					if (null !== $edge) {
						$edges[] = $edge;
					}
				}
			}
		}

		// Object mappings targeting custom content types
		$mappings = $entity->getObjectMappings();
		foreach ($mappings as $idx => $mapping) {
			$targetType = is_string($mapping['targetType'] ?? null) ? trim($mapping['targetType']) : '';
			if ('' !== $targetType && str_starts_with(strtolower($targetType), 'ct_')) {
				$ctSlug = substr($targetType, 3);
				$ref = $this->registry->resolveByKey('content_type', $ctSlug, $siteId);
				$edges[] = new ExtractedReference(
					targetType: 'content_type',
					targetId: null !== $ref ? $ref->id : $ctSlug,
					relationType: 'form_mapping',
					fieldPath: sprintf('object_mappings[%d].targetType', $idx),
					isBroken: null === $ref,
					brokenReason: null === $ref ? 'target_not_found' : null,
					targetKey: $ctSlug,
				);
			}
		}

		return $edges;
	}

	public function iterateSourceIds(?int $siteId = null): iterable
	{
		$conn = $this->entityManager->getConnection();
		$table = $this->tableResolver->resolve('form_definitions');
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
					'sourceType' => 'form',
					'sourceId' => (string) $lastId,
					'siteId' => (int) $row['site_id'],
				];
			}
		}
	}

	private function buildRedirectEdge(string $rawUrl, int $siteId, string $fieldPath): ?ExtractedReference
	{
		$trimmed = trim($rawUrl);
		if ('' === $trimmed || !str_starts_with($trimmed, '/')) {
			return null;
		}
		$path = UriHelper::extractPath($trimmed);
		if (null === $path || '' === $path || '/' === $path) {
			return null;
		}
		$targetKey = ltrim($path, '/');

		$ref = $this->registry->resolveInternalPath($targetKey, $siteId);
		if (null !== $ref) {
			return new ExtractedReference(
				targetType: $ref->type,
				targetId: $ref->id,
				relationType: 'form_redirect',
				fieldPath: $fieldPath,
				targetKey: $targetKey,
			);
		}

		return new ExtractedReference(
			targetType: 'internal_path',
			targetId: $targetKey,
			relationType: 'form_redirect',
			fieldPath: $fieldPath,
			isBroken: true,
			brokenReason: 'target_not_found',
			targetKey: $targetKey,
		);
	}
}
