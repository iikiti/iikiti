<?php

declare(strict_types=1);

namespace iikiti\CMS\Content\Reference;

use iikiti\CMS\Content\Publishing\PrePublishCheckInterface;
use iikiti\CMS\Content\Publishing\PrePublishCheckViolation;
use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\Site;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Repository\EntityReferenceRepository;

/**
 * Advisory pre-publish check emitting `SEVERITY_WARNING` violations whenever
 * an entity contains broken outgoing references.
 */
final class BrokenReferencePrePublishCheck implements PrePublishCheckInterface
{
	public function __construct(
		private readonly EntityReferenceRepository $repository,
	) {
	}

	public function check(
		DbObject $object,
		?Site $site,
		?User $actor,
		string $transition,
		array $context = [],
	): array {
		$id = $object->getId();
		if (null === $id) {
			return [];
		}

		$sourceType = EntityReferenceTypeAliases::normalize($object->getType() ?? '');
		$broken = $this->repository->findOutgoing($sourceType, (string) $id, brokenOnly: true);
		if ([] === $broken) {
			return [];
		}

		$violations = [];
		foreach ($broken as $row) {
			$targetType = (string) ($row['target_type'] ?? 'reference');
			$targetId = (string) ($row['target_id'] ?? '');
			$reason = (string) ($row['broken_reason'] ?? 'target_not_found');
			$fieldPath = (string) ($row['field_path'] ?? '');
			$blockId = $this->extractBlockId($fieldPath);

			$violations[] = new PrePublishCheckViolation(
				code: 'broken_reference',
				severity: PrePublishCheckViolation::SEVERITY_WARNING,
				message: sprintf(
					'Broken reference to %s "%s" (%s)%s.',
					str_replace('_', ' ', $targetType),
					$targetId,
					str_replace('_', ' ', $reason),
					'' !== $fieldPath ? " at {$fieldPath}" : '',
				),
				blockId: $blockId,
				criterion: 'cross_entity_references',
			);
		}

		return $violations;
	}

	private function extractBlockId(string $fieldPath): ?string
	{
		if (1 === preg_match('/(?:blocks|node)\[([A-Za-z0-9_-]{4,64})\]/', $fieldPath, $matches)) {
			return $matches[1];
		}

		return null;
	}
}
