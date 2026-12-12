<?php

declare(strict_types=1);

namespace iikiti\Extension\Forms\SchemaEvolution;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use iikiti\CMS\Audit\AuditRecorder;
use iikiti\CMS\Content\SchemaEvolution\FieldMigrationOperation;
use iikiti\CMS\Content\SchemaEvolution\Reference\SchemaReferenceRewriterInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Security\PermissionChecker;
use iikiti\Extension\Forms\Entity\FormDefinition;
use iikiti\Extension\Forms\Service\FormRevisionService;

/**
 * Discovers and optionally rewrites `FormDefinition::$objectMappings` targeting
 * `ct_<slug>` when a ContentTypeDefinition field is renamed.
 */
final readonly class FormObjectMappingReferenceProvider implements SchemaReferenceRewriterInterface
{
	public const MAX_REFERENCES = 200;

	public function __construct(
		private Connection $connection,
		private EntityManagerInterface $entityManager,
		private DatabaseTableNameResolver $tableNames,
		private PermissionChecker $permissionChecker,
		private ?AuditRecorder $auditRecorder = null,
		private ?FormRevisionService $formRevisionService = null,
	) {
	}

	#[\Override]
	public function getKey(): string
	{
		return 'forms_object_mappings';
	}

	#[\Override]
	public function findReferences(ContentTypeDefinition $ct, array $affectedFields = []): array
	{
		$logicalType = $ct->getLogicalObjectType();
		$ctSiteId = (int) $ct->getSiteId();
		$needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $logicalType).'%';
		$siteClause = $ctSiteId > 0 ? ' AND site_id = :siteId' : '';
		$params = ['needle' => $needle];
		if ($ctSiteId > 0) {
			$params['siteId'] = $ctSiteId;
		}

		try {
			$table = $this->tableNames->resolve('form_definitions');
			$rows = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT id, site_id, slug, title, object_mappings
					 FROM %s
					 WHERE object_mappings::text LIKE :needle ESCAPE '\\'%s
					 ORDER BY id ASC
					 LIMIT %d",
					$table,
					$siteClause,
					self::MAX_REFERENCES + 1,
				),
				$params,
			);
		} catch (\Throwable) {
			return ['references' => [], 'truncated' => false, 'fieldReferenceCounts' => []];
		}

		$affectedSet = array_fill_keys($affectedFields, true);
		$references = [];
		$fieldReferenceCounts = [];
		$truncated = false;

		foreach ($rows as $row) {
			if (count($references) >= self::MAX_REFERENCES) {
				$truncated = true;
				break;
			}
			$mappings = is_string($row['object_mappings']) ? json_decode($row['object_mappings'], true) : $row['object_mappings'];
			if (!is_array($mappings)) {
				continue;
			}
			$fields = [];
			$matched = false;
			foreach ($mappings as $mapping) {
				if (!is_array($mapping) || strtolower((string) ($mapping['targetType'] ?? '')) !== $logicalType) {
					continue;
				}
				$matched = true;
				if (is_array($mapping['fieldMap'] ?? null)) {
					foreach ($mapping['fieldMap'] as $targetProp) {
						if (is_string($targetProp) && '' !== trim($targetProp)) {
							$fields[trim($targetProp)] = true;
						}
					}
				}
				if (is_string($mapping['upsertMatchProperty'] ?? null) && '' !== trim($mapping['upsertMatchProperty'])) {
					$fields[trim($mapping['upsertMatchProperty'])] = true;
				}
			}
			if (!$matched) {
				continue;
			}

			$fieldList = array_keys($fields);
			foreach ($fieldList as $f) {
				if ([] === $affectedSet || isset($affectedSet[$f])) {
					$fieldReferenceCounts[$f] = ($fieldReferenceCounts[$f] ?? 0) + 1;
				}
			}

			$references[] = [
				'contextType' => 'form',
				'contextId' => (int) $row['id'],
				'siteId' => (int) $row['site_id'],
				'slug' => (string) $row['slug'],
				'title' => (string) $row['title'],
				'fields' => $fieldList,
			];
		}

		return [
			'references' => $references,
			'truncated' => $truncated,
			'fieldReferenceCounts' => $fieldReferenceCounts,
		];
	}

	#[\Override]
	public function rewriteReferences(ContentTypeDefinition $ct, array $operations, string $mode, ?User $actor, int $runId): array
	{
		if (self::MODE_NONE === $mode) {
			return ['rewritten' => 0, 'skipped' => 0, 'details' => []];
		}

		$renames = [];
		foreach ($operations as $op) {
			if (FieldMigrationOperation::TYPE_RENAME === $op->type && null !== $op->to) {
				$renames[$op->field] = $op->to;
			}
		}
		if ([] === $renames) {
			return ['rewritten' => 0, 'skipped' => 0, 'details' => []];
		}

		$found = $this->findReferences($ct, array_keys($renames));
		$logicalType = $ct->getLogicalObjectType();
		$rewritten = 0;
		$skipped = 0;
		$details = [];

		foreach ($found['references'] as $ref) {
			$formId = (int) $ref['contextId'];
			$status = $this->connection->transactional(function () use ($formId, $actor, $mode, $logicalType, $renames, $runId): array {
				$form = $this->entityManager->find(FormDefinition::class, $formId, LockMode::PESSIMISTIC_WRITE);
				if (!$form instanceof FormDefinition) {
					return ['status' => 'skipped', 'reason' => 'not_found'];
				}
				if (null !== $actor && !$this->permissionChecker->canAccess($actor, 'FormDefinition', 'write', $form)) {
					return ['status' => 'skipped', 'reason' => 'unauthorized'];
				}
				if (self::MODE_DRAFT_ONLY === $mode && 'published' === strtolower($form->getStatus())) {
					return ['status' => 'skipped', 'reason' => 'published_form_in_draft_only_mode'];
				}

				$mappings = $form->getObjectMappings();
				$changed = false;
				foreach ($mappings as $idx => $mapping) {
					if (strtolower((string) ($mapping['targetType'] ?? '')) !== $logicalType) {
						continue;
					}
					if (is_array($mapping['fieldMap'] ?? null)) {
						foreach ($mapping['fieldMap'] as $src => $targetProp) {
							if (is_string($targetProp) && isset($renames[$targetProp])) {
								$mappings[$idx]['fieldMap'][$src] = $renames[$targetProp];
								$changed = true;
							}
						}
					}
					if (is_string($mapping['upsertMatchProperty'] ?? null) && isset($renames[$mapping['upsertMatchProperty']])) {
						$mappings[$idx]['upsertMatchProperty'] = $renames[$mapping['upsertMatchProperty']];
						$changed = true;
					}
				}

				if (!$changed) {
					return ['status' => 'unchanged'];
				}

				$form->setObjectMappings($mappings);
				$form->incrementVersion();
				$form->touch();
				$this->formRevisionService?->record(
					$form,
					'replace',
					$actor,
					new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
					sprintf('Auto-rewritten by schema migration #%d', $runId),
					['schema_migration_run_id' => $runId],
				);
				$this->entityManager->flush();

				return [
					'status' => 'rewritten',
					'slug' => $form->getSlug(),
					'siteId' => $form->getSiteId(),
					'version' => $form->getVersion(),
				];
			});

			if ('skipped' === $status['status']) {
				++$skipped;
				$details[] = ['contextType' => 'form', 'contextId' => $formId, 'skipped' => true, 'reason' => $status['reason']];
				continue;
			}
			if ('rewritten' !== $status['status']) {
				continue;
			}

			$this->auditRecorder?->record(
				summary: sprintf('Auto-rewrote Form "%s" objectMappings for schema migration #%d.', $status['slug'], $runId),
				action: 'updated',
				objectType: 'FormDefinition',
				objectId: $formId,
				details: ['schemaMigrationRunId' => $runId, 'renamedFields' => array_keys($renames)],
				siteId: $status['siteId'],
				actorType: null !== $actor ? 'user' : 'system',
			);

			++$rewritten;
			$details[] = ['contextType' => 'form', 'contextId' => $formId, 'version' => $status['version']];
		}

		return [
			'rewritten' => $rewritten,
			'skipped' => $skipped,
			'details' => $details,
		];
	}
}
