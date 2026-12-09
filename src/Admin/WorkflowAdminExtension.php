<?php

declare(strict_types=1);

namespace iikiti\CMS\Admin;

use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

final class WorkflowAdminExtension implements AdminExtensionInterface
{
	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('Workflows', '/workflows/definitions', 'workflow', 75, [
				AdminMenuItem::create('Definitions', '/workflows/definitions', null, 76, [], 'ROLE_SITE_MANAGER'),
				AdminMenuItem::create('Task inbox', '/workflows/tasks', null, 77, [], 'ROLE_USER'),
				AdminMenuItem::create('Editorial publishing', '/content/publishing', null, 78, [], 'ROLE_EDITOR'),
				AdminMenuItem::create('Content releases', '/content/releases', null, 79, [], 'ROLE_EDITOR'),
			], 'ROLE_USER'),
		];
	}

	public function getResources(): array
	{
		return [];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(
				path: '/workflows/definitions',
				title: 'Workflow definitions',
				type: 'custom',
				component: 'WorkflowDefinitions',
				permission: 'ROLE_SITE_MANAGER',
			),
			new AdminScreen(
				path: '/workflows/tasks',
				title: 'Workflow task inbox',
				type: 'custom',
				component: 'WorkflowTasks',
				permission: 'ROLE_USER',
			),
			new AdminScreen(
				path: '/content/publishing',
				title: 'Editorial publishing & policies',
				type: 'custom',
				component: 'EditorialPublishing',
				permission: 'ROLE_EDITOR',
			),
			new AdminScreen(
				path: '/content/releases',
				title: 'Coordinated content releases',
				type: 'custom',
				component: 'ContentReleases',
				permission: 'ROLE_EDITOR',
			),
			new AdminScreen(
				path: '/content/releases/detail',
				title: 'Content release detail',
				type: 'custom',
				component: 'ContentReleaseDetail',
				permission: 'ROLE_EDITOR',
			),
		];
	}
}
