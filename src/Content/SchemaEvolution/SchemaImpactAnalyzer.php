<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\SchemaEvolution\Reference\SchemaReferenceProviderInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Profiler\ProfilerTimer;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Produces a {@see SchemaImpactReport} for a proposed schema change + operations.
 */
final readonly class SchemaImpactAnalyzer
{
	public const CHUNK_SIZE = 500;
	public const MAX_SCANNED_VALUES = 20_000;
	public const TIME_BUDGET_SECONDS = 3.0;
	public const MAX_SAMPLES_PER_CHANGE = 20;

	/**
	 * @param iterable<SchemaReferenceProviderInterface> $referenceProviders
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private SchemaDiffCalculator $diffCalculator,
		private EntryImpactCounter $counter,
		private QueryBlockReferenceScanner $referenceScanner,
		private FieldValueCoercer $coercer,
		private CustomContentEntryValidator $validator,
		private ImpactTokenSigner $tokenSigner,
		private ?ProfilerTimer $profilerTimer = null,
		private ?SchemaEvolutionSettingsResolver $settingsResolver = null,
		#[AutowireIterator('iikiti.content_schema.reference_provider')]
		private iterable $referenceProviders = [],
	) {
	}

	/**
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 */
	public function analyze(
		ContentTypeDefinition $definition,
		array $proposedSchema,
		array $operations,
		int $userId,
		?int $now = null,
		string $rewriteReferences = 'none',
	): SchemaImpactReport {
		$fn = function () use ($definition, $proposedSchema, $operations, $userId, $now, $rewriteReferences): SchemaImpactReport {
			$currentSchema = $definition->getFieldSchema();
			$currentVersion = $definition->getSchemaVersion();
			$knownNames = array_values(array_filter(
				array_map(static fn (array $f): string => (string) ($f['name'] ?? ''), $currentSchema),
				static fn (string $n): bool => '' !== $n,
			));

			$counts = $this->counter->count($definition, $knownNames);
			$gracePeriodDays = $this->settingsResolver?->getDeprecationGracePeriodDays() ?? 0;
			$clockNow = null !== $now ? \DateTimeImmutable::createFromTimestamp($now) : null;
			$changes = $this->diffCalculator->diff(
				$currentSchema,
				$proposedSchema,
				$currentVersion,
				$operations,
				$counts['orphanProperties'],
				$gracePeriodDays,
				$clockNow,
			);

			$affectedFields = array_values(array_unique(array_map(
				static fn (FieldChange $c): string => $c->field,
				$changes,
			)));
			$refScan = $this->referenceScanner->scan($definition, $affectedFields);
			$referencesByProvider = [];
			$mergedFieldRefCounts = $refScan['fieldReferenceCounts'];
			foreach ($this->referenceProviders as $provider) {
				$key = $provider->getKey();
				$res = 'query_blocks' === $key ? $refScan : $provider->findReferences($definition, $affectedFields);
				$referencesByProvider[$key] = $res;
				if ('query_blocks' !== $key) {
					foreach ($res['fieldReferenceCounts'] as $f => $cnt) {
						$mergedFieldRefCounts[$f] = ($mergedFieldRefCounts[$f] ?? 0) + $cnt;
					}
				}
			}

			// Stream stored values for changes that need value-validity checks.
			$scanResult = $this->scanValues($definition, $currentSchema, $proposedSchema, $changes, $operations, $counts['totalEntries']);

			$requiresConfirmation = $this->computeRequiresConfirmation($changes, $counts['totalEntries'], $mergedFieldRefCounts);
			$estimatedAffectedValues = [] === $operations ? 0 : $counts['totalEntries'] * count($operations);

			$token = $this->tokenSigner->sign(
				contentTypeId: (int) $definition->getId(),
				siteScope: (int) $definition->getSiteId(),
				expectedSchemaVersion: $currentVersion,
				normalizedSchema: $proposedSchema,
				operations: $operations,
				userId: $userId,
				now: $now,
				rewriteReferences: $rewriteReferences,
			);

			return new SchemaImpactReport(
				contentTypeId: (int) $definition->getId(),
				slug: $definition->getSlug(),
				currentVersion: $currentVersion,
				nextVersion: $currentVersion + 1,
				changes: $changes,
				totalEntries: $counts['totalEntries'],
				entriesBySite: $counts['entriesBySite'],
				orphanProperties: $counts['orphanProperties'],
				validationFailures: $scanResult['failures'],
				scanComplete: $scanResult['complete'],
				scannedValues: $scanResult['scanned'],
				queryBlockReferences: $refScan['references'],
				referencesTruncated: $refScan['truncated'],
				fieldReferenceCounts: $mergedFieldRefCounts,
				requiresConfirmation: $requiresConfirmation,
				estimatedAffectedValues: $estimatedAffectedValues,
				impactToken: $token,
				referencesByProvider: $referencesByProvider,
			);
		};

		return null !== $this->profilerTimer ? $this->profilerTimer->measure('iikiti.content_schema.impact', $fn, 'content') : $fn();
	}

	/**
	 * @param list<FieldChange>  $changes
	 * @param array<string, int> $fieldRefCounts
	 */
	private function computeRequiresConfirmation(array $changes, int $totalEntries, array $fieldRefCounts): bool
	{
		foreach ($changes as $change) {
			if (($change->details['purgeOrphans'] ?? false) === true && ($change->details['orphanCount'] ?? 0) > 0) {
				return true;
			}
			if (in_array($change->kind, ['rename', 'drop'], true) && ($fieldRefCounts[$change->field] ?? 0) > 0) {
				return true;
			}
			if ($totalEntries > 0 && FieldChange::SEVERITY_SAFE !== $change->severity) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param list<array<string, mixed>>    $currentSchema
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldChange>             $changes
	 * @param list<FieldMigrationOperation> $operations
	 *
	 * @return array{
	 *   failures: array<string, array{failed: int, samples: list<array{entryId: int, title: string, siteId: int, reason: string}>}>,
	 *   complete: bool,
	 *   scanned: int
	 * }
	 */
	private function scanValues(
		ContentTypeDefinition $definition,
		array $currentSchema,
		array $proposedSchema,
		array $changes,
		array $operations,
		int $totalEntries,
	): array {
		if (0 === $totalEntries) {
			return ['failures' => [], 'complete' => true, 'scanned' => 0];
		}

		$scanFields = [];
		foreach ($changes as $c) {
			if (in_array($c->kind, ['coerce', 'require_tightened', 'options_removed', 'pattern_tightened', 'bounds_tightened'], true)) {
				$scanFields[$c->field] = true;
			}
		}
		if ([] === $scanFields) {
			return ['failures' => [], 'complete' => true, 'scanned' => 0];
		}

		$currentByName = [];
		foreach ($currentSchema as $f) {
			$currentByName[(string) $f['name']] = $f;
		}
		$proposedByName = [];
		foreach ($proposedSchema as $f) {
			$proposedByName[(string) $f['name']] = $f;
		}
		$opsByField = [];
		foreach ($operations as $op) {
			$opsByField[$op->field] = $op;
		}

		$objectsTable = $this->resolveObjectsTable();
		$propsTable = $this->tableNames->resolve('object_properties');
		$ctSiteId = (int) $definition->getSiteId();
		$siteClause = $ctSiteId > 0 ? ' AND o.site_id = :siteId' : '';
		$fieldList = array_keys($scanFields);

		$failures = [];
		$scanned = 0;
		$complete = true;
		$lastId = 0;
		$deadline = microtime(true) + self::TIME_BUDGET_SECONDS;

		while (true) {
			if ($scanned >= self::MAX_SCANNED_VALUES || microtime(true) >= $deadline) {
				$complete = false;
				break;
			}

			$params = ['slug' => $definition->getSlug(), 'lastId' => $lastId];
			if ($ctSiteId > 0) {
				$params['siteId'] = $ctSiteId;
			}
			$entries = $this->connection->fetchAllAssociative(
				sprintf(
					"SELECT o.id, o.site_id, o.cce_slug FROM %s o WHERE o.type = 'customcontententry' AND o.cce_content_type_slug = :slug%s AND o.id > :lastId ORDER BY o.id ASC LIMIT %d",
					$objectsTable,
					$siteClause,
					self::CHUNK_SIZE,
				),
				$params,
			);
			if ([] === $entries) {
				break;
			}

			$entryIds = array_map(static fn (array $e): int => (int) $e['id'], $entries);
			$lastId = end($entryIds);

			$placeholders = implode(',', array_fill(0, count($entryIds), '?'));
			$namePlaceholders = implode(',', array_fill(0, count($fieldList) + 1, '?'));
			$propRows = $this->connection->fetchAllAssociative(
				sprintf(
					'SELECT object_id, name, value FROM %s WHERE object_id IN (%s) AND name IN (%s)',
					$propsTable,
					$placeholders,
					$namePlaceholders,
				),
				array_merge($entryIds, ['title'], $fieldList),
			);

			$propsByEntry = [];
			foreach ($propRows as $pr) {
				$oid = (int) $pr['object_id'];
				$decoded = is_string($pr['value']) ? json_decode($pr['value'], true) : $pr['value'];
				$propsByEntry[$oid][(string) $pr['name']] = $decoded;
			}

			// Batch-fetch default_locale for all distinct site_ids in this chunk.
			$distinctSites = array_values(array_unique(array_map(static fn (array $e): int => (int) $e['site_id'], $entries)));
			$localesBySite = $this->loadDefaultLocales($distinctSites);

			// Collect reference IDs for batch validation per (field, type, siteId).
			$refCheckBatches = [];

			foreach ($entries as $entry) {
				$oid = (int) $entry['id'];
				$sid = (int) $entry['site_id'];
				$defaultLocale = $localesBySite[$sid] ?? 'en';
				$title = is_string($propsByEntry[$oid]['title'] ?? null) ? $propsByEntry[$oid]['title'] : (is_string($entry['cce_slug'] ?? null) && '' !== $entry['cce_slug'] ? $entry['cce_slug'] : '#'.$oid);

				foreach ($fieldList as $fieldName) {
					++$scanned;
					$val = $propsByEntry[$oid][$fieldName] ?? null;
					$curField = $currentByName[$fieldName] ?? null;
					$newField = $proposedByName[$fieldName] ?? null;
					if (null === $newField) {
						continue;
					}

					$op = $opsByField[$fieldName] ?? null;
					if (null !== $op && FieldMigrationOperation::TYPE_COERCE === $op->type && null !== $curField) {
						$coerced = $this->coercer->coerce($curField, $newField, $val, $defaultLocale, $op->valueMap);
						if (!$coerced['ok']) {
							$this->recordFailure($failures, $fieldName, $oid, $title, $sid, $coerced['reason'] ?? 'Coercion failed.');
							continue;
						}
						$val = $coerced['value'];
					}

					try {
						$validated = $this->validator->validateFieldValue($newField, $val, $sid, null, skipReferenceDbCheck: true);
						$newType = (string) ($newField['type'] ?? 'text');
						if (in_array($newType, ['media', 'relation', 'taxonomy'], true) && null !== $validated) {
							$ids = is_array($validated) ? $validated : [$validated];
							foreach ($ids as $refId) {
								if (is_int($refId)) {
									$refCheckBatches[$fieldName][$newType][$sid][$refId][] = ['entryId' => $oid, 'title' => $title];
								}
							}
						}
					} catch (\InvalidArgumentException $e) {
						$this->recordFailure($failures, $fieldName, $oid, $title, $sid, $e->getMessage());
					}
				}
			}

			// Batch-validate collected reference IDs per (field, type).
			foreach ($refCheckBatches as $fieldName => $byType) {
				foreach ($byType as $type => $bySite) {
					$idsBySite = [];
					foreach ($bySite as $sid => $idMap) {
						$idsBySite[$sid] = array_keys($idMap);
					}
					$missingBySite = $this->validator->assertReferenceIdsInSites($type, $idsBySite);
					foreach ($missingBySite as $sid => $missingIds) {
						foreach ($missingIds as $missingId) {
							foreach ($bySite[$sid][$missingId] ?? [] as $entryInfo) {
								$this->recordFailure($failures, $fieldName, $entryInfo['entryId'], $entryInfo['title'], $sid, sprintf('Referenced %s ID %d does not exist in site %d.', $type, $missingId, $sid));
							}
						}
					}
				}
			}
		}

		return ['failures' => $failures, 'complete' => $complete, 'scanned' => $scanned];
	}

	/**
	 * @param array<string, array{failed: int, samples: list<array{entryId: int, title: string, siteId: int, reason: string}>}> $failures
	 */
	private function recordFailure(array &$failures, string $fieldName, int $entryId, string $title, int $siteId, string $reason): void
	{
		if (!isset($failures[$fieldName])) {
			$failures[$fieldName] = ['failed' => 0, 'samples' => []];
		}
		++$failures[$fieldName]['failed'];
		if (count($failures[$fieldName]['samples']) < self::MAX_SAMPLES_PER_CHANGE) {
			$failures[$fieldName]['samples'][] = [
				'entryId' => $entryId,
				'title' => $title,
				'siteId' => $siteId,
				'reason' => $reason,
			];
		}
	}

	/**
	 * @param list<int> $siteIds
	 *
	 * @return array<int, string>
	 */
	private function loadDefaultLocales(array $siteIds): array
	{
		$positive = array_values(array_filter($siteIds, static fn (int $id): bool => $id > 0));
		if ([] === $positive) {
			return [];
		}
		try {
			$propsTable = $this->tableNames->resolve('object_properties');
			$placeholders = implode(',', array_fill(0, count($positive), '?'));
			$rows = $this->connection->fetchAllAssociative(
				sprintf("SELECT object_id, value FROM %s WHERE object_id IN (%s) AND name = 'default_locale'", $propsTable, $placeholders),
				$positive,
			);
			$out = [];
			foreach ($rows as $r) {
				$decoded = is_string($r['value']) ? json_decode($r['value'], true) : $r['value'];
				if (is_string($decoded) && '' !== trim($decoded)) {
					$out[(int) $r['object_id']] = trim($decoded);
				}
			}

			return $out;
		} catch (\Throwable) {
			return [];
		}
	}

	private function resolveObjectsTable(): string
	{
		try {
			$table = $this->tableNames->resolve('objects');
			$this->connection->fetchOne(sprintf('SELECT 1 FROM %s LIMIT 0', $table));

			return $table;
		} catch (\Throwable) {
			return $this->tableNames->resolve('object_lookup');
		}
	}
}
