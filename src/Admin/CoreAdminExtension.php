<?php

namespace iikiti\CMS\Admin;

use iikiti\CMS\ApiResource\AdminApiResource;
use iikiti\CMS\ApiResource\AdminMenuItem;
use iikiti\CMS\ApiResource\AdminScreen;

/**
 * Core admin extension providing the built-in menu structure and screen
 * descriptors.
 *
 * Registers menu items for users, user groups, roles, applications, sites,
 * site groups, plugins, search, and audit logs. Plugins are discovered via
 * the plugin registry and contribute their own sections.
 */
class CoreAdminExtension implements AdminExtensionInterface
{
	use AdminExtensionTrait;

	public function getMenuItems(): array
	{
		return [
			AdminMenuItem::create('Dashboard', '/dashboard', 'layout-dashboard', 1000),
			AdminMenuItem::create('Users', '/users', 'users', 100),
			AdminMenuItem::create('User Groups', '/user-groups', 'users', 90),
			AdminMenuItem::create('Roles & Permissions', '/roles', 'shield', 80),
			AdminMenuItem::create('Applications', '/applications', 'server', 70),
			AdminMenuItem::create('Sites', '/sites', 'globe', 60),
			AdminMenuItem::create('Assets', '/assets', 'image', 55),
			AdminMenuItem::create('Batch Jobs', '/batches', 'activity', 54),
			AdminMenuItem::create('Schedules', '/schedules', 'clock', 53),
			AdminMenuItem::create('Site Transfer', '/site-transfer', 'arrow-right-left', 52),
			AdminMenuItem::create('Firewall', '/security/firewall', 'shield-alert', 25),
			AdminMenuItem::create('Templates', '/admin/templates', 'layout-template', 35),
			AdminMenuItem::create('Layouts', '/admin/layouts', 'panels-top-left', 34),
			AdminMenuItem::create('Revisions', '/content/revisions', 'history', 33),
			AdminMenuItem::create('Search & Replace', '/content/search-replace', 'replace', 32),
			AdminMenuItem::create('Site Groups', '/site-groups', 'layers', 50),
			AdminMenuItem::create('Plugins', '/plugins', 'puzzle', 40, [
				AdminMenuItem::create('Installed', '/plugins'),
				AdminMenuItem::create('Store', '/plugins/store'),
			]),
			AdminMenuItem::create('Search', '/search/indexes', 'search', 30, [
				AdminMenuItem::create('Indexes', '/search/indexes'),
				AdminMenuItem::create('Filters', '/search/filters'),
				AdminMenuItem::create('Site Groups', '/search/site-groups'),
			]),
			AdminMenuItem::create('Audit Log', '/audit-log', 'history', 20),
		];
	}

	public function getResources(): array
	{
		return [
			AdminApiResource::create('users', '/api/admin/users', 'Users'),
			AdminApiResource::create('user-groups', '/api/admin/user-groups', 'User Groups'),
			AdminApiResource::create('roles', '/api/admin/roles', 'Roles'),
			AdminApiResource::create('applications', '/api/applications', 'Applications'),
			AdminApiResource::create('sites', '/api/sites', 'Sites'),
			AdminApiResource::create('assets', '/api/admin/assets', 'Assets'),
			AdminApiResource::create('site-groups', '/api/admin/site-groups', 'Site Groups'),
			AdminApiResource::create('plugins', '/api/admin/plugins', 'Plugins'),
			AdminApiResource::create('search', '/api/admin/search/indexes', 'Search'),
			AdminApiResource::create('audit-logs', '/api/admin/audit-logs', 'Audit Log'),
			AdminApiResource::create('firewall-ip-rules', '/api/admin/security/firewall/ip-rules', 'Firewall'),
			AdminApiResource::create('block-widgets', '/api/admin/block-widgets', 'Block Widgets'),
		];
	}

	public function getAdminScreens(): array
	{
		return [
			new AdminScreen(path: '/dashboard', title: 'Dashboard', type: 'custom', component: 'Dashboard', description: 'System overview and quick actions'),
			new AdminScreen(path: '/users', title: 'Users', type: 'list', apiPath: '/admin/users', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'username', 'label' => 'Username'],
					['key' => 'emails', 'label' => 'Email'],
					['key' => 'groupIds', 'label' => 'Groups'],
				],
			]),
			new AdminScreen(path: '/user-groups', title: 'User Groups', type: 'list', apiPath: '/admin/user-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'label', 'label' => 'Label'],
					['key' => 'isSystem', 'label' => 'System'],
					['key' => 'isHidden', 'label' => 'Hidden'],
					['key' => 'userCount', 'label' => 'Members'],
				],
			]),
			new AdminScreen(path: '/roles', title: 'Roles & Permissions', type: 'custom', component: 'Roles'),
			new AdminScreen(path: '/applications', title: 'Applications', type: 'list', apiPath: '/applications', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
				],
			]),
			new AdminScreen(path: '/sites', title: 'Sites', type: 'list', apiPath: '/sites', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'domain', 'label' => 'Domain'],
					['key' => 'name', 'label' => 'Name'],
				],
			]),
			new AdminScreen(path: '/assets', title: 'Digital Assets', type: 'custom', component: 'Assets'),
			new AdminScreen(path: '/batches', title: 'Batch Jobs', type: 'custom', component: 'Batches'),
			new AdminScreen(path: '/schedules', title: 'Schedules', type: 'custom', component: 'Schedules'),
			new AdminScreen(path: '/site-transfer', title: 'Site Transfer', type: 'custom', component: 'SiteTransfer'),
			new AdminScreen(path: '/admin/templates', title: 'Templates', type: 'list', apiPath: '/admin/templates', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'title', 'label' => 'Title'],
					['key' => 'layout', 'label' => 'Layout'],
				],
				'editPath' => '/admin/templates/edit',
			]),
			new AdminScreen(path: '/admin/templates/edit', title: 'Template', type: 'form', apiPath: '/admin/templates', config: [
				'editPath' => '/admin/templates/edit',
				'fields' => [
					['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true],
					['key' => 'layout', 'label' => 'Layout', 'type' => 'text'],
					['key' => 'regions', 'label' => 'Regions (JSON)', 'type' => 'json'],
					['key' => 'assignments', 'label' => 'Assignments (JSON)', 'type' => 'json'],
				],
			]),
			new AdminScreen(path: '/admin/templates/new', title: 'New Template', type: 'form', apiPath: '/admin/templates', config: [
				'editPath' => '/admin/templates/edit',
				'fields' => [
					['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true],
					['key' => 'layout', 'label' => 'Layout', 'type' => 'text'],
					['key' => 'regions', 'label' => 'Regions (JSON)', 'type' => 'json'],
					['key' => 'assignments', 'label' => 'Assignments (JSON)', 'type' => 'json'],
				],
			]),
			new AdminScreen(path: '/admin/layouts', title: 'Layouts', type: 'list', apiPath: '/admin/shells', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'role', 'label' => 'Role'],
					['key' => 'priority', 'label' => 'Priority'],
					['key' => 'enabled', 'label' => 'Enabled'],
				],
				'editPath' => '/admin/layouts/edit',
			]),
			new AdminScreen(path: '/admin/layouts/edit', title: 'Layout', type: 'form', apiPath: '/admin/shells', config: [
				'editPath' => '/admin/layouts/edit',
				'fields' => [
					['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
					['key' => 'role', 'label' => 'Role (header, footer, aside, dialog)', 'type' => 'text', 'required' => true],
					['key' => 'priority', 'label' => 'Priority', 'type' => 'number'],
					['key' => 'enabled', 'label' => 'Enabled', 'type' => 'boolean'],
					['key' => 'displayRules', 'label' => 'Display rules (JSON)', 'type' => 'json'],
					['key' => 'blocks', 'label' => 'Blocks (JSON)', 'type' => 'json'],
				],
			]),
			new AdminScreen(path: '/admin/layouts/new', title: 'New Layout', type: 'form', apiPath: '/admin/shells', config: [
				'editPath' => '/admin/layouts/edit',
				'fields' => [
					['key' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true],
					['key' => 'role', 'label' => 'Role (header, footer, aside, dialog)', 'type' => 'text', 'required' => true],
					['key' => 'priority', 'label' => 'Priority', 'type' => 'number'],
					['key' => 'enabled', 'label' => 'Enabled', 'type' => 'boolean'],
					['key' => 'displayRules', 'label' => 'Display rules (JSON)', 'type' => 'json'],
					['key' => 'blocks', 'label' => 'Blocks (JSON)', 'type' => 'json'],
				],
			]),
			new AdminScreen(path: '/site-groups', title: 'Site Groups', type: 'list', apiPath: '/admin/site-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'label', 'label' => 'Label'],
					['key' => 'siteIds', 'label' => 'Sites'],
				],
			]),
			new AdminScreen(path: '/plugins', title: 'Plugins', type: 'custom', component: 'Plugins'),
			new AdminScreen(path: '/plugins/store', title: 'Plugin Store', type: 'custom', component: 'PluginStore'),
			new AdminScreen(path: '/search/indexes', title: 'Search Indexes', type: 'list', apiPath: '/admin/search/indexes', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'handle', 'label' => 'Handle'],
					['key' => 'status', 'label' => 'Status'],
				],
			]),
			new AdminScreen(path: '/search/filters', title: 'Search Filters', type: 'list', apiPath: '/admin/search/filters', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
					['key' => 'visibility', 'label' => 'Visibility'],
				],
			]),
			new AdminScreen(path: '/search/site-groups', title: 'Search Site Groups', type: 'list', apiPath: '/admin/search/site-groups', config: [
				'columns' => [
					['key' => 'id', 'label' => 'ID'],
					['key' => 'name', 'label' => 'Name'],
				],
			]),
			// Custom component: the list shows human summaries and the detail view
			// is addressed by #/audit-log?id=N, which the generic list cannot do.
			new AdminScreen(path: '/audit-log', title: 'Audit Log', type: 'custom', apiPath: '/admin/audit-logs', component: 'AuditLog'),
			new AdminScreen(path: '/content/revisions', title: 'Content Revisions', type: 'custom', component: 'ContentRevisions', description: 'Inspect immutable snapshots, compare diffs, and restore drafts'),
			new AdminScreen(path: '/content/search-replace', title: 'Search & Replace', type: 'custom', component: 'SearchReplace', description: 'Preview and replace text across content, creating new revisions'),
			new AdminScreen(path: '/security/firewall', title: 'Firewall', type: 'custom', component: 'Firewall', description: 'Manage IP rules, rate limits, Layer 7 DoS protections, bot/AI policies, and WAF rules'),
		];
	}
}
