<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

use Doctrine\DBAL\Connection;
use iikiti\CMS\Content\SchemaEvolution\Reference\SchemaReferenceProviderInterface;
use iikiti\CMS\Doctrine\DatabaseTableNameResolver;
use iikiti\CMS\Entity\Object\ContentTypeDefinition;
use iikiti\CMS\Web\CustomContent\CustomContentEntryValidator;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Read-only Schema Drift & Health Checker: scans live entries and registered
 * reference providers against the current stored `field_schema` without mutating.
 */
final readonly class SchemaDriftChecker
{
	public const CHUNK_SIZE = 500;
	public const MAX_SCANNED_VALUES = 20_000;
	public const MAX_SAMPLES = 20;

	/**
	 * @param iterable<SchemaReferenceProviderInterface> $referenceProviders
	 */
	public function __construct(
		private Connection $connection,
		private DatabaseTableNameResolver $tableNames,
		private EntryImpactCounter $counter,
		private CustomContentEntryValidator $validator,
		private SchemaEvolutionSettingsResolver $settingsResolver,
		#[AutowireIterator('iikiti.content_schema.reference_provider')]
		private iterable $referenceProviders = [],
	) {
	}

	/**
	 * @return array<string, mixed>
	 */
	public function check(ContentTypeDefinition $ct, ?\DateTimeImmutable $now = null): array
	{
		$schema = $ct->getFieldSchema();
		$clockNow = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$graceDays = $this->settingsResolver->getDeprecationGracePeriodDays();

		$knownNames = [];
		$activeFields = [];
		$deprecatedFields = [];
		foreach ($schema as $f) {
			$name = (string) ($f['name'] ?? '');
			if ('' === $name) {
				continue;
			}
			$knownNames[] = $name;
			if ((bool) ($f['deprecated'] ?? false)) {
				$deprecatedFields[$name] = $f;
			} else {
				$activeFields[$name] = $f;
			}
		}

		$counts = $this->counter->count($ct, $knownNames);

		// Deprecated fields with data + grace period readiness.
		$deprecatedStatus = [];
		foreach ($deprecatedFields as $name => $field) {
			$nonEmpty = $counts['fieldCounts'][$name]['nonEmpty'] ?? 0;
			$readyToDrop = true;
			$eligibleAt = null;
			if ($graceDays > 0) {
				$depAtRaw = is_string($field['deprecatedAt'] ?? null) ? $field['deprecatedAt'] : null;
				if (null === $depAtRaw || '' === $depAtRaw) {
					$readyToDrop = false;
				} else {
					try {
						$elig = new \DateTimeImmutable($depAtRaw)->modify(sprintf('+%d days', $graceDays));
						$eligibleAt = $elig->format(\DateTimeInterface::ATOM);
						$readyToDrop = $clockNow >= $elig;
					} catch (\Throwable) {
						$readyToDrop = false;
					}
				}
			}
			$deprecatedStatus[$name] = [
				'entriesWithData' => $nonEmpty,
				'deprecatedInVersion' => $field['deprecatedInVersion'] ?? null,
				'deprecatedAt' => $field['deprecatedAt'] ?? null,
				'eligibleAt' => $eligibleAt,
				'readyToDrop' => $readyToDrop,
			];
		}

		// Scan live entries against active fields (bounded).
		$invalidValues = [];
		$scanned = 0;
		$scanComplete = true;
		if ($counts['totalEntries'] > 0 && [] !== $activeFields) {
			$objectsTable = $this->resolveObjectsTable();
			$propsTable = $this->tableNames->resolve('object_properties');
			$ctSiteId = (int) $ct->getSiteId();
			$siteClause = $ctSiteId > 0 ? ' AND o.site_id = :siteId' : '';
			$fieldList = array_keys($activeFields);
			$lastId = 0;

			while (true) {
				if ($scanned >= self::MAX_SCANNED_VALUES) {
					$scanComplete = false;
					break;
				}
				$params = ['slug' => $ct->getSlug(), 'lastId' => $lastId];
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
					sprintf('SELECT object_id, name, value FROM %s WHERE object_id IN (%s) AND name IN (%s)', $propsTable, $placeholders, $namePlaceholders),
					array_merge($entryIds, ['title'], $fieldList),
				);
				$propsByEntry = [];
				foreach ($propRows as $pr) {
					$propsByEntry[(int) $pr['object_id']][(string) $pr['name']] = is_string($pr['value']) ? json_decode($pr['value'], true) : $pr['value'];
				}

				foreach ($entries as $entry) {
					$oid = (int) $entry['id'];
					$sid = (int) $entry['site_id'];
					$title = is_string($propsByEntry[$oid]['title'] ?? null) ? $propsByEntry[$oid]['title'] : (is_string($entry['cce_slug'] ?? null) && '' !== $entry['cce_slug'] ? $entry['cce_slug'] : '#'.$oid);

					foreach ($activeFields as $fname => $fdef) {
						++$scanned;
						$val = $propsByEntry[$oid][$fname] ?? null;
						try {
							$this->validator->validateFieldValue($fdef, $val, $sid, null, skipReferenceDbCheck: true);
						} catch (\InvalidArgumentException $e) {
							if (!isset($invalidValues[$fname])) {
								$invalidValues[$fname] = ['failed' => 0, 'samples' => []];
							}
							++$invalidValues[$fname]['failed'];
							if (count($invalidValues[$fname]['samples']) < self::MAX_SAMPLES) {
								$invalidValues[$fname]['samples'][] = [
									'entryId' => $oid,
									'title' => $title,
									'siteId' => $sid,
									'reason' => $e->getMessage(),
								];
							}
						}
					}
				}
			}
		}

		// Broken references: provider references pointing to field names absent from current schema.
		$knownSet = array_fill_keys($knownNames, true);
		$reservedSet = array_fill_keys(CustomContentEntryValidator::RESERVED_FIELD_NAMES, true);
		$brokenReferences = [];
		foreach ($this->referenceProviders as $provider) {
			$res = $provider->findReferences($ct);
			foreach ($res['references'] as $ref) {
				$refFields = is_array($ref['fields'] ?? null) ? $ref['fields'] : [];
				$missing = [];
				foreach ($refFields as $rf) {
					if (is_string($rf) && '' !== $rf && !isset($knownSet[$rf]) && !isset($reservedSet[$rf]) && !in_array($rf, ['id', 'type', 'created_date', 'tags', 'content'], true)) {
						$missing[] = $rf;
					}
				}
				if ([] !== $missing) {
					$brokenReferences[] = [
						'provider' => $provider->getKey(),
						'contextType' => $ref['contextType'] ?? 'unknown',
						'contextId' => $ref['contextId'] ?? 0,
						'missingFields' => $missing,
					];
				}
			}
		}

		$hasDrift = [] !== $counts['orphanProperties'] || [] !== $invalidValues || [] !== $brokenReferences;

		return [
			'contentTypeId' => (int) $ct->getId(),
			'slug' => $ct->getSlug(),
			'schemaVersion' => $ct->getSchemaVersion(),
			'hasDrift' => $hasDrift,
			'totalEntries' => $counts['totalEntries'],
			'entriesBySite' => $counts['entriesBySite'],
			'orphanProperties' => $counts['orphanProperties'],
			'invalidValues' => $invalidValues,
			'scanComplete' => $scanComplete,
			'deprecatedFieldsWithData' => $deprecatedStatus,
			'brokenReferences' => $brokenReferences,
		];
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
