<?php

declare(strict_types=1);

namespace iikiti\CMS\Web\BlockEditor\Collaboration;

use iikiti\CMS\Entity\DbObject;
use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Web\BlockEditor\EditorSettingsHandlerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Validates and normalizes `editingMode` in block editor settings payloads.
 * Pure validation only in `prepareSaveValues()` — persistence to the target's
 * `editing_mode` property happens only after all handlers validate and the
 * `If-Match` version check passes in `EditorStateController::saveSettings()`.
 */
final readonly class EditingModeSettingsHandler implements EditorSettingsHandlerInterface
{
	#[\Override]
	public function supportsTarget(string $targetType): bool
	{
		return false;
	}

	#[\Override]
	public function authorizeAndLoadTarget(string $targetType, int|string $targetId, User $user, string $action): array
	{
		return [null, null];
	}

	#[\Override]
	public function auditObjectType(string $targetType): ?string
	{
		return null;
	}

	#[\Override]
	public function prepareSaveValues(string $targetType, DbObject $target, array $values, array $currentState): array
	{
		if (!array_key_exists('editingMode', $values)) {
			return $values;
		}

		$raw = $values['editingMode'];
		if (null === $raw || '' === $raw) {
			$values['editingMode'] = EditingModeOverride::Inherit->value;

			return $values;
		}

		$parsed = EditingModeOverride::tryFromNullable($raw);
		if (null === $parsed) {
			throw new \InvalidArgumentException('Invalid editingMode value. Allowed values: inherit, collaborative, exclusive.');
		}

		$values['editingMode'] = $parsed->value;

		return $values;
	}

	#[\Override]
	public function validateAndPreparePublish(
		string $targetType,
		DbObject $target,
		array $state,
		?string $ifMatch,
	): ?JsonResponse {
		return null;
	}
}
