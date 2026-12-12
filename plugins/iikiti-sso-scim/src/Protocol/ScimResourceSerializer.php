<?php

declare(strict_types=1);

namespace iikiti\Extension\SsoScim\Protocol;

use iikiti\CMS\Entity\Object\User;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\Extension\SsoScim\Entity\ScimResource;

/**
 * Serializes CMS User / UserGroup + ScimResource into RFC 7643 SCIM 2.0 JSON
 * representations with canonical weak ETags.
 */
final readonly class ScimResourceSerializer
{
	public const string USER_SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:User';
	public const string ENTERPRISE_USER_SCHEMA = 'urn:ietf:params:scim:schemas:extension:enterprise:2.0:User';
	public const string GROUP_SCHEMA = 'urn:ietf:params:scim:schemas:core:2.0:Group';

	public function __construct(
		private ScimEtagCalculator $etagCalculator,
	) {
	}

	/**
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function serializeUser(ScimResource $resource, User $user, string $baseUrl): array
	{
		$attrs = $resource->getAttributes();
		$schemas = [self::USER_SCHEMA];
		if (isset($attrs[self::ENTERPRISE_USER_SCHEMA]) && \is_array($attrs[self::ENTERPRISE_USER_SCHEMA])) {
			$schemas[] = self::ENTERPRISE_USER_SCHEMA;
		}

		$emails = [];
		if (isset($attrs['emails']) && \is_array($attrs['emails'])) {
			$emails = array_values($attrs['emails']);
		} else {
			$cmsEmails = $user->getEmails() ?? [];
			foreach ($cmsEmails as $idx => $email) {
				if (\is_string($email) && '' !== $email) {
					$emails[] = [
						'value' => $email,
						'type' => 'work',
						'primary' => 0 === $idx,
					];
				}
			}
		}

		$data = [
			'schemas' => $schemas,
			'id' => $resource->getScimId(),
			'userName' => (string) ($user->getUsername() ?? ''),
			'active' => $resource->isActive() && $user->isActive(),
			'emails' => $emails,
			'meta' => [
				'resourceType' => 'User',
				'created' => $resource->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'lastModified' => $resource->getUpdatedAt()->format(\DateTimeInterface::ATOM),
				'location' => rtrim($baseUrl, '/').'/Users/'.$resource->getScimId(),
			],
		];

		if (null !== $resource->getExternalId()) {
			$data['externalId'] = $resource->getExternalId();
		}
		if (isset($attrs['name']) && \is_array($attrs['name']) && [] !== $attrs['name']) {
			$data['name'] = $attrs['name'];
		}
		if (isset($attrs['displayName']) && \is_string($attrs['displayName'])) {
			$data['displayName'] = $attrs['displayName'];
		}
		if (isset($attrs['roles']) && \is_array($attrs['roles'])) {
			$data['roles'] = array_values($attrs['roles']);
		}
		if (isset($attrs[self::ENTERPRISE_USER_SCHEMA]) && \is_array($attrs[self::ENTERPRISE_USER_SCHEMA])) {
			$data[self::ENTERPRISE_USER_SCHEMA] = $attrs[self::ENTERPRISE_USER_SCHEMA];
		}

		$etag = $this->etagCalculator->compute($data);
		$data['meta']['version'] = $etag;

		return ['data' => $data, 'etag' => $etag];
	}

	/**
	 * @param list<array{value: string, display?: string}> $members
	 *
	 * @return array{data: array<string, mixed>, etag: string}
	 */
	public function serializeGroup(
		ScimResource $resource,
		UserGroup $group,
		array $members,
		string $baseUrl,
		bool $excludeMembers = false,
	): array {
		$fullData = [
			'schemas' => [self::GROUP_SCHEMA],
			'id' => $resource->getScimId(),
			'displayName' => (string) ($group->getLabel() ?? $group->getName() ?? ''),
			'members' => array_map(
				static fn (array $m): array => array_filter([
					'value' => $m['value'],
					'display' => $m['display'] ?? null,
					'$ref' => rtrim($baseUrl, '/').'/Users/'.$m['value'],
				], static fn (mixed $v): bool => null !== $v),
				$members,
			),
			'meta' => [
				'resourceType' => 'Group',
				'created' => $resource->getCreatedAt()->format(\DateTimeInterface::ATOM),
				'lastModified' => $resource->getUpdatedAt()->format(\DateTimeInterface::ATOM),
				'location' => rtrim($baseUrl, '/').'/Groups/'.$resource->getScimId(),
			],
		];

		if (null !== $resource->getExternalId()) {
			$fullData['externalId'] = $resource->getExternalId();
		}

		// ETag is always computed over the full representation (including members).
		$etag = $this->etagCalculator->compute($fullData);
		$fullData['meta']['version'] = $etag;

		if ($excludeMembers) {
			unset($fullData['members']);
		}

		return ['data' => $fullData, 'etag' => $etag];
	}
}
