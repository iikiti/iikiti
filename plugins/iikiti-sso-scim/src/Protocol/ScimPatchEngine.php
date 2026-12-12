<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Protocol;

use iikiti\Extension\SsoScim\Exception\ScimException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Pure RFC 7644 §3.5.2 PATCH engine supporting Okta and Microsoft Entra ID
 * quirks (path-less replace, string booleans like "False", filtered paths
 * like `emails[type eq "work"].value`, `roles[primary eq "True"].value`,
 * `members[value eq "..."]`, and case-insensitive `op` names).
 */
final readonly class ScimPatchEngine
{
	public const int MAX_OPERATIONS = 1000;
	public const string PATCH_SCHEMA = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';

	/**
	 * Applies a SCIM PatchOp payload to a normalized User array.
	 *
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $patchPayload
	 *
	 * @return array<string, mixed>
	 */
	public function applyUserPatch(array $state, array $patchPayload): array
	{
		$operations = $this->extractOperations($patchPayload);

		foreach ($operations as $operation) {
			$op = strtolower(trim((string) ($operation['op'] ?? '')));
			$path = isset($operation['path']) && \is_string($operation['path']) ? trim($operation['path']) : null;
			$value = $operation['value'] ?? null;

			if (!\in_array($op, ['add', 'replace', 'remove'], true)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported PATCH op "%s".', $op), 'invalidValue');
			}

			if (null === $path || '' === $path) {
				if ('remove' === $op || !\is_array($value)) {
					throw new ScimException(Response::HTTP_BAD_REQUEST, 'Path-less PATCH requires an object value and add/replace op.', 'invalidPath');
				}
				foreach ($value as $attr => $attrVal) {
					$state = $this->applyUserPath($state, $op, (string) $attr, $attrVal);
				}
				continue;
			}

			$state = $this->applyUserPath($state, $op, $path, $value);
		}

		return $state;
	}

	/**
	 * Applies a SCIM PatchOp payload to a normalized Group array (`displayName`, `externalId`, `members`).
	 *
	 * @param array<string, mixed> $state
	 * @param array<string, mixed> $patchPayload
	 *
	 * @return array<string, mixed>
	 */
	public function applyGroupPatch(array $state, array $patchPayload): array
	{
		$operations = $this->extractOperations($patchPayload);

		foreach ($operations as $operation) {
			$op = strtolower(trim((string) ($operation['op'] ?? '')));
			$path = isset($operation['path']) && \is_string($operation['path']) ? trim($operation['path']) : null;
			$value = $operation['value'] ?? null;

			if (!\in_array($op, ['add', 'replace', 'remove'], true)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported PATCH op "%s".', $op), 'invalidValue');
			}

			if (null === $path || '' === $path) {
				if ('remove' === $op || !\is_array($value)) {
					throw new ScimException(Response::HTTP_BAD_REQUEST, 'Path-less PATCH requires an object value and add/replace op.', 'invalidPath');
				}
				foreach ($value as $attr => $attrVal) {
					$state = $this->applyGroupPath($state, $op, (string) $attr, $attrVal);
				}
				continue;
			}

			$state = $this->applyGroupPath($state, $op, $path, $value);
		}

		return $state;
	}

	public static function coerceBoolean(mixed $value): bool
	{
		if (\is_bool($value)) {
			return $value;
		}
		if (\is_string($value)) {
			if (0 === strcasecmp(trim($value), 'true')) {
				return true;
			}
			if (0 === strcasecmp(trim($value), 'false')) {
				return false;
			}
		}

		throw new ScimException(Response::HTTP_BAD_REQUEST, 'Expected boolean value for "active".', 'invalidValue');
	}

	/**
	 * @param array<string, mixed> $patchPayload
	 *
	 * @return list<array<string, mixed>>
	 */
	private function extractOperations(array $patchPayload): array
	{
		$ops = $patchPayload['Operations'] ?? null;
		if (!\is_array($ops)) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'PATCH payload must include an "Operations" array.', 'invalidSyntax');
		}
		if (\count($ops) > self::MAX_OPERATIONS) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('PATCH exceeds maximum of %d operations.', self::MAX_OPERATIONS), 'tooMany');
		}

		$result = [];
		foreach ($ops as $op) {
			if (!\is_array($op)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, 'Each PATCH operation must be an object.', 'invalidSyntax');
			}
			$result[] = $op;
		}

		return $result;
	}

	/**
	 * @param array<string, mixed> $state
	 *
	 * @return array<string, mixed>
	 */
	private function applyUserPath(array $state, string $op, string $path, mixed $value): array
	{
		$lower = strtolower($path);

		if ('password' === $lower) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Setting password via SCIM is not supported.', 'mutability');
		}

		if ('active' === $lower) {
			if ('remove' === $op) {
				$state['active'] = false;
			} else {
				$state['active'] = self::coerceBoolean($value);
			}

			return $state;
		}

		if ('username' === $lower) {
			if ('remove' === $op || !\is_string($value) || '' === trim($value)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, 'userName cannot be empty or removed.', 'invalidValue');
			}
			$state['userName'] = trim($value);

			return $state;
		}

		if ('externalid' === $lower) {
			$state['externalId'] = 'remove' === $op ? null : (\is_string($value) ? trim($value) : null);

			return $state;
		}

		if ('displayname' === $lower) {
			$state['displayName'] = 'remove' === $op ? null : (\is_string($value) ? $value : null);

			return $state;
		}

		// Filtered email path e.g. emails[type eq "work"].value
		if (1 === preg_match('/^emails\[type\s+eq\s+"([^"]+)"\]\.value$/i', $path, $m)) {
			$type = strtolower($m[1]);
			/** @var list<array<string, mixed>> $emails */
			$emails = \is_array($state['emails'] ?? null) ? $state['emails'] : [];
			$updated = false;
			foreach ($emails as $idx => $entry) {
				if (strtolower((string) ($entry['type'] ?? '')) === $type) {
					if ('remove' === $op) {
						unset($emails[$idx]);
					} else {
						$emails[$idx]['value'] = (string) $value;
					}
					$updated = true;
					break;
				}
			}
			if (!$updated && 'remove' !== $op && \is_string($value) && '' !== trim($value)) {
				$emails[] = ['value' => trim($value), 'type' => $type, 'primary' => 'work' === $type];
			}
			$state['emails'] = array_values($emails);

			return $state;
		}

		if ('emails' === $lower) {
			if ('remove' === $op) {
				$state['emails'] = [];
			} elseif (\is_array($value)) {
				$state['emails'] = 'add' === $op ?
					array_values(array_merge(\is_array($state['emails'] ?? null) ? $state['emails'] : [], $value)) :
					array_values($value);
			}

			return $state;
		}

		// Filtered roles path e.g. roles[primary eq "True"].value
		if (1 === preg_match('/^roles\[primary\s+eq\s+"?true"?\]\.value$/i', $path)) {
			/** @var list<array<string, mixed>> $roles */
			$roles = \is_array($state['roles'] ?? null) ? $state['roles'] : [];
			$updated = false;
			foreach ($roles as $idx => $entry) {
				if (!empty($entry['primary'])) {
					if ('remove' === $op) {
						unset($roles[$idx]);
					} else {
						$roles[$idx]['value'] = (string) $value;
					}
					$updated = true;
					break;
				}
			}
			if (!$updated && 'remove' !== $op && \is_string($value) && '' !== trim($value)) {
				$roles[] = ['value' => trim($value), 'primary' => true];
			}
			$state['roles'] = array_values($roles);

			return $state;
		}

		if ('roles' === $lower) {
			if ('remove' === $op) {
				$state['roles'] = [];
			} elseif (\is_array($value)) {
				$state['roles'] = 'add' === $op ?
					array_values(array_merge(\is_array($state['roles'] ?? null) ? $state['roles'] : [], $value)) :
					array_values($value);
			}

			return $state;
		}

		// Nested name.* or enterprise extension attributes stored in state.
		if (str_starts_with($lower, 'name.')) {
			$sub = substr($path, 5);
			$name = \is_array($state['name'] ?? null) ? $state['name'] : [];
			if ('remove' === $op) {
				unset($name[$sub]);
			} else {
				$name[$sub] = $value;
			}
			$state['name'] = $name;

			return $state;
		}

		if ('name' === $lower) {
			$state['name'] = 'remove' === $op ? [] : (\is_array($value) ? $value : []);

			return $state;
		}

		// Enterprise extension or other unmapped attributes.
		if ('remove' === $op) {
			unset($state[$path]);
		} else {
			$state[$path] = $value;
		}

		return $state;
	}

	/**
	 * @param array<string, mixed> $state
	 *
	 * @return array<string, mixed>
	 */
	private function applyGroupPath(array $state, string $op, string $path, mixed $value): array
	{
		$lower = strtolower($path);

		if ('displayname' === $lower) {
			if ('remove' === $op || !\is_string($value) || '' === trim($value)) {
				throw new ScimException(Response::HTTP_BAD_REQUEST, 'displayName cannot be empty or removed.', 'invalidValue');
			}
			$state['displayName'] = trim($value);

			return $state;
		}

		if ('externalid' === $lower) {
			$state['externalId'] = 'remove' === $op ? null : (\is_string($value) ? trim($value) : null);

			return $state;
		}

		// Filtered member remove: members[value eq "<scimId>"]
		if (1 === preg_match('/^members\[value\s+eq\s+"([^"]+)"\]$/i', $path, $m)) {
			$targetId = $m[1];
			/** @var list<string> $members */
			$members = \is_array($state['members'] ?? null) ? $state['members'] : [];
			if ('remove' === $op) {
				$state['members'] = array_values(array_filter($members, static fn (string $id): bool => $id !== $targetId));
			}

			return $state;
		}

		if ('members' === $lower) {
			/** @var list<string> $current */
			$current = \is_array($state['members'] ?? null) ? $state['members'] : [];
			$incomingIds = $this->extractMemberValues($value);

			if ('replace' === $op) {
				$state['members'] = array_values(array_unique($incomingIds));
			} elseif ('add' === $op) {
				$state['members'] = array_values(array_unique(array_merge($current, $incomingIds)));
			} elseif ('remove' === $op) {
				if ([] === $incomingIds && null === $value) {
					$state['members'] = [];
				} else {
					$state['members'] = array_values(array_diff($current, $incomingIds));
				}
			}

			return $state;
		}

		throw new ScimException(Response::HTTP_BAD_REQUEST, sprintf('Unsupported Group PATCH path "%s".', $path), 'invalidPath');
	}

	/**
	 * @return list<string>
	 */
	private function extractMemberValues(mixed $value): array
	{
		if (!\is_array($value)) {
			return [];
		}
		$ids = [];
		// Single object `{ "value": "..." }` or list of objects `[{ "value": "..." }]`.
		if (isset($value['value']) && \is_string($value['value'])) {
			return [trim($value['value'])];
		}
		if (\count($value) > 1000) {
			throw new ScimException(Response::HTTP_BAD_REQUEST, 'Members array exceeds maximum of 1000 items.', 'tooMany');
		}
		foreach ($value as $item) {
			if (\is_array($item) && isset($item['value']) && \is_string($item['value']) && '' !== trim($item['value'])) {
				$ids[] = trim($item['value']);
			}
		}

		return $ids;
	}
}
