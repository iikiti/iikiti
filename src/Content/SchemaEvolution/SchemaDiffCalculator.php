<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\SchemaEvolution;

/**
 * Compares a stored normalized field schema with a proposed normalized schema
 * plus explicit {@see FieldMigrationOperation}s and classifies every change.
 */
final readonly class SchemaDiffCalculator
{
	public function __construct(
		private FieldValueCoercer $coercer,
	) {
	}

	/**
	 * @param list<array<string, mixed>>    $currentSchema
	 * @param list<array<string, mixed>>    $proposedSchema
	 * @param list<FieldMigrationOperation> $operations
	 * @param array<string, int>            $orphanCounts   propertyName => rowCount
	 *
	 * @return list<FieldChange>
	 */
	public function diff(
		array $currentSchema,
		array $proposedSchema,
		int $currentVersion,
		array $operations = [],
		array $orphanCounts = [],
		int $gracePeriodDays = 0,
		?\DateTimeImmutable $now = null,
	): array {
		$currentByName = $this->indexByName($currentSchema);
		$proposedByName = $this->indexByName($proposedSchema);
		$opsByField = [];
		$renameTargets = [];
		$legacyShadowNames = [];
		$clockNow = $now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));

		foreach ($operations as $op) {
			$opsByField[$op->field] = $op;
			if (FieldMigrationOperation::TYPE_RENAME === $op->type && null !== $op->to) {
				if (isset($renameTargets[$op->to])) {
					throw new \InvalidArgumentException(sprintf('Multiple rename operations target "%s".', $op->to));
				}
				$renameTargets[$op->to] = $op;
			}
			if (FieldMigrationOperation::TYPE_COERCE === $op->type && FieldMigrationOperation::ON_FAILURE_KEEP === $op->onFailure) {
				$legacyName = FieldMigrationOperation::legacyFieldNameFor($op->field);
				if (isset($legacyShadowNames[$legacyName])) {
					throw new \InvalidArgumentException(sprintf('Multiple onFailure=keep operations collide on legacy field "%s".', $legacyName));
				}
				$legacyShadowNames[$legacyName] = $op->field;
				if (isset($currentByName[$legacyName]) || ($orphanCounts[$legacyName] ?? 0) > 0) {
					throw new \InvalidArgumentException(sprintf('Legacy shadow field "%s" already exists in schema or orphan data.', $legacyName));
				}
			}
		}

		$nextVersion = $currentVersion + 1;
		$changes = [];

		// Validate operations reference valid fields.
		foreach ($operations as $op) {
			if (FieldMigrationOperation::TYPE_RENAME === $op->type) {
				if (!isset($currentByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Cannot rename unknown field "%s".', $op->field));
				}
				if (null === $op->to || !isset($proposedByName[$op->to])) {
					throw new \InvalidArgumentException(sprintf('Rename target "%s" must exist in the proposed schema.', (string) $op->to));
				}
				if (isset($currentByName[$op->to])) {
					throw new \InvalidArgumentException(sprintf('Rename target "%s" collides with an existing field.', $op->to));
				}
				if (($orphanCounts[$op->to] ?? 0) > 0 && !$op->purgeOrphans) {
					throw new \InvalidArgumentException(sprintf('Rename target "%s" has %d orphaned property row(s). Set purgeOrphans=true to purge and back them up.', $op->to, $orphanCounts[$op->to]));
				}
				$changes[] = new FieldChange(
					field: $op->field,
					kind: 'rename',
					severity: FieldChange::SEVERITY_BREAKING,
					summary: sprintf('Rename field "%s" to "%s".', $op->field, $op->to),
					details: ['to' => $op->to, 'purgeOrphans' => $op->purgeOrphans, 'orphanCount' => $orphanCounts[$op->to] ?? 0],
				);
			} elseif (FieldMigrationOperation::TYPE_DROP === $op->type) {
				if (!isset($currentByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Cannot drop unknown field "%s".', $op->field));
				}
				if (isset($proposedByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Dropped field "%s" must be removed from the proposed schema.', $op->field));
				}
				$cur = $currentByName[$op->field];
				$deprecated = (bool) ($cur['deprecated'] ?? false);
				$deprecatedIn = is_numeric($cur['deprecatedInVersion'] ?? null) ? (int) $cur['deprecatedInVersion'] : null;
				if (!$deprecated || null === $deprecatedIn || $deprecatedIn >= $nextVersion) {
					throw new \InvalidArgumentException(sprintf('Field "%s" must be marked deprecated in an earlier schema version before it can be dropped.', $op->field));
				}
				if ($gracePeriodDays > 0 && !$op->bypassGracePeriod) {
					$deprecatedAtRaw = is_string($cur['deprecatedAt'] ?? null) ? $cur['deprecatedAt'] : null;
					if (null === $deprecatedAtRaw || '' === $deprecatedAtRaw) {
						throw new \InvalidArgumentException(sprintf('Field "%s" has no deprecatedAt timestamp; cannot verify %d-day grace period without bypassGracePeriod=true.', $op->field, $gracePeriodDays));
					}
					try {
						$deprecatedAt = new \DateTimeImmutable($deprecatedAtRaw);
					} catch (\Throwable) {
						throw new \InvalidArgumentException(sprintf('Field "%s" has an invalid deprecatedAt timestamp.', $op->field));
					}
					$eligibleAt = $deprecatedAt->modify(sprintf('+%d days', $gracePeriodDays));
					if ($clockNow < $eligibleAt) {
						throw new \InvalidArgumentException(sprintf('Field "%s" is still within the %d-day deprecation grace period (eligible after %s).', $op->field, $gracePeriodDays, $eligibleAt->format(\DateTimeInterface::ATOM)));
					}
				}
				$changes[] = new FieldChange(
					field: $op->field,
					kind: 'drop',
					severity: FieldChange::SEVERITY_BREAKING,
					summary: sprintf('Drop deprecated field "%s".', $op->field),
					details: ['deprecatedInVersion' => $deprecatedIn, 'bypassGracePeriod' => $op->bypassGracePeriod],
				);
			} elseif (FieldMigrationOperation::TYPE_DEPRECATE === $op->type) {
				if (!isset($currentByName[$op->field]) || !isset($proposedByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Deprecate operation requires "%s" to exist in both current and proposed schemas.', $op->field));
				}
			} elseif (FieldMigrationOperation::TYPE_UNDEPRECATE === $op->type) {
				if (!isset($currentByName[$op->field]) || !isset($proposedByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Undeprecate operation requires "%s" to exist in both current and proposed schemas.', $op->field));
				}
			} elseif (FieldMigrationOperation::TYPE_COERCE === $op->type) {
				if (!isset($currentByName[$op->field]) || !isset($proposedByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Coerce operation requires "%s" to exist in both current and proposed schemas.', $op->field));
				}
			} elseif (FieldMigrationOperation::TYPE_BACKFILL === $op->type) {
				if (!isset($proposedByName[$op->field])) {
					throw new \InvalidArgumentException(sprintf('Backfill operation requires "%s" to exist in the proposed schema.', $op->field));
				}
			}
		}

		// 1. Check for removed fields without a rename or drop op.
		foreach ($currentByName as $name => $curField) {
			if (isset($proposedByName[$name])) {
				continue;
			}
			$op = $opsByField[$name] ?? null;
			if (null !== $op && in_array($op->type, [FieldMigrationOperation::TYPE_RENAME, FieldMigrationOperation::TYPE_DROP], true)) {
				continue;
			}
			throw new \InvalidArgumentException(sprintf('Field "%s" was removed from the schema without an explicit deprecate/drop or rename operation.', $name));
		}

		// 2. Check added fields (excluding rename targets).
		foreach ($proposedByName as $name => $newField) {
			if (isset($currentByName[$name]) || isset($renameTargets[$name])) {
				continue;
			}
			$op = $opsByField[$name] ?? null;
			if (($orphanCounts[$name] ?? 0) > 0 && (null === $op || !$op->purgeOrphans)) {
				throw new \InvalidArgumentException(sprintf('New field "%s" collides with %d orphaned property row(s). Include an operation with purgeOrphans=true to purge and back them up.', $name, $orphanCounts[$name]));
			}
			if ((bool) ($newField['required'] ?? false)) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'add_required',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Add required field "%s".', $name),
					details: ['hasBackfill' => null !== $op && FieldMigrationOperation::TYPE_BACKFILL === $op->type, 'orphanCount' => $orphanCounts[$name] ?? 0],
				);
			} else {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'add_optional',
					severity: ($orphanCounts[$name] ?? 0) > 0 ? FieldChange::SEVERITY_BREAKING : FieldChange::SEVERITY_SAFE,
					summary: sprintf('Add optional field "%s".', $name),
					details: ['orphanCount' => $orphanCounts[$name] ?? 0, 'purgeOrphans' => null !== $op && $op->purgeOrphans],
				);
			}
		}

		// 3. Check modified fields (present in both current and proposed).
		foreach ($currentByName as $name => $curField) {
			if (!isset($proposedByName[$name])) {
				continue;
			}
			$newField = $proposedByName[$name];
			$op = $opsByField[$name] ?? null;

			$curType = (string) ($curField['type'] ?? 'text');
			$newType = (string) ($newField['type'] ?? 'text');
			$curLoc = (bool) ($curField['localized'] ?? false);
			$newLoc = (bool) ($newField['localized'] ?? false);

			$isExplicitCoerce = null !== $op && FieldMigrationOperation::TYPE_COERCE === $op->type;
			if ($curType !== $newType || $curLoc !== $newLoc || $isExplicitCoerce) {
				if (!$isExplicitCoerce) {
					throw new \InvalidArgumentException(sprintf('Changing type or localization on field "%s" requires an explicit "coerce" operation.', $name));
				}
				if ($op->toType !== $newType) {
					throw new \InvalidArgumentException(sprintf('Coerce operation toType "%s" does not match proposed type "%s" for field "%s".', (string) $op->toType, $newType, $name));
				}
				if (FieldMigrationOperation::ON_FAILURE_KEEP === $op->onFailure && (bool) ($newField['required'] ?? false) && null === $op->value) {
					throw new \InvalidArgumentException(sprintf('Coerce operation with onFailure=keep on required field "%s" requires a defaultValue.', $name));
				}
				if (!$this->coercer->isSupported($curType, $newType, $curLoc, $newLoc)) {
					throw new \InvalidArgumentException(sprintf('Unsupported coercion from "%s" (localized=%s) to "%s" (localized=%s) on field "%s".', $curType, $curLoc ? 'true' : 'false', $newType, $newLoc ? 'true' : 'false', $name));
				}
				$changes[] = new FieldChange(
					field: $name,
					kind: 'coerce',
					severity: FieldChange::SEVERITY_BREAKING,
					summary: sprintf('Coerce field "%s" from "%s" to "%s".', $name, $curType, $newType),
					details: [
						'fromType' => $curType,
						'toType' => $newType,
						'fromLocalized' => $curLoc,
						'toLocalized' => $newLoc,
						'lossy' => $this->coercer->isLossy($curType, $newType, $curLoc, $newLoc),
						'onFailure' => $op->onFailure,
					],
				);
			}

			$curDep = (bool) ($curField['deprecated'] ?? false);
			$newDep = (bool) ($newField['deprecated'] ?? false);
			if (!$curDep && $newDep) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'deprecate',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Deprecate field "%s".', $name),
				);
			} elseif ($curDep && !$newDep) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'undeprecate',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Un-deprecate field "%s".', $name),
				);
			}

			$curReq = (bool) ($curField['required'] ?? false);
			$newReq = (bool) ($newField['required'] ?? false);
			if (!$curReq && $newReq) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'require_tightened',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Mark field "%s" as required.', $name),
					details: ['hasBackfill' => null !== $op && FieldMigrationOperation::TYPE_BACKFILL === $op->type],
				);
			} elseif ($curReq && !$newReq && !$newDep) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'require_loosened',
					severity: FieldChange::SEVERITY_SAFE,
					summary: sprintf('Mark field "%s" as optional.', $name),
				);
			}

			$curOpts = is_array($curField['options'] ?? null) ? array_map('strval', $curField['options']) : [];
			$newOpts = is_array($newField['options'] ?? null) ? array_map('strval', $newField['options']) : [];
			$removedOpts = array_values(array_diff($curOpts, $newOpts));
			if ([] !== $removedOpts) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'options_removed',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Remove option(s) [%s] from field "%s".', implode(', ', $removedOpts), $name),
					details: ['removedOptions' => $removedOpts],
				);
			}

			$curPattern = $curField['pattern'] ?? null;
			$newPattern = $newField['pattern'] ?? null;
			if ($curPattern !== $newPattern && null !== $newPattern && '' !== $newPattern) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'pattern_tightened',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Tighten pattern on field "%s".', $name),
				);
			}

			$curMin = is_numeric($curField['min'] ?? null) ? (float) $curField['min'] : null;
			$newMin = is_numeric($newField['min'] ?? null) ? (float) $newField['min'] : null;
			$curMax = is_numeric($curField['max'] ?? null) ? (float) $curField['max'] : null;
			$newMax = is_numeric($newField['max'] ?? null) ? (float) $newField['max'] : null;
			$minTightened = null !== $newMin && (null === $curMin || $newMin > $curMin);
			$maxTightened = null !== $newMax && (null === $curMax || $newMax < $curMax);
			if ($minTightened || $maxTightened) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'bounds_tightened',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Tighten numeric bounds on field "%s".', $name),
					details: ['min' => $newMin, 'max' => $newMax],
				);
			}

			if (null !== $op && FieldMigrationOperation::TYPE_BACKFILL === $op->type) {
				$changes[] = new FieldChange(
					field: $name,
					kind: 'backfill',
					severity: FieldChange::SEVERITY_DATA_AFFECTING,
					summary: sprintf('Backfill field "%s" (%s).', $name, $op->when),
					details: ['when' => $op->when],
				);
			}
		}

		return $changes;
	}

	/**
	 * @param list<array<string, mixed>> $schema
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function indexByName(array $schema): array
	{
		$indexed = [];
		foreach ($schema as $field) {
			$name = (string) ($field['name'] ?? '');
			if ('' !== $name) {
				$indexed[$name] = $field;
			}
		}

		return $indexed;
	}
}
