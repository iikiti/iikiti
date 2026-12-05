<?php

declare(strict_types=1);

namespace iikiti\CMS\ApiResource;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use iikiti\CMS\Entity\Object\UserGroup;
use iikiti\CMS\State\Processor\UserGroupProcessor;
use iikiti\CMS\State\Provider\UserGroupProvider;

#[ApiResource(
	graphQlOperations: [],
	operations: [
		new GetCollection(
			uriTemplate: '/admin/user-groups',
			name: 'admin_user_groups_list',
			provider: UserGroupProvider::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
		new Get(
			uriTemplate: '/admin/user-groups/{id}',
			name: 'admin_user_group_get',
			provider: UserGroupProvider::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
		new Post(
			uriTemplate: '/admin/user-groups',
			name: 'admin_user_group_create',
			processor: UserGroupProcessor::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
		new Put(
			uriTemplate: '/admin/user-groups/{id}',
			name: 'admin_user_group_update',
			processor: UserGroupProcessor::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
		new Delete(
			uriTemplate: '/admin/user-groups/{id}',
			name: 'admin_user_group_delete',
			processor: UserGroupProcessor::class,
			security: 'is_granted("ROLE_SITE_MANAGER")',
		),
	],
)]
class UserGroupResource
{
	public function __construct(
		#[ApiProperty(identifier: true)]
		public ?int $id = null,
		public int $siteId = 0,
		public string $name = '',
		public string $label = '',
		public ?string $description = null,
		public bool $isSystem = false,
		public bool $isHidden = false,
		/** @var array<string,array<string,array<string>>> */
		public array $permissions = [],
		public ?int $userCount = null,
	) {
	}

	public static function fromEntity(UserGroup $group, ?int $userCount = null): self
	{
		$id = $group->getId();
		$perms = [];
		foreach ($group->getPermissions() as $resource => $actions) {
			$normalizedActions = [];
			foreach ($actions as $action => $scopes) {
				$normalizedActions[(string) $action] = $scopes;
			}
			$perms[$resource] = $normalizedActions;
		}

		return new self(
			id: null !== $id ? (int) $id : null,
			siteId: (int) $group->getSiteId(),
			name: $group->getName() ?? '',
			label: $group->getLabel() ?? '',
			description: $group->getDescription(),
			isSystem: $group->isSystem(),
			isHidden: $group->isHidden(),
			permissions: $perms,
			userCount: $userCount,
		);
	}
}
